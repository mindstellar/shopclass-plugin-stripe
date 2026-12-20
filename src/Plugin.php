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
use mindstellar\billing\Order;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\job\Job;
use mindstellar\settings\SettingsPageRegistry;
use mindstellar\stripe\Http\CurlClient;
use Params;
use Throwable;

/**
 * The wiring: registration, the return page, background jobs and admin notices.
 */
final class Plugin
{
    /** Settings page id, and the preference section its values live in. */
    public const PAGE = 'stripe';

    /** Route the buyer comes back to from Stripe Checkout. */
    public const ROUTE_RETURN = 'stripe-return';

    /** Job that re-fetches one event from Stripe and settles it. */
    public const JOB_EVENT = 'stripe.event';

    /** Daily job that checks pending orders Stripe never told us about. */
    public const JOB_RECONCILE = 'stripe.reconcile';

    /** fn(): StripeGateway -- replaces the real gateway in tests. */
    public static ?Closure $factory = null;

    /**
     * Make this install's site id, unless one survives from an earlier install.
     *
     * @return void
     */
    public static function install(): void
    {
        Config::siteId();
    }

    /**
     * Remove the stored settings. The site id stays, so orders still in flight settle after a reinstall.
     *
     * @return void
     */
    public static function uninstall(): void
    {
        foreach (array_keys(self::core(SettingsPageRegistry::class)->fields(self::PAGE)) as $name) {
            osc_delete_preference($name, self::PAGE);
        }
    }

    /**
     * The gateway, built on the current settings.
     *
     * @return StripeGateway
     */
    public static function gateway(): StripeGateway
    {
        if (self::$factory !== null) {
            return (self::$factory)();
        }

        return new StripeGateway(Config::fromSettings(), new CurlClient(), new CoreOrderStore());
    }

    /**
     * A core registry: getInstance() on Shopclass 7.0, instance() on 6.4.
     *
     * @param class-string $class
     *
     * @return mixed
     */
    private static function core(string $class)
    {
        return method_exists($class, 'getInstance') ? $class::getInstance() : $class::instance();
    }

    /**
     * Register the gateway while billing is on, and hand it back.
     *
     * @param PaymentGatewayRegistry|null $registry Passed by core's register_payment_gateways hook
     *
     * @return StripeGateway|null
     */
    public static function register($registry = null): ?StripeGateway
    {
        if (!osc_billing_enabled()) {
            return null;
        }
        $gateway = self::gateway();
        $registry = $registry instanceof PaymentGatewayRegistry ? $registry : self::core(PaymentGatewayRegistry::class);
        $registry->register($gateway);

        return $gateway;
    }

    /**
     * The URL to paste into Stripe as the webhook endpoint.
     *
     * @return string
     */
    public static function webhookUrl(): string
    {
        return osc_base_url(true) . '?page=billing&action=callback&gateway=' . StripeGateway::ID;
    }

    /**
     * The buyer is back from Stripe Checkout. Look the session up at Stripe and settle it.
     *
     * @return void
     */
    public static function returnPage(): void
    {
        osc_redirect_to(self::returnTarget(self::register(), new CoreOrderStore(), Params::getParamInt('order'), Params::getParamString('session_id')));
    }

    /**
     * The return page's answer: settle the order when the visitor may see it, then where to send them.
     *
     * @param StripeGateway|null $gateway   Null while billing is off
     * @param OrderStore         $orders
     * @param int                $orderId
     * @param string             $sessionId From the URL
     *
     * @return string
     */
    public static function returnTarget(?StripeGateway $gateway, OrderStore $orders, int $orderId, string $sessionId): string
    {
        if (self::mustSignIn()) {
            return osc_user_login_url();
        }
        $status = self::settleReturn($gateway, $orders, $orderId, (int) osc_logged_user_id(), $sessionId);
        if (!osc_billing_enabled()) {
            return self::homeUrl();
        }

        return $status !== '' && function_exists('osc_billing_order_return_url') ? osc_billing_order_return_url($orderId) : osc_billing_orders_url();
    }

    /**
     * The return page's work: check the visitor may see the order, settle it, flash where it stands.
     * Stripe is asked only for a pending order whose stored session is the one in the URL.
     *
     * @param StripeGateway|null $gateway   Null while billing is off
     * @param OrderStore         $orders
     * @param int                $orderId
     * @param int                $userId    The signed-in buyer, 0 for none
     * @param string             $sessionId From the URL
     *
     * @return string the order's status afterwards, or '' when it was refused
     */
    public static function settleReturn(?StripeGateway $gateway, OrderStore $orders, int $orderId, int $userId, string $sessionId): string
    {
        $order = $orders->find($orderId);
        if ($gateway === null
            || $order === null
            || !self::canView($order, $userId)
            || $order->getGateway() !== StripeGateway::ID
        ) {
            osc_add_flash_error_message(__('That order is not available.', 'stripe'));

            return '';
        }

        $before = $order->getStatus();
        $ref    = (string) $order->getExternalRef();
        if ($order->isPending() && $sessionId !== '' && hash_equals($ref, $sessionId)) {
            try {
                $gateway->processSession($sessionId, $order->getId());
            } catch (Throwable $e) {
                // Stripe or the database did not answer. The webhook and the daily check settle it later.
                error_log('Stripe: return page for order #' . $order->getId() . ': ' . $e->getMessage());
            }
        }

        $now   = $orders->find($order->getId());
        $after = $now === null ? '' : $now->getStatus();
        self::flashOutcome($order->getId(), $before, $after, method_exists($order, 'isGoods') && $order->isGoods());

        return $after;
    }

    /**
     * Whether the visitor may see the order. Shopclass 7.2 also lets in the holder of a guest order's
     * key; older cores only the signed-in owner.
     *
     * @param Order $order
     * @param int   $userId The signed-in user, 0 for none
     *
     * @return bool
     */
    public static function canView(Order $order, int $userId): bool
    {
        return function_exists('osc_billing_can_view_order')
            ? osc_billing_can_view_order($order->getId())
            : $userId > 0 && $order->getUserId() === $userId;
    }

    /**
     * Whether to send the visitor to sign in first: not signed in and holding no order key.
     *
     * @return bool
     */
    private static function mustSignIn(): bool
    {
        return !osc_is_web_user_logged_in()
            && (!function_exists('osc_billing_can_view_order') || Params::getParamString('key') === '');
    }

    /**
     * The URL with a guest order's key added, so the buyer can come back to it without a sign-in.
     * Unchanged for an account order and on cores before Shopclass 7.2.
     *
     * @param string $url
     * @param int    $orderId
     *
     * @return string
     */
    public static function withKey(string $url, int $orderId): string
    {
        $key = function_exists('osc_billing_order_key') ? osc_billing_order_key($orderId) : '';

        return $key === '' ? $url : $url . (str_contains($url, '?') ? '&' : '?') . 'key=' . rawurlencode($key);
    }

    /**
     * The e-mail the buyer gave at checkout, else their account's.
     *
     * @param Order      $order
     * @param OrderStore $orders
     *
     * @return string|null
     */
    public static function buyerEmail(Order $order, OrderStore $orders): ?string
    {
        $buyer = $order->meta('_buyer');
        $email = is_array($buyer) ? trim((string) ($buyer['email'] ?? '')) : '';

        return $email !== '' ? $email : $orders->buyerEmail($order->getUserId());
    }

    /**
     * Tell the buyer where their order stands.
     *
     * @param int    $orderId
     * @param string $before Status before the return page ran
     * @param string $after  Status now
     * @param bool   $goods  The order is for goods, not credits
     *
     * @return void
     */
    public static function flashOutcome(int $orderId, string $before, string $after, bool $goods = false): void
    {
        $settled = defined('mindstellar\\billing\\Order::SETTLED') ? Order::SETTLED : array(Order::STATUS_PAID);
        if (in_array($after, $settled, true)) {
            osc_add_flash_ok_message(in_array($before, $settled, true)
                ? sprintf(__('Order #%d is paid.', 'stripe'), $orderId)
                : ($goods
                    ? sprintf(__('Payment received for order #%d.', 'stripe'), $orderId)
                    : sprintf(__('Payment for order #%d received. Credits added.', 'stripe'), $orderId)));
        } elseif ($after === Order::STATUS_PENDING) {
            osc_add_flash_info_message(sprintf(__('Payment for order #%d is processing. Credits are added once Stripe confirms it.', 'stripe'), $orderId));
        } else {
            osc_add_flash_warning_message(sprintf(__('Order #%d was not paid.', 'stripe'), $orderId));
        }
    }

    /**
     * Register the job handlers. Cron does not run init, so each registers the gateway itself.
     *
     * @return void
     */
    public static function registerJobs(): void
    {
        osc_job_register_handler(self::JOB_EVENT, static function (Job $job): void {
            $gateway = self::register();
            if ($gateway === null) {
                throw new \RuntimeException('billing is switched off');
            }
            $gateway->processEvent((string) $job->get('event', ''));
        });
        osc_job_register_handler(self::JOB_RECONCILE, static function (Job $job): void {
            $gateway = self::register();
            if ($gateway !== null && $gateway->hasKeys()) {
                $gateway->reconcile();
            }
        });

        osc_job_describe(self::JOB_EVENT, __('Record a Stripe payment', 'stripe'), static function (array $payload): string {
            return (string) ($payload['event'] ?? '');
        });
        osc_job_describe(self::JOB_RECONCILE, __('Check pending Stripe orders', 'stripe'));
    }

    /**
     * Queue the daily check, once.
     *
     * @return void
     */
    public static function daily(): void
    {
        if (osc_billing_enabled()) {
            osc_job_ensure(self::JOB_RECONCILE);
        }
    }

    /**
     * Mail the site's contact address when a Stripe job stops retrying.
     *
     * @param string $type
     * @param mixed  $payload
     * @param string $error
     * @param int    $id
     *
     * @return void
     */
    public static function jobGaveUp($type, $payload = array(), $error = '', $id = 0): void
    {
        if ($type !== self::JOB_EVENT && $type !== self::JOB_RECONCILE) {
            return;
        }

        $event = is_array($payload) ? (string) ($payload['event'] ?? '') : '';
        $lines = array(
            __('A Stripe payment could not be recorded after several tries.', 'stripe'),
            $event !== '' ? sprintf(__('Stripe event: %s', 'stripe'), $event) : '',
            sprintf(__('Error: %s', 'stripe'), (string) $error),
            sprintf(__('Retry it under Tools > System info > Jobs (job #%d), and check the order in Billing > Orders.', 'stripe'), (int) $id),
        );
        $body = '';
        foreach (array_filter($lines) as $line) {
            $body .= '<p>' . osc_esc_html($line) . '</p>';
        }

        error_log('Stripe: job #' . (int) $id . ' (' . $type . ') gave up: ' . $error);
        try {
            osc_sendMail(array(
                'to'      => osc_contact_email(),
                'subject' => __('Stripe: a payment needs checking', 'stripe'),
                'body'    => $body,
            ));
        } catch (Throwable $e) {
            error_log('Stripe: could not mail the admin: ' . $e->getMessage());
        }
    }

    /**
     * A notice on every admin page while test mode is on.
     *
     * @return void
     */
    public static function adminNotice(): void
    {
        if (!osc_billing_enabled() || osc_settings_value(self::PAGE, 'mode') === 'live') {
            return;
        }
        echo '<div class="flashmessage flashmessage-warning" role="status">'
            . osc_esc_html(__('Stripe is in test mode: no real money is taken. Switch to live mode before the site takes payments.', 'stripe'))
            . ' <a href="' . osc_esc_html(osc_settings_page_url(self::PAGE)) . '">'
            . osc_esc_html(__('Stripe settings', 'stripe')) . '</a></div>';
    }

    /**
     * Rows for the admin order page: the buyer's company and VAT number, Stripe's check of it,
     * and the tax figures. Only for Stripe orders; plain text, which core escapes.
     *
     * @param mixed $rows  list of array{label:string,value:string}
     * @param mixed $order
     *
     * @return mixed the rows, with this order's added
     */
    public static function orderDetails($rows, $order = null)
    {
        if (!is_array($rows) || !$order instanceof Order || $order->getGateway() !== StripeGateway::ID) {
            return $rows;
        }
        $text = static fn (string $key): string => is_string($order->meta($key)) ? trim($order->meta($key)) : '';

        $vat = array();
        foreach (array_filter(explode(', ', $text(StripeGateway::META_VAT_ID))) as $id) {
            // Noted as "type value"; the admin needs only the number.
            $vat[] = str_contains($id, ' ') ? substr($id, strpos($id, ' ') + 1) : $id;
        }
        $checks = array(
            'verified'    => __('Verified', 'stripe'),
            'unverified'  => __('Not verified', 'stripe'),
            'pending'     => __('Checking', 'stripe'),
            'unavailable' => __('Not available', 'stripe'),
        );
        $found = array(
            array(__('Company', 'stripe'), $text(StripeGateway::META_COMPANY)),
            array(__('VAT number', 'stripe'), implode(', ', $vat)),
            array(__('VAT check', 'stripe'), $vat !== array() ? ($checks[$text(StripeGateway::META_VAT_STATUS)] ?? '') : ''),
            array(__('Net', 'stripe'), $text(StripeGateway::META_VAT_NET)),
            array(__('VAT', 'stripe'), $text(StripeGateway::META_VAT_AMOUNT)),
            array(__('Total', 'stripe'), $text(StripeGateway::META_VAT_TOTAL)),
        );
        foreach ($found as [$label, $value]) {
            if ($value !== '') {
                $rows[] = array('label' => $label, 'value' => $value);
            }
        }

        return $rows;
    }

    private static function homeUrl(): string
    {
        return function_exists('osc_home_url') ? osc_home_url() : osc_base_url();
    }
}
