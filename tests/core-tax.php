<?php
/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Stripe Tax and orders that already hold a core tax line: those are charged at their own amount.
 */

require __DIR__ . '/lib/bootstrap.php';

use mindstellar\billing\CallbackResult;
use mindstellar\billing\Order;
use mindstellar\billing\PartialRefundableGateway;
use mindstellar\stripe\StripeGateway;
use mindstellar\stripe\Verified;

if (!function_exists('osc_billing_gateways')) {
    function osc_billing_gateways(): array
    {
        return array();
    }
}

const ALL_ON = array('tax' => true, 'code' => 'txcd_20030000', 'invoices' => true, 'company' => true);

/** The body and idempotency key sent for a 9.99 USD order; $taxed null means its lines cannot be read. */
$send = static function (array $config, ?bool $taxed, bool $savedCustomer = false): array {
    $http   = new FakeHttp();
    $orders = new MemoryOrders();
    $orders->emails[7] = 'buyer@example.test';
    $order  = $orders->add();
    if ($savedCustomer) {
        $orders->add(9_990_000, 'USD', 'pi_old', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', array(StripeGateway::META_CUSTOMER => 'cus_old', StripeGateway::META_LIVEMODE => false));
    }
    $orders->taxLines = $taxed === null ? null : array($order->getId() => $taxed);
    $http->on('POST', 'checkout/sessions', 200, session($order));
    $intent  = fake_gateway($http, $orders, $config)->createCheckout($order);
    $request = end($http->requests);

    return array('body' => $request['body'], 'key' => $request['headers']['Idempotency-Key'], 'params' => $http->lastParams(), 'url' => $intent->getPayload());
};

harness_section('an order that already has tax');

$taxed = $send(ALL_ON, true);
$off   = $send(array('tax' => false) + ALL_ON, true);
pin('Stripe adds no tax', null, $taxed['params']['automatic_tax'] ?? null);
pin('the price is sent plain, with no tax behaviour or tax code', array('currency' => 'usd', 'unit_amount' => '999', 'product_data' => array('name' => '100 credits')), $taxed['params']['line_items'][0]['price_data']);
pin('the session and payment carry no tax note', array(array('order_id' => '1', 'site' => SITE), array('order_id' => '1', 'site' => SITE)), array($taxed['params']['metadata'], $taxed['params']['payment_intent_data']['metadata']));
pin('invoices and company details are still asked for', array(array('enabled' => 'true'), 'required', array('enabled' => 'true')), array($taxed['params']['invoice_creation'] ?? null, $taxed['params']['billing_address_collection'] ?? null, $taxed['params']['tax_id_collection'] ?? null));
pin('it is the request sent with Stripe Tax off', $off['body'], $taxed['body']);
pin('with only Stripe Tax on, no Stripe customer is used', $send(array(), true, true)['body'], $send(array('tax' => true), true, true)['body']);
pin('its key differs from the one 0.3.0 sent with other parameters', array('checkout-' . SITE . '-1-taxed', 'checkout-' . SITE . '-1'), array($taxed['key'], $off['key']));

harness_section('an order without tax');

$plain = $send(ALL_ON, false);
pin('the request is byte for byte the one 0.3.0 sent', 'mode=payment&line_items%5B0%5D%5Bquantity%5D=1&line_items%5B0%5D%5Bprice_data%5D%5Bcurrency%5D=usd&line_items%5B0%5D%5Bprice_data%5D%5Bunit_amount%5D=999&line_items%5B0%5D%5Bprice_data%5D%5Bproduct_data%5D%5Bname%5D=100+credits&line_items%5B0%5D%5Bprice_data%5D%5Bproduct_data%5D%5Btax_code%5D=txcd_20030000&line_items%5B0%5D%5Bprice_data%5D%5Btax_behavior%5D=exclusive&client_reference_id=1&metadata%5Border_id%5D=1&metadata%5Bsite%5D=a1b2c3d4e5f60718&metadata%5Btax%5D=exclusive&payment_intent_data%5Bmetadata%5D%5Border_id%5D=1&payment_intent_data%5Bmetadata%5D%5Bsite%5D=a1b2c3d4e5f60718&payment_intent_data%5Bmetadata%5D%5Btax%5D=exclusive&success_url=https%3A%2F%2Fshop.test%2Findex.php%3Fpage%3Droute%26route%3Dstripe-return%26order%3D1%26session_id%3D%7BCHECKOUT_SESSION_ID%7D&cancel_url=https%3A%2F%2Fshop.test%2Fbuy&customer_email=buyer%40example.test&customer_creation=always&invoice_creation%5Benabled%5D=true&automatic_tax%5Benabled%5D=true&billing_address_collection=required&tax_id_collection%5Benabled%5D=true&name_collection%5Bbusiness%5D%5Benabled%5D=true&name_collection%5Bbusiness%5D%5Boptional%5D=true', $plain['body']);
pin('under the same key', 'checkout-' . SITE . '-1', $plain['key']);

harness_section('lines that cannot be read');

$unread = $send(ALL_ON, null);
pin('the buyer still goes to pay, without Stripe Tax', array('https://checkout.stripe.com/c/pay/cs_test_abc1', $taxed['body']), array($unread['url'], $unread['body']));

if (!class_exists('mindstellar\\billing\\OrderLineStore')) {
    pin('a core without order lines has no taxed order', false, (new \mindstellar\stripe\CoreOrderStore())->hasTaxLine(1));
}

harness_section('the payment of an order that already has tax');

$http    = new FakeHttp();
$orders  = new MemoryOrders();
$gateway = fake_gateway($http, $orders, ALL_ON);
$decide  = static fn (array $event): CallbackResult => $gateway->handleCallback(array(StripeGateway::TRUSTED => Verified::event($event)));

// Stripe answers as it would to the request it got: 20% on top when asked to work out the tax.
$pay = static function (Order $order) use ($http, $orders, $gateway): array {
    $orders->taxLines[$order->getId()] = true;
    $http->on('POST', 'checkout/sessions', 200, session($order));
    $gateway->createCheckout($order);
    $sent = $http->lastParams();
    $net  = (int) $sent['line_items'][0]['price_data']['unit_amount'];
    $tax  = isset($sent['automatic_tax']) ? intdiv($net, 5) : 0;

    return session($order, array(
        'metadata'        => $sent['metadata'],
        'amount_subtotal' => $net,
        'amount_total'    => $net + $tax,
        'total_details'   => array('amount_discount' => 0, 'amount_shipping' => 0, 'amount_tax' => $tax),
    ));
};

$order   = $orders->add(10_000_000, 'USD');
$session = $pay($order);
pin('the buyer pays the order\'s amount, not tax on top of it', 1000, $session['amount_total']);
$r = $decide(event('checkout.session.completed', $session));
pin('which settles the order', array(CallbackResult::OUTCOME_PAID, 10_000_000), array($r->getOutcome(), $r->getAmount()));
pin('with no Stripe tax noted', array(null, null), array($orders->find($order->getId())->meta(StripeGateway::META_TOTAL), $orders->find($order->getId())->meta(StripeGateway::META_VAT_AMOUNT)));
pin('another amount goes to core as it is, for core to refuse', 12_000_000, $decide(event('checkout.session.completed', array('amount_total' => 1200, 'total_details' => array('amount_tax' => 0)) + $session))->getAmount());

$orders->set($order->getId(), Order::STATUS_PAID, 'pi_test_1');
$paid   = $orders->find($order->getId());
$charge = array('id' => 'ch_1', 'object' => 'charge', 'amount' => $session['amount_total'], 'amount_refunded' => $session['amount_total'], 'currency' => 'usd', 'refunded' => true, 'payment_intent' => 'pi_test_1', 'metadata' => $session['metadata']);
$http->on('POST', 'refunds', 200, array('id' => 're_1', 'status' => 'succeeded'));
if (interface_exists(PartialRefundableGateway::class)) {
    $gateway->refundPart($paid, 4_000_000, 'order:1:refund:1');
    pin('a part refund sends that part back', '400', $http->lastParams()['amount']);
}
pin('a full refund is accepted', CallbackResult::OUTCOME_REFUNDED, $gateway->refund($paid)->getOutcome());
pin('and sends the whole payment back', null, $http->lastParams()['amount'] ?? null);
pin('Stripe\'s word of it refunds the order', CallbackResult::OUTCOME_REFUNDED, $decide(event('charge.refunded', $charge))->getOutcome());

harness_section('a session 0.3.0 opened with Stripe Tax for such an order');

$old = static fn (Order $o, array $over = array()): array => session($o, $over + array(
    'metadata'        => array('order_id' => (string) $o->getId(), 'site' => SITE, 'tax' => 'exclusive'),
    'amount_subtotal' => 999,
    'amount_total'    => 1199,
    'total_details'   => array('amount_discount' => 0, 'amount_shipping' => 0, 'amount_tax' => 200),
));
$order = $orders->add(9_990_000, 'USD', 'cs_test_old');
$orders->taxLines[$order->getId()] = true;
$r = $decide(event('checkout.session.completed', $old($order)));
pin('its payment still settles the order', array(CallbackResult::OUTCOME_PAID, 9_990_000), array($r->getOutcome(), $r->getAmount()));
pin('and what Stripe took is noted, so a refund gives it all back', 1199, $orders->find($order->getId())->meta(StripeGateway::META_TOTAL));
$order = $orders->add(9_990_000, 'USD', 'cs_test_old2');
$orders->taxLines[$order->getId()] = true;
pin('its expiry still closes the order', CallbackResult::OUTCOME_FAILED, $decide(event('checkout.session.expired', $old($order, array('status' => 'expired', 'payment_status' => 'unpaid'))))->getOutcome());

exit(harness_result());
