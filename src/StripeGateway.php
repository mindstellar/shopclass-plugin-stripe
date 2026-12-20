<?php

/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\stripe;

use Closure;
use mindstellar\billing\Billing;
use mindstellar\billing\CallbackResult;
use mindstellar\billing\CheckoutIntent;
use mindstellar\billing\DashboardLinkGateway;
use mindstellar\billing\Order;
use mindstellar\stripe\Http\HttpClient;
use mindstellar\stripe\Http\HttpException;
use Throwable;

/**
 * Stripe Checkout as a Shopclass payment gateway. Orders settle only from signed webhooks or
 * data fetched from Stripe, always through Billing::handleCallback() so core's checks apply.
 */
final class StripeGateway implements Refunds, DashboardLinkGateway, Guests
{
    /** Gateway id stored on every order. */
    public const ID = 'stripe';

    /** Order meta key for the mode a payment was made in. */
    public const META_LIVEMODE = 'stripe_livemode';

    /** Order meta key for the Stripe customer that paid, reused for the buyer's next checkout. */
    public const META_CUSTOMER = 'stripe_customer';

    /** Order meta key for Stripe's net on a taxed payment, in minor units: the order's amount. */
    public const META_SUBTOTAL = 'stripe_amount_subtotal';

    /** Order meta key for the tax Stripe charged, in minor units. */
    public const META_TAX = 'stripe_amount_tax';

    /** Order meta key for what Stripe charged in all, in minor units, tax included. */
    public const META_TOTAL = 'stripe_amount_total';

    /** Order meta keys for the net, tax and total as text for the admin, such as "11.99 USD". */
    public const META_VAT_NET    = 'stripe_vat_net';
    public const META_VAT_AMOUNT = 'stripe_vat_amount';
    public const META_VAT_TOTAL  = 'stripe_vat_total';

    /** Order meta key for the business name the buyer gave at checkout. */
    public const META_COMPANY = 'stripe_company';

    /** Order meta key for the buyer's tax IDs, such as "eu_vat EE123456789". */
    public const META_VAT_ID = 'stripe_vat_id';

    /** Order meta key for Stripe's check of that tax ID: pending, verified, unverified or unavailable. */
    public const META_VAT_STATUS = 'stripe_vat_id_status';

    /** The check results Stripe reports for a tax ID. */
    public const VAT_STATUSES = array('pending', 'verified', 'unverified', 'unavailable');

    /** Order meta key set once a payment for an order already closed has been refunded. */
    public const META_CLOSED_REFUND = 'stripe_closed_refund';

    /** Request key holding a Verified object. */
    public const TRUSTED = 'stripe_verified';

    /** Events the webhook acts on. Select these in the Stripe dashboard. */
    public const EVENTS = array(
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
        'charge.refunded',
        'customer.tax_id.updated',
    );

    private StripeApi $api;

    /** fn(): array{0:string,1:string} -- the raw body and the Stripe-Signature header. */
    private Closure $input;

    /** fn(array $request): CallbackResult -- settle a verified request through core. */
    private Closure $settle;

    /** fn(string $eventId): void -- queue an event for a later retry. */
    private Closure $queue;

    public function __construct(
        private Config $config,
        HttpClient $http,
        private OrderStore $orders,
        ?Closure $input = null,
        ?Closure $settle = null,
        ?Closure $queue = null
    ) {
        $this->api    = new StripeApi($http, $config->secretKey);
        $this->input  = $input ?? static fn (): array => array(
            (string) file_get_contents('php://input'),
            (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''),
        );
        $this->settle = $settle ?? static fn (array $request): CallbackResult => Billing::handleCallback(self::ID, $request);
        $this->queue  = $queue ?? static function (string $eventId): void {
            osc_job_enqueue(Plugin::JOB_EVENT, array('event' => $eventId), array('unique_key' => $eventId));
        };
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function getName(): string
    {
        return $this->config->name;
    }

    /** Where Settings > Billing links to set this method up. */
    public function settingsUrl(): ?string
    {
        return osc_settings_page_url(Plugin::PAGE);
    }

    /**
     * The currencies listed in settings, or the site's currency (a classifieds site's fees currency) when none are.
     *
     * @return string[]
     */
    public function getSupportedCurrencies(): array
    {
        if ($this->config->currencies !== array()) {
            return $this->config->currencies;
        }

        return in_array($this->config->billingCurrency, Money::SUPPORTED, true) ? array($this->config->billingCurrency) : array();
    }

    /**
     * Offered at checkout once the active mode has both keys and a currency to charge. Core offers it
     * only for an order in one of getSupportedCurrencies(); Shopclass 7.0 does not, so there it also
     * needs the billing currency. In test mode only a signed-in admin sees it, so a live site cannot hand out free credits.
     *
     * @return bool
     */
    public function isConfigured(): bool
    {
        $currencies = $this->getSupportedCurrencies();
        if (!$this->hasKeys() || $currencies === array()) {
            return false;
        }
        // Shopclass 7.1 lists credit-package gateways by the billing currency (osc_billing_gateways()); 7.0 does not.
        if (!function_exists('osc_billing_gateways') && !in_array($this->config->billingCurrency, $currencies, true)) {
            return false;
        }

        return $this->config->live() || ($this->config->isAdmin !== null && ($this->config->isAdmin)());
    }

    /**
     * Whether the active mode has a secret key, and in live mode a webhook secret too.
     * Test mode works without one: the buyer's return settles the payment.
     *
     * @return bool
     */
    public function hasKeys(): bool
    {
        return $this->config->secretKey !== '' && ($this->config->webhookSecret !== '' || !$this->config->live());
    }

    /**
     * Open a Stripe Checkout session for the order and send the buyer to it.
     *
     * @param Order $order
     *
     * @return CheckoutIntent
     */
    public function createCheckout(Order $order): CheckoutIntent
    {
        $currency = strtoupper($order->getCurrency());
        $minor    = Money::toMinor($order->getAmount(), $currency);
        if ($minor === null || !in_array($currency, $this->getSupportedCurrencies(), true)) {
            return $this->checkoutFailed($order, 'amount cannot be charged in ' . $currency);
        }

        $meta = array('order_id' => (string) $order->getId(), 'site' => $this->config->siteId);
        if ($this->config->automaticTax) {
            // Read back when the payment is checked: Stripe's total holds the tax or adds it.
            $meta['tax'] = $this->config->taxBehavior;
        }
        $return = Plugin::withKey(($this->config->returnUrl)($order->getId()), $order->getId());
        $params = array(
            'mode'                => 'payment',
            'line_items'          => array(array(
                'quantity'   => 1,
                'price_data' => array(
                    'currency'     => strtolower($currency),
                    'unit_amount'  => $minor,
                    'product_data' => array(
                        'name' => self::describe($order),
                    ),
                ),
            )),
            'client_reference_id' => (string) $order->getId(),
            'metadata'            => $meta,
            'payment_intent_data' => array('metadata' => $meta),
            // Stripe fills in {CHECKOUT_SESSION_ID} itself, so it must not be URL-encoded.
            'success_url'         => $return . (str_contains($return, '?') ? '&' : '?') . 'session_id={CHECKOUT_SESSION_ID}',
            'cancel_url'          => $this->cancelUrlFor($order),
        );
        $email    = Plugin::buyerEmail($order, $this->orders);
        $customer = $this->usesCustomers() ? $this->customerFor($order) : null;
        if ($customer !== null) {
            // Stripe refuses customer_email next to customer; the customer has one.
            $params['customer']        = $customer;
            $params['customer_update'] = array('name' => 'auto', 'address' => 'auto');
        } else {
            if ($email !== null) {
                $params['customer_email'] = $email;
            }
            if ($this->usesCustomers()) {
                $params['customer_creation'] = 'always';
            }
        }
        $params += $this->taxParams();
        if ($this->config->automaticTax) {
            $params['line_items'][0]['price_data']['tax_behavior'] = $this->config->taxBehavior;
            if ($this->config->taxCode !== '') {
                $params['line_items'][0]['price_data']['product_data']['tax_code'] = $this->config->taxCode;
            }
        }

        $key = 'checkout-' . $this->config->siteId . '-' . $order->getId();
        try {
            try {
                $session = $this->api->createCheckoutSession($params, $key);
            } catch (HttpException $e) {
                if ($customer === null || !str_contains($e->getMessage(), 'No such customer')) {
                    throw $e;
                }
                // The saved customer was deleted in Stripe: start a new one.
                unset($params['customer'], $params['customer_update']);
                $params['customer_creation'] = 'always';
                if ($email !== null) {
                    $params['customer_email'] = $email;
                }
                $session = $this->api->createCheckoutSession($params, $key . '-new');
            }
        } catch (HttpException $e) {
            return $this->checkoutFailed($order, $e->getMessage());
        }

        $id  = (string) ($session['id'] ?? '');
        $url = (string) ($session['url'] ?? '');
        if (!str_starts_with($id, 'cs_') || !str_starts_with($url, 'https://')) {
            return $this->checkoutFailed($order, 'unexpected checkout session');
        }

        // Without the session on the order, the return page and the daily check cannot find it,
        // and a closed order could be paid but never credited. Stripe replays the same session on a retry.
        if (!$this->orders->attachSession($order->getId(), $id)) {
            $stored = $this->orders->find($order->getId());
            if ($stored === null || !$stored->isPending() || $stored->getExternalRef() !== $id) {
                return $this->checkoutFailed($order, 'could not store session ' . $id . ' on the order');
            }
        }

        return CheckoutIntent::redirect($url);
    }

    /**
     * Whether checkouts keep a Stripe customer, so invoices and company details stay on one record.
     *
     * @return bool
     */
    private function usesCustomers(): bool
    {
        return $this->config->invoices || $this->config->automaticTax || $this->config->companyDetails;
    }

    /**
     * The buyer's saved Stripe customer. A failed lookup only means a new customer.
     *
     * @param Order $order
     *
     * @return string|null
     */
    private function customerFor(Order $order): ?string
    {
        try {
            return $this->orders->lastCustomer($order, $this->config->live());
        } catch (Throwable $e) {
            error_log('Stripe: could not look up the customer for order #' . $order->getId() . ': ' . self::short($e->getMessage()));

            return null;
        }
    }

    /**
     * Checkout parameters for the invoice, tax and company details settings. None while all are off.
     *
     * @return array<string,mixed>
     */
    private function taxParams(): array
    {
        $params = array();
        if ($this->config->invoices) {
            $params['invoice_creation'] = array('enabled' => 'true');
        }
        if ($this->config->automaticTax) {
            $params['automatic_tax'] = array('enabled' => 'true');
        }
        if ($this->config->companyDetails) {
            $params['billing_address_collection'] = 'required';
            $params['tax_id_collection']          = array('enabled' => 'true') + ($this->config->taxIdRequired ? array('required' => 'if_supported') : array());
            // Stripe makes the business name required unless told otherwise; a private buyer must still be able to pay.
            $params['name_collection']            = array('business' => array('enabled' => 'true', 'optional' => 'true'));
        }

        return $params;
    }

    /**
     * The Stripe customer saved on an order paid in this mode, if any.
     *
     * @param Order $order
     * @param bool  $live
     *
     * @return string|null
     */
    public static function savedCustomer(Order $order, bool $live): ?string
    {
        $customer = $order->meta(self::META_CUSTOMER);

        return is_string($customer) && preg_match('/^cus_[A-Za-z0-9_]{1,250}$/D', $customer) && $order->meta(self::META_LIVEMODE) === $live
            ? $customer
            : null;
    }

    /**
     * Read a callback: a signed webhook from Stripe, or a Verified object from this plugin.
     *
     * @param array $request
     *
     * @return CallbackResult
     */
    public function handleCallback(array $request): CallbackResult
    {
        if (!$this->hasKeys()) {
            // Retryable: Stripe keeps the event and sends it again once the keys are in.
            return CallbackResult::ignored('stripe is not configured', true);
        }

        $verified = $request[self::TRUSTED] ?? null;
        if ($verified instanceof Verified) {
            return $verified->kind === Verified::SESSION
                ? $this->fromSession($this->api->session($verified->session), $verified->orderId)
                : $this->fromEvent($verified->event);
        }

        return $this->webhook();
    }

    /**
     * Refund a paid order in full.
     *
     * @param Order $order
     *
     * @return CallbackResult
     */
    public function refund(Order $order): CallbackResult
    {
        return $this->sendRefund($order, array(), 'refund-order-' . $order->getId() . '-' . $this->config->siteId, true);
    }

    /**
     * Refund part of a paid order. Core passes its own key per refund, so a retried request refunds once.
     *
     * @param Order  $order
     * @param int    $amount Micros, in the order's currency
     * @param string $key    Core's refund key, such as order:12:refund:2
     *
     * @return CallbackResult refunded() or refundPending() with the refund id once Stripe took it
     */
    public function refundPart(Order $order, int $amount, string $key): CallbackResult
    {
        if (!preg_match('/^[A-Za-z0-9:_-]{1,40}$/', $key)) {
            return CallbackResult::ignored('malformed refund key');
        }
        if ($amount <= 0 || $amount > $order->getAmount()) {
            return CallbackResult::ignored('the refund must be more than 0 and at most the order total');
        }
        $minor = Money::toMinor($amount, $order->getCurrency());
        if ($minor === null || $minor === 0) {
            return CallbackResult::ignored('amount cannot be refunded in ' . strtoupper($order->getCurrency()));
        }
        $minor = $this->grossPart($order, $amount, $minor);
        if (is_string($minor)) {
            return CallbackResult::ignored($minor);
        }

        return $this->sendRefund($order, array('amount' => $minor, 'refund_key' => $key), 'refund-' . $key . '-' . $this->config->siteId, false);
    }

    /**
     * What Stripe refunds for a part of core's net: the part itself on an untaxed order, else its
     * share of the gross. The share is taken on the running total core has refunded, so the parts
     * add up to exactly the gross and the part that ends the order takes all that is left of it.
     *
     * @param Order $order
     * @param int   $amount Micros, core's net
     * @param int   $minor  $amount in minor units
     *
     * @return int|string minor units to refund, or why it cannot be refunded
     */
    private function grossPart(Order $order, int $amount, int $minor): int|string
    {
        $subtotal = $order->meta(self::META_SUBTOTAL);
        $total    = $order->meta(self::META_TOTAL);
        if ($subtotal === null && $total === null) {
            return $minor;
        }
        $currency = strtoupper($order->getCurrency());
        // Stripe charges these currencies in steps of 10 or 100 minor units.
        $step = in_array($currency, Money::THREE_DECIMAL, true) ? 10 : (in_array($currency, Money::WHOLE_ONLY, true) ? 100 : 1);
        if (!is_int($subtotal) || !is_int($total) || $subtotal <= 0 || $total < $subtotal
            || $subtotal % $step !== 0 || $total % $step !== 0 || !self::sameAmount($order, $subtotal, $currency)) {
            return 'the tax figures noted on this order do not match it';
        }
        $refunded = $this->orders->refunded($order->getId());
        if ($refunded < 0 || $refunded + $amount > $order->getAmount()) {
            return 'the refund must be more than 0 and at most what is left of the order';
        }

        $unit   = Money::toMicros($step, $currency);
        $before = self::share(intdiv($refunded, $unit), intdiv($total, $step), intdiv($subtotal, $step));
        $after  = self::share(intdiv($refunded + $amount, $unit), intdiv($total, $step), intdiv($subtotal, $step));
        if ($before === null || $after === null || $after <= $before) {
            return 'amount cannot be refunded in ' . $currency;
        }

        return ($after - $before) * $step;
    }

    /**
     * $part * $total / $subtotal, rounded half up, or null when it does not fit in an integer.
     *
     * @param int $part
     * @param int $total
     * @param int $subtotal
     *
     * @return int|null
     */
    private static function share(int $part, int $total, int $subtotal): ?int
    {
        $rest  = ($part % $subtotal) * $total * 2 + $subtotal;
        $share = intdiv($part, $subtotal) * $total;
        if (!is_int($rest) || !is_int($share)) {
            return null;
        }

        return $share + intdiv($rest, $subtotal * 2);
    }

    /**
     * Ask Stripe for a refund of the order's payment: in full, or the amount in $part.
     *
     * @param Order               $order
     * @param array<string,mixed> $part           amount (minor units) and refund_key, or empty for a full refund
     * @param string              $idempotencyKey
     * @param bool                $full
     *
     * @return CallbackResult
     * @throws HttpException when a part refund's outcome is unknown (no answer, or a 5xx), so core keeps its key for the retry
     */
    private function sendRefund(Order $order, array $part, string $idempotencyKey, bool $full): CallbackResult
    {
        try {
            $intent = $this->paymentIntentOf($order);
            if ($intent === null) {
                return CallbackResult::ignored('no Stripe payment found for this order');
            }
            $meta = array('order_id' => (string) $order->getId(), 'site' => $this->config->siteId);
            if (isset($part['refund_key'])) {
                $meta['refund_key'] = $part['refund_key'];
            }
            $params = array('payment_intent' => $intent);
            if (isset($part['amount'])) {
                $params['amount'] = $part['amount'];
            }
            $refund = $this->api->createRefund($params + array('metadata' => $meta), $idempotencyKey);
        } catch (HttpException $e) {
            $code = $e->getCode();
            if (!$full && ($code === 0 || $code >= 500)) {
                throw $e;
            }
            if ($full && $code >= 400 && $code < 500) {
                // Stripe replays a refused request under the same idempotency key for 24 hours.
                return CallbackResult::ignored(rtrim(self::short($e->getMessage()), '.')
                    . '. Stripe gives the same answer for this order for 24 hours; refund it in the Stripe dashboard instead.');
            }

            return CallbackResult::ignored(self::short($e->getMessage()));
        }

        $status = (string) ($refund['status'] ?? '');
        if (!str_starts_with((string) ($refund['id'] ?? ''), 're_')) {
            return CallbackResult::ignored('Stripe did not accept the refund');
        }
        if ($status === 'succeeded') {
            return CallbackResult::refunded($order->getId(), (string) $refund['id']);
        }
        if ($status === 'pending' || $status === 'requires_action') {
            // The charge.refunded webhook settles a full refund once Stripe finishes.
            return self::pendingRefund($order, (string) $refund['id'], 'Stripe is still processing the refund' . ($full ? '; the order updates when it completes.' : '.'));
        }

        return CallbackResult::ignored('Stripe did not accept the refund' . ($status !== '' ? ' (' . $status . ')' : ''));
    }

    /**
     * A refund the provider accepted but is still processing. Older cores have no
     * refundPending(), so they get ignored().
     *
     * @param Order  $order
     * @param string $id      The provider's refund id
     * @param string $message
     *
     * @return CallbackResult
     */
    private static function pendingRefund(Order $order, string $id, string $message): CallbackResult
    {
        return method_exists(CallbackResult::class, 'refundPending')
            ? CallbackResult::refundPending($order->getId(), $message, $id)
            : CallbackResult::ignored($message);
    }

    /**
     * The order's payment in the Stripe dashboard. Stripe documents no dashboard page for a
     * checkout session, so an order that only holds a session gets no link.
     *
     * @param Order $order
     *
     * @return string|null
     */
    public function dashboardUrl(Order $order): ?string
    {
        $ref = (string) $order->getExternalRef();
        if (!preg_match('/^(pi|cs)_[A-Za-z0-9_]+$/', $ref) || !str_starts_with($ref, 'pi_')) {
            return null;
        }
        $settled = defined('mindstellar\\billing\\Order::SETTLED') ? Order::SETTLED : array(Order::STATUS_PAID);
        if (!in_array($order->getStatus(), array_merge($settled, array(Order::STATUS_REFUNDED)), true)) {
            return null;
        }

        // A payment intent id does not say its mode. Use the one stored when it was paid, else the current mode.
        $live = $order->meta(self::META_LIVEMODE);
        if (!is_bool($live)) {
            $live = $this->config->live();
        }

        return 'https://dashboard.stripe.com' . ($live ? '' : '/test') . '/payments/' . rawurlencode($ref);
    }

    /**
     * Whether Stripe Tax is ready in the active mode: true or false, or null when there is no key
     * or Stripe cannot be asked.
     *
     * @return bool|null
     */
    public function taxReady(): ?bool
    {
        if (!$this->hasKeys()) {
            return null;
        }
        try {
            return ($this->api->taxSettings()['status'] ?? '') === 'active';
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The Stripe dashboard page where the owner sets up Stripe Tax, for the active mode.
     *
     * @return string
     */
    public function taxSettingsUrl(): string
    {
        return 'https://dashboard.stripe.com' . ($this->config->live() ? '' : '/test') . '/settings/tax';
    }

    /**
     * Fetch an event from Stripe and settle it. The queued job runs this.
     *
     * @param string $eventId
     *
     * @return CallbackResult
     * @throws Throwable when Stripe or the database fails, so the job is retried
     */
    public function processEvent(string $eventId): CallbackResult
    {
        if (!preg_match('/^evt_[A-Za-z0-9_]{1,250}$/', $eventId)) {
            return CallbackResult::ignored('malformed event id');
        }

        return ($this->settle)(array(self::TRUSTED => Verified::event($this->api->event($eventId))));
    }

    /**
     * Look a session up at Stripe and settle its order.
     *
     * @param string $sessionId
     * @param int    $orderId The order the session must belong to
     *
     * @return CallbackResult
     */
    public function processSession(string $sessionId, int $orderId): CallbackResult
    {
        if (!preg_match('/^cs_(test|live)_[A-Za-z0-9]{1,250}$/', $sessionId)) {
            return CallbackResult::ignored('malformed session id');
        }

        return ($this->settle)(array(self::TRUSTED => Verified::session($sessionId, $orderId)));
    }

    /**
     * Check pending orders Stripe never told us about.
     *
     * @param int $olderThan Seconds
     * @param int $limit
     *
     * @return int how many were looked up
     * @throws HttpException when any lookup failed, so the job is retried
     */
    public function reconcile(int $olderThan = 3600, int $limit = 100): int
    {
        $checked = 0;
        $errors  = array();
        $prefix  = 'cs_' . ($this->config->live() ? 'live' : 'test') . '_';
        foreach ($this->orders->stalePending($olderThan, $limit) as $order) {
            if (!str_starts_with((string) $order->getExternalRef(), $prefix)) {
                // Opened in the other mode: this mode's key cannot see it.
                continue;
            }
            try {
                $this->processSession((string) $order->getExternalRef(), $order->getId());
                $checked++;
            } catch (Throwable $e) {
                $errors[] = '#' . $order->getId() . ': ' . self::short($e->getMessage());
            }
        }
        if ($errors !== array()) {
            throw new HttpException('Some Stripe orders could not be checked: ' . implode('; ', $errors));
        }

        return $checked;
    }

    /**
     * The webhook: check the signature against the raw body, then settle the event.
     *
     * @return CallbackResult
     */
    private function webhook(): CallbackResult
    {
        if ($this->config->webhookSecret === '') {
            return CallbackResult::ignored('no webhook secret is set');
        }
        [$body, $header] = ($this->input)();
        if (!Signature::verify($body, $header, $this->config->webhookSecret)) {
            return CallbackResult::ignored('bad signature');
        }

        $event = json_decode($body, true);
        if (!is_array($event) || !is_string($event['id'] ?? null) || !is_string($event['type'] ?? null)) {
            return CallbackResult::ignored('malformed event');
        }
        if (($event['livemode'] ?? null) !== $this->config->live()) {
            return CallbackResult::ignored('event is for the other mode');
        }
        if (!in_array($event['type'], self::EVENTS, true)) {
            return CallbackResult::ignored('event not handled');
        }

        try {
            $result = ($this->settle)(array(self::TRUSTED => Verified::event($event)));
        } catch (Throwable $e) {
            try {
                ($this->queue)($event['id']);
            } catch (Throwable $ignored) {
                // The queue is down too. Stripe still retries the event.
            }

            return CallbackResult::ignored('could not settle, queued: ' . self::short($e->getMessage()), true);
        }

        return CallbackResult::ignored('settled as ' . $result->getOutcome());
    }

    /**
     * What one verified event means for its order.
     *
     * @param array<string,mixed> $event
     *
     * @return CallbackResult
     */
    private function fromEvent(array $event): CallbackResult
    {
        $object = $event['data']['object'] ?? null;
        if (!is_array($object)) {
            return CallbackResult::ignored('event has no object');
        }

        $type = (string) ($event['type'] ?? '');
        if (str_starts_with($type, 'checkout.session.')) {
            // A webhook body is in the endpoint's API version; the session is read again at the pinned one.
            if ($this->sessionOrder($object, null) === null) {
                return CallbackResult::ignored('not an order of this site');
            }
            $object = $this->api->session((string) $object['id']);
            if (($object['id'] ?? null) !== ($event['data']['object']['id'] ?? null)) {
                return CallbackResult::ignored('unexpected checkout session');
            }
        }

        switch ($type) {
            case 'checkout.session.completed':
            case 'checkout.session.async_payment_succeeded':
                return $this->fromSession($object, null);

            case 'checkout.session.async_payment_failed':
                return ($object['payment_status'] ?? '') === 'paid'
                    ? CallbackResult::ignored('session is paid')
                    : $this->sessionFailed($object, 'payment failed');

            case 'checkout.session.expired':
                return ($object['status'] ?? '') === 'expired'
                    ? $this->sessionFailed($object, 'checkout expired')
                    : CallbackResult::ignored('session has not expired');

            case 'charge.refunded':
                return $this->fromCharge($object);

            case 'customer.tax_id.updated':
                return $this->fromTaxId($object);

            default:
                return CallbackResult::ignored('event not handled');
        }
    }

    /**
     * A session Stripe vouches for: paid, expired, or not yet either.
     *
     * @param array<string,mixed> $session
     * @param int|null            $expected The order the caller expects, if any
     *
     * @return CallbackResult
     */
    private function fromSession(array $session, ?int $expected): CallbackResult
    {
        $order = $this->sessionOrder($session, $expected);
        if ($order === null) {
            return CallbackResult::ignored('not an order of this site');
        }
        if (($session['status'] ?? '') === 'expired') {
            return $this->sessionFailed($session, 'checkout expired');
        }
        if (($session['payment_status'] ?? '') !== 'paid') {
            return CallbackResult::ignored('not paid yet');
        }

        $currency = strtoupper((string) ($session['currency'] ?? ''));
        $intent   = self::id($session['payment_intent'] ?? null);
        $taxed    = self::taxed($session);
        $net      = self::sessionNet($order, $session);
        if ($taxed && $net === null) {
            error_log('Stripe: session ' . (string) $session['id'] . ' for order #' . $order->getId() . ' has tax figures that do not add up to the order; not settled.');

            return CallbackResult::ignored('tax figures do not add up to the order');
        }
        if ($order->isPending()) {
            $this->rememberMode($order, $session['livemode'] ?? null);
            $customer = self::id($session['customer'] ?? null);
            if ($customer !== null && str_starts_with($customer, 'cus_')) {
                $this->note($order->getId(), self::META_CUSTOMER, $customer);
            }
            $taxId = $this->rememberBuyer($order->getId(), $session['customer_details'] ?? null);
            if ($taxId !== null) {
                $status = $this->taxIdStatus($customer, $taxId);
                if ($status !== null) {
                    $this->note($order->getId(), self::META_VAT_STATUS, $status);
                }
            }
            if ($taxed) {
                $this->rememberTax($order->getId(), $session);
            }
        }

        // Without tax these are Stripe's own figures, and core refuses them when they differ from
        // the order. With tax the net, checked above, is the order's amount.
        $paid = CallbackResult::paid(
            $order->getId(),
            $intent ?? (string) $session['id'],
            Money::toMicros($net ?? -1, $currency),
            $currency
        );

        return $intent !== null && in_array($order->getStatus(), array(Order::STATUS_FAILED, Order::STATUS_CANCELLED), true)
            ? $this->refundClosed($order, $intent, $paid)
            : $paid;
    }

    /**
     * Give back money Stripe took for an order core had already closed. Done once per order; a
     * refund Stripe could not be asked for throws, so it is retried. A refused one goes on to core,
     * which logs the payment as "paid after close" for the admin.
     *
     * @param Order          $order
     * @param string         $intent
     * @param CallbackResult $paid
     *
     * @return CallbackResult
     * @throws HttpException when Stripe cannot be reached or fails
     */
    private function refundClosed(Order $order, string $intent, CallbackResult $paid): CallbackResult
    {
        if ($order->meta(self::META_CLOSED_REFUND) !== null) {
            return CallbackResult::ignored('payment for a closed order was already handled');
        }
        try {
            $refund = $this->api->createRefund(
                array(
                    'payment_intent' => $intent,
                    'metadata'       => array('order_id' => (string) $order->getId(), 'site' => $this->config->siteId),
                ),
                'closed-order-' . $order->getId() . '-' . $this->config->siteId
            );
        } catch (HttpException $e) {
            $code = $e->getCode();
            if ($code < 400 || $code >= 500 || $code === 401) {
                throw $e;
            }
            $this->rememberClosed($order->getId(), 'refused');
            error_log('Stripe: payment ' . $intent . ' for closed order #' . $order->getId() . ' could not be refunded: ' . self::short($e->getMessage()));

            return $paid;
        }

        $refundId = (string) ($refund['id'] ?? '');
        if (!str_starts_with($refundId, 're_')) {
            throw new HttpException('Stripe did not refund payment ' . $intent);
        }
        $this->rememberClosed($order->getId(), $refundId);
        error_log('Stripe: payment ' . $intent . ' for order #' . $order->getId() . ' arrived after the order was closed and was refunded.');

        return CallbackResult::ignored('payment for a closed order; refunded');
    }

    /**
     * Note on the order that its late payment was handled.
     *
     * @param int    $orderId
     * @param string $value
     *
     * @return void
     */
    private function rememberClosed(int $orderId, string $value): void
    {
        try {
            if (!$this->orders->setMeta($orderId, self::META_CLOSED_REFUND, $value)) {
                error_log('Stripe: could not store the refund on order #' . $orderId);
            }
        } catch (Throwable $e) {
            error_log('Stripe: could not store the refund on order #' . $orderId . ': ' . $e->getMessage());
        }
    }

    /**
     * Whether the session went through Stripe Tax: it says how the price holds tax, or it has tax.
     *
     * @param array<string,mixed> $session
     *
     * @return bool
     */
    private static function taxed(array $session): bool
    {
        return isset($session['metadata']['tax']) || ($session['total_details']['amount_tax'] ?? 0) !== 0;
    }

    /**
     * Stripe's net for a session in minor units: a taxed session's subtotal once its figures fit the
     * order, else its total. Null when that is not an integer, or a taxed session does not fit.
     *
     * @param Order               $order
     * @param array<string,mixed> $session
     *
     * @return int|null
     */
    private static function sessionNet(Order $order, array $session): ?int
    {
        if (self::taxed($session)) {
            return self::taxAddsUp($order, $session) ? $session['amount_subtotal'] : null;
        }
        $total = $session['amount_total'] ?? null;

        return is_int($total) ? $total : null;
    }

    /**
     * Whether a taxed session's figures fit the order: the net is the order's amount, and the total
     * is the net plus tax, or for a price that holds the tax, the net itself.
     *
     * @param Order               $order
     * @param array<string,mixed> $session
     *
     * @return bool
     */
    private static function taxAddsUp(Order $order, array $session): bool
    {
        $behavior = $session['metadata']['tax'] ?? null;
        $subtotal = $session['amount_subtotal'] ?? null;
        $total    = $session['amount_total'] ?? null;
        $tax      = $session['total_details']['amount_tax'] ?? null;
        if (!in_array($behavior, array('exclusive', 'inclusive'), true) || !is_int($subtotal) || !is_int($total) || !is_int($tax) || $tax < 0) {
            return false;
        }
        if (!self::sameAmount($order, $subtotal, $session['currency'] ?? null)) {
            return false;
        }

        return $behavior === 'exclusive' ? $total === $subtotal + $tax : $total === $subtotal && $tax <= $total;
    }

    /**
     * Note a taxed payment on the order: readable for the admin, and Stripe's figures in minor units.
     *
     * @param int                 $orderId
     * @param array<string,mixed> $session Checked by taxAddsUp()
     *
     * @return void
     */
    private function rememberTax(int $orderId, array $session): void
    {
        $currency = strtoupper((string) $session['currency']);
        $subtotal = (int) $session['amount_subtotal'];
        $tax      = (int) $session['total_details']['amount_tax'];
        $total    = (int) $session['amount_total'];
        $net      = $session['metadata']['tax'] === 'inclusive' ? $subtotal - $tax : $subtotal;

        $this->note($orderId, self::META_SUBTOTAL, $subtotal);
        $this->note($orderId, self::META_TAX, $tax);
        $this->note($orderId, self::META_TOTAL, $total);
        $this->note($orderId, self::META_VAT_NET, self::format($net, $currency));
        $this->note($orderId, self::META_VAT_AMOUNT, self::format($tax, $currency));
        $this->note($orderId, self::META_VAT_TOTAL, self::format($total, $currency));
    }

    /**
     * Note the business name and tax IDs the buyer gave at checkout, when they gave any.
     *
     * @param int   $orderId
     * @param mixed $details The session's customer_details
     *
     * @return string|null the tax ID noted, such as "eu_vat EE123456789"
     */
    private function rememberBuyer(int $orderId, $details): ?string
    {
        if (!is_array($details)) {
            return null;
        }
        $company = trim((string) ($details['business_name'] ?? ''));
        if ($company !== '') {
            $this->note($orderId, self::META_COMPANY, mb_substr($company, 0, 255));
        }
        $ids = array();
        foreach (is_array($details['tax_ids'] ?? null) ? $details['tax_ids'] : array() as $id) {
            if (is_array($id) && is_string($id['type'] ?? null) && is_string($id['value'] ?? null)) {
                $ids[] = $id['type'] . ' ' . $id['value'];
            }
        }
        if ($ids === array()) {
            return null;
        }
        $text = mb_substr(implode(', ', $ids), 0, 255);
        $this->note($orderId, self::META_VAT_ID, $text);

        return $text;
    }

    /**
     * Stripe's check of a tax ID the buyer gave: "pending" when Stripe cannot say yet, null when
     * Stripe does not check that kind of ID. One request; a failure only means "pending".
     *
     * @param string|null $customer
     * @param string      $taxId As rememberBuyer() notes it
     *
     * @return string|null
     */
    private function taxIdStatus(?string $customer, string $taxId): ?string
    {
        if ($customer === null || !str_starts_with($customer, 'cus_')) {
            return 'pending';
        }
        try {
            $list = $this->api->taxIds($customer)['data'] ?? null;
        } catch (Throwable) {
            return 'pending';
        }
        foreach (is_array($list) ? $list : array() as $item) {
            if (is_array($item) && self::taxIdText($item) === $taxId) {
                return self::checkOf($item);
            }
        }

        return 'pending';
    }

    /**
     * A tax ID Stripe has checked again. Read from Stripe, then noted on this site's orders that
     * customer paid with that ID, found through the customer's checkout sessions at Stripe.
     *
     * @param array<string,mixed> $object The event's tax ID, trusted only for its ids
     *
     * @return CallbackResult
     * @throws HttpException when Stripe cannot be reached or fails, so the event is retried
     */
    private function fromTaxId(array $object): CallbackResult
    {
        $id       = (string) ($object['id'] ?? '');
        $customer = self::taxIdCustomer($object) ?? '';
        if (!preg_match('/^txi_[A-Za-z0-9_]{1,250}$/D', $id) || !preg_match('/^cus_[A-Za-z0-9_]{1,250}$/D', $customer)) {
            return CallbackResult::ignored('not a customer\'s tax ID');
        }
        try {
            $taxId = $this->api->taxId($customer, $id);
        } catch (HttpException $e) {
            if ($e->getCode() === 404) {
                return CallbackResult::ignored('no such tax ID');
            }
            throw $e;
        }
        $text   = self::taxIdText($taxId);
        $status = self::checkOf($taxId);
        if (($taxId['id'] ?? null) !== $id || self::taxIdCustomer($taxId) !== $customer || $text === null || $status === null) {
            return CallbackResult::ignored('tax ID not checked by Stripe');
        }

        $sessions = $this->api->customerSessions($customer)['data'] ?? null;
        $noted    = 0;
        foreach (is_array($sessions) ? $sessions : array() as $session) {
            $order = is_array($session) ? $this->sessionOrder($session, null) : null;
            if ($order === null || $order->meta(self::META_CUSTOMER) !== $customer || $order->meta(self::META_VAT_ID) !== $text
                || $order->meta(self::META_VAT_STATUS) === $status) {
                continue;
            }
            $this->note($order->getId(), self::META_VAT_STATUS, $status);
            $noted++;
        }

        return CallbackResult::ignored($noted === 0 ? 'no order to update' : 'tax ID check noted on ' . $noted . ' order(s)');
    }

    /**
     * A tax ID as the order notes it, such as "eu_vat EE123456789".
     *
     * @param array<string,mixed> $taxId
     *
     * @return string|null
     */
    private static function taxIdText(array $taxId): ?string
    {
        return is_string($taxId['type'] ?? null) && is_string($taxId['value'] ?? null) ? $taxId['type'] . ' ' . $taxId['value'] : null;
    }

    /**
     * The customer a tax ID belongs to. Newer API versions name it under owner as well.
     *
     * @param array<string,mixed> $taxId
     *
     * @return string|null
     */
    private static function taxIdCustomer(array $taxId): ?string
    {
        return self::id($taxId['customer'] ?? null) ?? self::id($taxId['owner']['customer'] ?? null);
    }

    /**
     * Stripe's check of a tax ID, or null when Stripe does not check that kind.
     *
     * @param array<string,mixed> $taxId
     *
     * @return string|null
     */
    private static function checkOf(array $taxId): ?string
    {
        $status = $taxId['verification']['status'] ?? null;

        return in_array($status, self::VAT_STATUSES, true) ? $status : null;
    }

    /**
     * Minor units as a plain amount with its currency, such as "11.99 USD".
     *
     * @param int    $minor
     * @param string $currency
     *
     * @return string
     */
    private static function format(int $minor, string $currency): string
    {
        $decimals = Money::decimals($currency);
        $sign     = $minor < 0 ? '-' : '';
        $minor    = abs($minor);
        if ($decimals === 0) {
            return $sign . $minor . ' ' . $currency;
        }
        $unit = 10 ** $decimals;

        return $sign . intdiv($minor, $unit) . '.' . str_pad((string) ($minor % $unit), $decimals, '0', STR_PAD_LEFT) . ' ' . $currency;
    }

    /**
     * Store the mode a payment was made in, for the dashboard link. Done before core settles,
     * since the result does not carry it; it is Stripe's own data and never changes money or status.
     *
     * @param Order $order
     * @param mixed $livemode
     *
     * @return void
     */
    private function rememberMode(Order $order, $livemode): void
    {
        if (is_bool($livemode)) {
            $this->note($order->getId(), self::META_LIVEMODE, $livemode);
        }
    }

    /**
     * Store one of Stripe's own values on the order. A failure is logged and never stops a payment.
     *
     * @param int             $orderId
     * @param string          $key
     * @param bool|int|string $value
     *
     * @return void
     */
    private function note(int $orderId, string $key, $value): void
    {
        try {
            if (!$this->orders->setMeta($orderId, $key, $value)) {
                error_log('Stripe: could not store ' . $key . ' on order #' . $orderId);
            }
        } catch (Throwable $e) {
            error_log('Stripe: could not store ' . $key . ' on order #' . $orderId . ': ' . $e->getMessage());
        }
    }

    /**
     * Close the session's order unpaid. Core does not compare money here, so this does.
     *
     * @param array<string,mixed> $session
     * @param string              $reason
     *
     * @return CallbackResult
     */
    private function sessionFailed(array $session, string $reason): CallbackResult
    {
        $order = $this->sessionOrder($session, null);
        if ($order === null || !self::sameAmount($order, self::sessionNet($order, $session), $session['currency'] ?? null)) {
            return CallbackResult::ignored('not an order of this site');
        }

        return CallbackResult::failed($order->getId(), $reason, (string) $session['id']);
    }

    /**
     * A charge refunded in full reverses its order. A partial refund changes nothing.
     *
     * @param array<string,mixed> $charge
     *
     * @return CallbackResult
     */
    private function fromCharge(array $charge): CallbackResult
    {
        if (($charge['refunded'] ?? false) !== true) {
            return CallbackResult::ignored('partial refund');
        }

        $intent = self::id($charge['payment_intent'] ?? null);
        $order  = $this->metaOrder($charge['metadata'] ?? null);
        if ($order === null && $intent !== null) {
            $order = $this->orders->findByRef($intent);
            if ($order === null) {
                $order = $this->metaOrder($this->api->paymentIntent($intent)['metadata'] ?? null);
            }
        }

        // A taxed charge is the gross, which the order noted when it was paid.
        $amount   = $charge['amount'] ?? null;
        $currency = $charge['currency'] ?? null;
        if ($order === null || !($order->meta(self::META_TOTAL) !== null ? self::sameGross($order, $amount, $currency) : self::sameAmount($order, $amount, $currency))) {
            return CallbackResult::ignored('not an order of this site');
        }

        return CallbackResult::refunded($order->getId(), $intent ?? (string) ($charge['id'] ?? ''));
    }

    /**
     * The order a session was opened for, when it is this site's and a Stripe order.
     *
     * @param array<string,mixed> $session
     * @param int|null            $expected
     *
     * @return Order|null
     */
    private function sessionOrder(array $session, ?int $expected): ?Order
    {
        if (!str_starts_with((string) ($session['id'] ?? ''), 'cs_')) {
            return null;
        }
        $ref   = (string) ($session['client_reference_id'] ?? '');
        $order = $this->metaOrder($session['metadata'] ?? null);
        if ($order === null || $ref !== (string) $order->getId()) {
            return null;
        }
        if ($expected !== null && $order->getId() !== $expected) {
            return null;
        }

        return $order;
    }

    /**
     * The order named by metadata this plugin wrote, or null for another site's.
     *
     * @param mixed $meta
     *
     * @return Order|null
     */
    private function metaOrder($meta): ?Order
    {
        if (!is_array($meta) || ($meta['site'] ?? null) !== $this->config->siteId) {
            return null;
        }
        $id = (string) ($meta['order_id'] ?? '');
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $id)) {
            return null;
        }
        $order = $this->orders->find((int) $id);

        return $order !== null && $order->getGateway() === self::ID ? $order : null;
    }

    /**
     * Whether Stripe's amount and currency are the order's.
     *
     * @param Order $order
     * @param mixed $minor
     * @param mixed $currency
     *
     * @return bool
     */
    private static function sameAmount(Order $order, $minor, $currency): bool
    {
        return is_int($minor)
            && is_string($currency)
            && strtoupper($currency) === strtoupper($order->getCurrency())
            && Money::toMicros($minor, $currency) === $order->getAmount();
    }

    /**
     * Whether Stripe's amount and currency are what a taxed order was charged in all.
     *
     * @param Order $order
     * @param mixed $minor
     * @param mixed $currency
     *
     * @return bool
     */
    private static function sameGross(Order $order, $minor, $currency): bool
    {
        // META_TOTAL is only noted from this order's own session, once its tax figures fit the order.
        return is_int($minor)
            && is_string($currency)
            && strtoupper($currency) === strtoupper($order->getCurrency())
            && $minor === $order->meta(self::META_TOTAL);
    }

    /**
     * The payment intent behind a paid order.
     *
     * @param Order $order
     *
     * @return string|null
     */
    private function paymentIntentOf(Order $order): ?string
    {
        $ref = (string) $order->getExternalRef();
        if (str_starts_with($ref, 'pi_')) {
            return $ref;
        }
        if (str_starts_with($ref, 'cs_')) {
            return self::id($this->api->session($ref)['payment_intent'] ?? null);
        }

        return null;
    }

    /**
     * An object's id, whether Stripe sent the id or the expanded object.
     *
     * @param mixed $value
     *
     * @return string|null
     */
    private static function id($value): ?string
    {
        if (is_array($value)) {
            $value = $value['id'] ?? null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Close the order and send the buyer back to choose again.
     *
     * @param Order  $order
     * @param string $reason
     *
     * @return CheckoutIntent
     */
    private function checkoutFailed(Order $order, string $reason): CheckoutIntent
    {
        error_log('Stripe: checkout for order #' . $order->getId() . ' failed: ' . self::short($reason));
        $this->orders->markFailed($order->getId());
        if (function_exists('osc_add_flash_error_message')) {
            osc_add_flash_error_message(__('Card payment could not be started. Please try again later.', 'stripe'));
        }

        return CheckoutIntent::redirect($this->cancelUrlFor($order));
    }

    /**
     * Where a buyer who backs out goes. A guest has no sign-in to come back to, so a guest order
     * this request may hand the key of goes to its own page with that key; Shopclass 7.2 and later.
     *
     * @param Order $order
     *
     * @return string
     */
    private function cancelUrlFor(Order $order): string
    {
        if ($order->getUserId() === 0 && function_exists('osc_billing_order_key') && osc_billing_order_key($order->getId()) !== '') {
            return osc_billing_order_return_url($order->getId());
        }

        return $this->config->cancelUrl;
    }

    /**
     * What the buyer sees they are paying for: a goods order's label on a core that has one, else the credits.
     *
     * @param Order $order
     *
     * @return string
     */
    private static function describe(Order $order): string
    {
        if (method_exists($order, 'isGoods') && $order->isGoods()) {
            return mb_substr($order->getLabel(), 0, 250);
        }

        return sprintf(__('%d credits', 'stripe'), $order->getCredits());
    }

    /**
     * One line, at most 200 characters, for a log or the admin.
     *
     * @param string $message
     *
     * @return string
     */
    private static function short(string $message): string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $message));

        return strlen($message) > 200 ? substr($message, 0, 197) . '...' : $message;
    }
}
