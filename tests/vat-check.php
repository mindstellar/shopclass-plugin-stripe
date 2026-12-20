<?php
/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Stripe's check of the buyer's VAT number: noted when the order is paid, and updated by
 * customer.tax_id.updated on the orders it belongs to.
 */

require __DIR__ . '/lib/bootstrap.php';

use mindstellar\billing\CallbackResult;
use mindstellar\billing\Order;
use mindstellar\stripe\Http\HttpException;
use mindstellar\stripe\StripeGateway;
use mindstellar\stripe\Verified;

$http    = new FakeHttp();
$orders  = new MemoryOrders();
$gateway = fake_gateway($http, $orders);
$decide  = static fn (array $event): CallbackResult => $gateway->handleCallback(array(StripeGateway::TRUSTED => Verified::event($event)));

$taxId = static fn (string $status, string $customer = 'cus_a', string $value = 'DE123456789', string $id = 'txi_1'): array => array(
    'id'           => $id,
    'object'       => 'tax_id',
    'customer'     => $customer,
    'type'         => 'eu_vat',
    'value'        => $value,
    'verification' => array('status' => $status),
);
$buyer = array('customer' => 'cus_a', 'customer_details' => array('business_name' => 'Acme GmbH', 'tax_ids' => array(array('type' => 'eu_vat', 'value' => 'DE123456789'))));
$status = static fn (Order $order) => $orders->find($order->getId())->meta(StripeGateway::META_VAT_STATUS);

pin('the status meta key', 'stripe_vat_id_status', StripeGateway::META_VAT_STATUS);
check('the event is one the admin selects', in_array('customer.tax_id.updated', StripeGateway::EVENTS, true));

harness_section('the check is noted when the order is paid');

$paid = $orders->add(9_990_000, 'USD', 'cs_test_abc1');
$http->on('GET', 'customers/cus_a/tax_ids', 200, array('data' => array($taxId('unverified', 'cus_a', 'FR000'), $taxId('verified'))));
$decide(event('checkout.session.completed', session($paid, $buyer)));
pin('Stripe\'s answer for that tax ID', 'verified', $status($paid));

$slow = $orders->add(9_990_000, 'USD', 'cs_test_abc2');
$http->down('GET', 'customers/cus_a/tax_ids');
$decide(event('checkout.session.completed', session($slow, $buyer)));
pin('Stripe out of reach still settles, as checking', array('pending', 'eu_vat DE123456789'), array($status($slow), $orders->find($slow->getId())->meta(StripeGateway::META_VAT_ID)));

$plain = $orders->add(9_990_000, 'USD', 'cs_test_abc3');
$before = count($http->requests);
$decide(event('checkout.session.completed', session($plain, array('customer' => 'cus_a'))));
pin('no tax ID: no status, and Stripe is not asked', array(null, $before + 1), array($status($plain), count($http->requests)));

harness_section('customer.tax_id.updated');

$http   = new FakeHttp();
$orders = new MemoryOrders();
$vat    = array(StripeGateway::META_CUSTOMER => 'cus_a', StripeGateway::META_VAT_ID => 'eu_vat DE123456789', StripeGateway::META_VAT_STATUS => 'pending');
$mine   = $orders->add(9_990_000, 'USD', 'pi_1', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', $vat);
$other  = $orders->add(9_990_000, 'USD', 'pi_2', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', array(StripeGateway::META_CUSTOMER => 'cus_b') + $vat);
$site   = $orders->add(9_990_000, 'USD', 'pi_3', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', $vat);
$newId  = $orders->add(9_990_000, 'USD', 'pi_4', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', array(StripeGateway::META_VAT_ID => 'eu_vat DE999') + $vat);
$gateway = fake_gateway($http, $orders);
$decide  = static fn (array $event): CallbackResult => $gateway->handleCallback(array(StripeGateway::TRUSTED => Verified::event($event)));
$status  = static fn (Order $order) => $orders->find($order->getId())->meta(StripeGateway::META_VAT_STATUS);
$http->on('GET', 'customers/cus_a/tax_ids/txi_1', 200, $taxId('verified'));
$http->on('GET', 'checkout/sessions', 200, array('data' => array(
    session($mine, array('customer' => 'cus_a')),
    session($other, array('customer' => 'cus_a')),
    session($site, array('customer' => 'cus_a', 'metadata' => array('order_id' => (string) $site->getId(), 'site' => 'another-site'))),
    session($newId, array('customer' => 'cus_a')),
)));

$forged = $taxId('unverified');
$r      = $decide(event('customer.tax_id.updated', $forged));
pin('the matching order takes the status Stripe sends when asked, not the body\'s', 'verified', $status($mine));
check('read from Stripe', in_array('https://api.stripe.com/v1/customers/cus_a/tax_ids/txi_1', array_column($http->requests, 'url'), true));
check('sessions listed for that customer', in_array('https://api.stripe.com/v1/checkout/sessions?customer=cus_a&limit=100', array_column($http->requests, 'url'), true));
pin('another customer\'s order is untouched', 'pending', $status($other));
pin('another site\'s order is untouched', 'pending', $status($site));
pin('an order with another tax ID is untouched', 'pending', $status($newId));
pin('one order noted', 'tax ID check noted on 1 order(s)', $r->getMessage());
pin('core is told nothing to settle', CallbackResult::OUTCOME_IGNORED, $r->getOutcome());

$snapshot = array_map(static fn (Order $o): array => $o->getMeta(), $orders->orders);
$r        = $decide(event('customer.tax_id.updated', $forged));
pin('a repeat event changes nothing', array('no order to update', $snapshot), array($r->getMessage(), array_map(static fn (Order $o): array => $o->getMeta(), $orders->orders)));

$http->on('GET', 'customers/cus_a/tax_ids/txi_1', 200, $taxId('unverified', 'cus_a', 'DE000000000'));
$decide(event('customer.tax_id.updated', $taxId('unverified')));
pin('Stripe\'s value decides which orders match', 'verified', $status($mine));

$http->on('GET', 'customers/cus_a/tax_ids/txi_1', 200, $taxId('unverified', 'cus_b'));
$decide(event('customer.tax_id.updated', $taxId('unverified')));
pin('a tax ID Stripe gives another customer is ignored', 'verified', $status($mine));

$r = $decide(event('customer.tax_id.updated', $taxId('verified', 'cus_unknown')));
pin('an unknown customer is ignored, not an error', array(CallbackResult::OUTCOME_IGNORED, 'no such tax ID'), array($r->getOutcome(), $r->getMessage()));

$r = $decide(event('customer.tax_id.updated', array('id' => 'txi_1', 'customer' => '../x')));
pin('a malformed customer is not looked up', 'not a customer\'s tax ID', $r->getMessage());

$http->down('GET', 'checkout/sessions');
$http->on('GET', 'customers/cus_a/tax_ids/txi_1', 200, $taxId('unverified'));
$GLOBALS['input'] = array('', '');
deliver(event('customer.tax_id.updated', $taxId('unverified'), false, 'evt_tax_1'));
$r = $gateway->handleCallback(array());
pin('a signed event Stripe cannot answer for is queued', array(array('evt_tax_1'), true), array($GLOBALS['queued'], $r->isRetryable()));

harness_section('an order with several tax IDs');

$http   = new FakeHttp();
$orders = new MemoryOrders();
$two    = array(StripeGateway::META_CUSTOMER => 'cus_a', StripeGateway::META_VAT_ID => 'eu_vat DE123456789, eu_vat FR000', StripeGateway::META_VAT_STATUS => 'pending');
$multi  = $orders->add(9_990_000, 'USD', 'pi_5', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', $two);
$gateway = fake_gateway($http, $orders);
$decide  = static fn (array $event): CallbackResult => $gateway->handleCallback(array(StripeGateway::TRUSTED => Verified::event($event)));
$status  = static fn (Order $order) => $orders->find($order->getId())->meta(StripeGateway::META_VAT_STATUS);
$http->on('GET', 'customers/cus_a/tax_ids/txi_2', 200, $taxId('unverified', 'cus_a', 'FR000', 'txi_2'));
$http->on('GET', 'checkout/sessions', 200, array('data' => array(session($multi, array('customer' => 'cus_a')))));
$decide(event('customer.tax_id.updated', $taxId('unverified', 'cus_a', 'FR000', 'txi_2')));
pin('an update for any one of its tax IDs reaches the order', 'unverified', $status($multi));

$two_paid = $orders->add(9_990_000, 'USD', 'cs_test_abc9');
$http->on('GET', 'customers/cus_a/tax_ids', 200, array('data' => array($taxId('verified', 'cus_a', 'FR000', 'txi_2'))));
$decide(event('checkout.session.completed', session($two_paid, array('customer' => 'cus_a', 'customer_details' => array('tax_ids' => array(
    array('type' => 'eu_vat', 'value' => 'DE123456789'),
    array('type' => 'eu_vat', 'value' => 'FR000'),
))))));
pin('a payment with several tax IDs takes the status of one of them', 'verified', $status($two_paid));

harness_section('Stripe fails or answers for another tax ID');

$http   = new FakeHttp();
$orders = new MemoryOrders();
$order  = $orders->add(9_990_000, 'USD', 'pi_6', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', $two);
$gateway = fake_gateway($http, $orders);
$decide  = static fn (array $event): CallbackResult => $gateway->handleCallback(array(StripeGateway::TRUSTED => Verified::event($event)));
$http->on('GET', 'customers/cus_a/tax_ids/txi_1', 500, array('error' => array('message' => 'Server error')));
try {
    $decide(event('customer.tax_id.updated', $taxId('verified')));
    $thrown = false;
} catch (HttpException) {
    $thrown = true;
}
check('a server error reading the tax ID is thrown so the event is retried', $thrown);

$http->on('GET', 'customers/cus_a/tax_ids/txi_1', 200, $taxId('verified', 'cus_a', 'FR000', 'txi_9'));
$http->on('GET', 'checkout/sessions', 200, array('data' => array(session($order, array('customer' => 'cus_a')))));
$r = $decide(event('customer.tax_id.updated', $taxId('verified')));
pin('a tax ID with another id than the event is ignored', array('tax ID not checked by Stripe', 'pending'), array($r->getMessage(), $orders->find($order->getId())->meta(StripeGateway::META_VAT_STATUS)));

exit(harness_result());
