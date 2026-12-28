<?php
/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The checkout session's invoice, tax and company details parameters, and the Stripe customer
 * a returning buyer pays as.
 */

require __DIR__ . '/lib/bootstrap.php';

use mindstellar\billing\Order;
use mindstellar\stripe\StripeGateway;

if (!function_exists('osc_billing_gateways')) {
    function osc_billing_gateways(): array
    {
        return array();
    }
}

$checkout = static function (array $config, ?MemoryOrders $orders = null, ?Order $order = null) use (&$http): array {
    $http   = new FakeHttp();
    $orders = $orders ?? new MemoryOrders();
    $orders->emails[7] = 'buyer@example.test';
    $order  = $order ?? $orders->add(9_990_000, 'USD');
    $http->on('POST', 'checkout/sessions', 200, session($order));
    fake_gateway($http, $orders, $config)->createCheckout($order);

    return $http->lastParams();
};

harness_section('every setting off');

$checkout(array());
pin('the request is byte for byte the one 0.2.1 sent', 'mode=payment&line_items%5B0%5D%5Bquantity%5D=1&line_items%5B0%5D%5Bprice_data%5D%5Bcurrency%5D=usd&line_items%5B0%5D%5Bprice_data%5D%5Bunit_amount%5D=999&line_items%5B0%5D%5Bprice_data%5D%5Bproduct_data%5D%5Bname%5D=100+credits&client_reference_id=1&metadata%5Border_id%5D=1&metadata%5Bsite%5D=a1b2c3d4e5f60718&payment_intent_data%5Bmetadata%5D%5Border_id%5D=1&payment_intent_data%5Bmetadata%5D%5Bsite%5D=a1b2c3d4e5f60718&success_url=https%3A%2F%2Fshop.test%2Findex.php%3Fpage%3Droute%26route%3Dstripe-return%26order%3D1%26session_id%3D%7BCHECKOUT_SESSION_ID%7D&cancel_url=https%3A%2F%2Fshop.test%2Fbuy&customer_email=buyer%40example.test', end($http->requests)['body']);

$orders = new MemoryOrders();
$orders->add(9_990_000, 'USD', 'pi_old', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', array(StripeGateway::META_CUSTOMER => 'cus_old', StripeGateway::META_LIVEMODE => false));
$p = $checkout(array(), $orders);
pin('a saved customer is not used while the settings are off', array(null, 'buyer@example.test'), array($p['customer'] ?? null, $p['customer_email'] ?? null));

harness_section('Stripe invoices');

$p = $checkout(array('invoices' => true));
pin('Stripe makes the invoice', array('enabled' => 'true'), $p['invoice_creation'] ?? null);
pin('for a new Stripe customer', 'always', $p['customer_creation'] ?? null);
pin('with the buyer\'s e-mail', 'buyer@example.test', $p['customer_email'] ?? null);
pin('and no tax or company details', array(null, null, null, null), array($p['automatic_tax'] ?? null, $p['billing_address_collection'] ?? null, $p['tax_id_collection'] ?? null, $p['name_collection'] ?? null));

harness_section('Stripe Tax');

$p = $checkout(array('tax' => true));
pin('Stripe works out the tax', array('enabled' => 'true'), $p['automatic_tax'] ?? null);
pin('on a price without tax', 'exclusive', $p['line_items'][0]['price_data']['tax_behavior'] ?? null);
pin('with no tax code unless one is set', array('name' => '100 credits'), $p['line_items'][0]['price_data']['product_data']);
pin('no invoice unless asked for', null, $p['invoice_creation'] ?? null);

$p = $checkout(array('tax' => true, 'behavior' => 'inclusive', 'code' => 'txcd_20030000'));
pin('or on a price that holds the tax', 'inclusive', $p['line_items'][0]['price_data']['tax_behavior'] ?? null);
pin('with the product tax code', array('name' => '100 credits', 'tax_code' => 'txcd_20030000'), $p['line_items'][0]['price_data']['product_data']);
pin('the amount is still the order\'s', '999', $p['line_items'][0]['price_data']['unit_amount']);

harness_section('company details');

$p = $checkout(array('company' => true));
pin('a billing address is required', 'required', $p['billing_address_collection'] ?? null);
pin('a tax ID can be given', array('enabled' => 'true'), $p['tax_id_collection'] ?? null);
pin('and the business name, optional for a private buyer', array('business' => array('enabled' => 'true', 'optional' => 'true')), $p['name_collection'] ?? null);
$p = $checkout(array('company' => true, 'tax_id' => true));
pin('a tax ID can be made required', array('enabled' => 'true', 'required' => 'if_supported'), $p['tax_id_collection'] ?? null);

harness_section('a returning buyer');

$orders = new MemoryOrders();
$orders->add(9_990_000, 'USD', 'pi_1', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', array(StripeGateway::META_CUSTOMER => 'cus_first', StripeGateway::META_LIVEMODE => false));
$orders->add(9_990_000, 'USD', 'pi_2', Order::STATUS_PAID, 'stripe', '2026-01-02 00:00:00', array(StripeGateway::META_CUSTOMER => 'cus_newest', StripeGateway::META_LIVEMODE => false));
$orders->add(9_990_000, 'USD', 'pi_3', Order::STATUS_PAID, 'stripe', '2026-01-03 00:00:00', array(StripeGateway::META_CUSTOMER => 'cus_live', StripeGateway::META_LIVEMODE => true));
$orders->add(9_990_000, 'USD', 'pi_4', Order::STATUS_PAID, 'stripe', '2026-01-04 00:00:00', array(StripeGateway::META_CUSTOMER => 'cus_other', StripeGateway::META_LIVEMODE => false), 8);
$p = $checkout(array('invoices' => true, 'company' => true), $orders);
pin('pays as the customer of their newest order paid in this mode', 'cus_newest', $p['customer'] ?? null);
pin('whose name and address Stripe updates', array('name' => 'auto', 'address' => 'auto'), $p['customer_update'] ?? null);
pin('with no e-mail and no new customer', array(null, null), array($p['customer_email'] ?? null, $p['customer_creation'] ?? null));

$live = $checkout(array('invoices' => true, 'mode' => 'live'), $orders);
pin('a live checkout takes the live customer', 'cus_live', $live['customer'] ?? null);

$stranger = new MemoryOrders();
$stranger->add(9_990_000, 'USD', 'pi_x', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', array(StripeGateway::META_CUSTOMER => 'cus_other', StripeGateway::META_LIVEMODE => false), 8);
pin('another account\'s customer is never used', array(null, 'always'), array(($p = $checkout(array('invoices' => true), $stranger))['customer'] ?? null, $p['customer_creation'] ?? null));

$guests = new MemoryOrders();
$guests->add(9_990_000, 'USD', 'pi_g1', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', array('_buyer' => array('email' => 'guest@example.test'), StripeGateway::META_CUSTOMER => 'cus_guest', StripeGateway::META_LIVEMODE => false), 0);
$guests->add(9_990_000, 'USD', 'pi_g2', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', array('_buyer' => array('email' => 'other@example.test'), StripeGateway::META_CUSTOMER => 'cus_guest2', StripeGateway::META_LIVEMODE => false), 0);
$again = $guests->add(9_990_000, 'USD', null, Order::STATUS_PENDING, 'stripe', '2026-01-02 00:00:00', array('_buyer' => array('email' => 'guest@example.test')), 0);
$guestParams = $checkout(array('tax' => true), $guests, $again);
pin('a guest with an e-mail an earlier guest used gets no saved customer', null, $guestParams['customer'] ?? null);
pin('so Stripe makes a new one', 'always', $guestParams['customer_creation'] ?? null);

$throwing = new class () implements \mindstellar\stripe\OrderStore {
    public MemoryOrders $inner;
    public array $emails = array();

    public function __construct()
    {
        $this->inner = new MemoryOrders();
    }
    public function find(int $id): ?Order
    {
        return $this->inner->find($id);
    }
    public function findByRef(string $ref): ?Order
    {
        return $this->inner->findByRef($ref);
    }
    public function attachSession(int $orderId, string $sessionId): bool
    {
        return $this->inner->attachSession($orderId, $sessionId);
    }
    public function setMeta(int $orderId, string $key, $value): bool
    {
        return $this->inner->setMeta($orderId, $key, $value);
    }
    public function markFailed(int $orderId): void
    {
        $this->inner->markFailed($orderId);
    }
    public function stalePending(int $seconds, int $limit): array
    {
        return array();
    }
    public function buyerEmail(int $userId): ?string
    {
        return 'buyer@example.test';
    }
    public function lastCustomer(Order $order, bool $live): ?string
    {
        throw new RuntimeException('database is down');
    }
    public function refunded(int $orderId): int
    {
        return 0;
    }
    public function hasTaxLine(int $orderId): bool
    {
        return false;
    }
};
$http  = new FakeHttp();
$order = $throwing->inner->add();
$http->on('POST', 'checkout/sessions', 200, session($order));
$intent = (new StripeGateway(fake_config(array('invoices' => true)), $http, $throwing))->createCheckout($order);
pin('a failed lookup still opens the checkout, with a new customer', array(session($order)['url'], 'always'), array($intent->getPayload(), $http->lastParams()['customer_creation'] ?? null));

harness_section('a saved customer deleted in Stripe');

$order = $orders->add(9_990_000, 'USD');
$seq   = new class () implements \mindstellar\stripe\Http\HttpClient {
    public array $requests = array();
    public array $answers  = array();

    public function send(string $method, string $url, array $headers, ?string $body = null): array
    {
        $this->requests[] = array('method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body);

        return array_shift($this->answers) ?? array('status' => 500, 'body' => '{}');
    }
};
$seq->answers = array(
    array('status' => 400, 'body' => json_encode(array('error' => array('message' => "No such customer: 'cus_newest'")))),
    array('status' => 200, 'body' => json_encode(session($order))),
);
$intent = (new StripeGateway(fake_config(array('invoices' => true)), $seq, $orders))->createCheckout($order);
parse_str((string) $seq->requests[0]['body'], $firstTry);
parse_str((string) $seq->requests[1]['body'], $secondTry);
pin('the first try names the saved customer', 'cus_newest', $firstTry['customer'] ?? null);
pin('Stripe\'s refusal is tried once more with a new customer', array(null, null, 'always', 'buyer@example.test'), array($secondTry['customer'] ?? null, $secondTry['customer_update'] ?? null, $secondTry['customer_creation'] ?? null, $secondTry['customer_email'] ?? null));
pin('under its own idempotency key', 'checkout-' . SITE . '-' . $order->getId() . '-new', $seq->requests[1]['headers']['Idempotency-Key']);
pin('and the buyer goes to pay', session($order)['url'], $intent->getPayload());

$seq->requests = array();
$seq->answers  = array(array('status' => 400, 'body' => json_encode(array('error' => array('message' => 'Invalid currency')))));
$other = $orders->add(9_990_000, 'USD');
(new StripeGateway(fake_config(array('invoices' => true)), $seq, $orders))->createCheckout($other);
pin('any other refusal is not tried again', 1, count($seq->requests));

harness_section('the paying customer is saved on the order');

$http   = new FakeHttp();
$orders = new MemoryOrders();
$gw     = fake_gateway($http, $orders);
$order  = $orders->add(9_990_000, 'USD', 'cs_test_abc1');
$http->on('GET', 'checkout/sessions/cs_test_abc1', 200, session($order, array('customer' => 'cus_new')));
$gw->processSession('cs_test_abc1', 1);
pin('a paid session stores its customer', 'cus_new', $orders->find(1)->meta(StripeGateway::META_CUSTOMER));
pin('which the next checkout finds', 'cus_new', $orders->lastCustomer($orders->add(), false));
$plain = $orders->add(9_990_000, 'USD', 'cs_test_abc3');
$http->on('GET', 'checkout/sessions/cs_test_abc3', 200, session($plain));
$gw->processSession('cs_test_abc3', 3);
pin('a session with no customer stores none', null, $orders->find(3)->meta(StripeGateway::META_CUSTOMER));

harness_section('Stripe Tax status on the settings page');

$http = new FakeHttp();
$gw   = fake_gateway($http, new MemoryOrders());
$http->on('GET', 'tax/settings', 200, array('status' => 'active'));
pin('active settings are ready', true, $gw->taxReady());
$http->on('GET', 'tax/settings', 200, array('status' => 'pending'));
pin('pending settings are not ready', false, $gw->taxReady());
$http->down('GET', 'tax/settings');
pin('an unreachable Stripe gives no answer, not a false warning', null, $gw->taxReady());
pin('the link opens the test-mode tax settings', 'https://dashboard.stripe.com/test/settings/tax', $gw->taxSettingsUrl());

$http = new FakeHttp();
pin('with no key Stripe is not asked', array(null, 0), array(fake_gateway($http, new MemoryOrders(), array('secret' => ''))->taxReady(), count($http->requests)));

exit(harness_result());
