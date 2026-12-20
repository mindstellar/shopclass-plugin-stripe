<?php
/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Payments with Stripe Tax: the net goes to core only when Stripe's figures add up, the tax is
 * noted on the order, and a refund of the gross still refunds the order.
 */

require __DIR__ . '/lib/bootstrap.php';

use mindstellar\billing\CallbackResult;
use mindstellar\billing\Order;
use mindstellar\stripe\StripeGateway;
use mindstellar\stripe\Verified;

if (!function_exists('osc_billing_gateways')) {
    function osc_billing_gateways(): array
    {
        return array();
    }
}

$http    = new FakeHttp();
$orders  = new MemoryOrders();
$gateway = fake_gateway($http, $orders);
$decide  = static fn (array $event): CallbackResult => $gateway->handleCallback(array(StripeGateway::TRUSTED => Verified::event($event)));

/** A paid session with tax: $order at 9.99 USD, so the net is 999 cents. */
$taxed = static function (Order $order, string $behavior, int $tax, int $total, array $over = array()): array {
    return session($order, $over + array(
        'metadata'        => array('order_id' => (string) $order->getId(), 'site' => SITE, 'tax' => $behavior),
        'amount_subtotal' => 999,
        'amount_total'    => $total,
        'total_details'   => array('amount_discount' => 0, 'amount_shipping' => 0, 'amount_tax' => $tax),
    ));
};

pin('the order meta keys start with stripe_, so core does not list them a second time', array('stripe_amount_subtotal', 'stripe_amount_tax', 'stripe_amount_total', 'stripe_vat_net', 'stripe_vat_amount', 'stripe_vat_total', 'stripe_company', 'stripe_vat_id'), array(
    StripeGateway::META_SUBTOTAL, StripeGateway::META_TAX, StripeGateway::META_TOTAL, StripeGateway::META_VAT_NET,
    StripeGateway::META_VAT_AMOUNT, StripeGateway::META_VAT_TOTAL, StripeGateway::META_COMPANY, StripeGateway::META_VAT_ID,
));

harness_section('checkout');

$order = $orders->add(9_990_000, 'USD');
$http->on('POST', 'checkout/sessions', 200, session($order));
fake_gateway($http, $orders, array('tax' => true, 'behavior' => 'inclusive'))->createCheckout($order);
pin('the session notes how the price holds tax', array('order_id' => '1', 'site' => SITE, 'tax' => 'inclusive'), $http->lastParams()['metadata']);
pin('so does the payment', array('order_id' => '1', 'site' => SITE, 'tax' => 'inclusive'), $http->lastParams()['payment_intent_data']['metadata']);

harness_section('tax added on top');

$order = $orders->add(9_990_000, 'USD', 'cs_test_x');
$r     = $decide(event('checkout.session.completed', $taxed($order, 'exclusive', 200, 1199)));
pin('a payment of net plus tax settles', CallbackResult::OUTCOME_PAID, $r->getOutcome());
pin('core gets the net, the order\'s own amount', array(9_990_000, 'USD'), array($r->getAmount(), $r->getCurrency()));
$saved = $orders->find($order->getId());
pin('the order notes the net, tax and total', array('9.99 USD', '2.00 USD', '11.99 USD'), array($saved->meta(StripeGateway::META_VAT_NET), $saved->meta(StripeGateway::META_VAT_AMOUNT), $saved->meta(StripeGateway::META_VAT_TOTAL)));
pin('and Stripe\'s figures in cents', array(999, 200, 1199), array($saved->meta(StripeGateway::META_SUBTOTAL), $saved->meta(StripeGateway::META_TAX), $saved->meta(StripeGateway::META_TOTAL)));

$zero = $orders->add(9_990_000, 'USD', 'cs_test_z');
$r    = $decide(event('checkout.session.completed', $taxed($zero, 'exclusive', 0, 999)));
pin('no tax due (a reverse charge) settles too', array(CallbackResult::OUTCOME_PAID, 9_990_000), array($r->getOutcome(), $r->getAmount()));
pin('noting a tax of nothing', '0.00 USD', $orders->find($zero->getId())->meta(StripeGateway::META_VAT_AMOUNT));

harness_section('figures that do not add up are refused');

$cases = array(
    'a total that is not net plus tax'         => array('exclusive', 200, 1100, array()),
    'a total of the net alone'                 => array('exclusive', 200, 999, array()),
    'a net that is not the order\'s amount'    => array('exclusive', 200, 1100, array('amount_subtotal' => 900)),
    'another currency'                         => array('exclusive', 200, 1199, array('currency' => 'eur')),
    'a negative tax'                           => array('exclusive', -200, 799, array()),
    'tax in an inclusive price added on top'   => array('inclusive', 167, 1166, array()),
    'tax larger than an inclusive price'       => array('inclusive', 2000, 999, array()),
    'tax with no note of how the price holds it' => array('exclusive', 200, 1199, array('metadata' => array('order_id' => '0', 'site' => SITE))),
);
foreach ($cases as $label => [$behavior, $tax, $total, $over]) {
    $o = $orders->add(9_990_000, 'USD', 'cs_test_t');
    if (isset($over['metadata'])) {
        $over['metadata']['order_id'] = (string) $o->getId();
    }
    $r = $decide(event('checkout.session.completed', $taxed($o, $behavior, $tax, $total, $over)));
    pin($label, CallbackResult::OUTCOME_IGNORED, $r->getOutcome());
    pin('and nothing is noted on the order', array(null, null), array($orders->find($o->getId())->meta(StripeGateway::META_VAT_TOTAL), $orders->find($o->getId())->meta(StripeGateway::META_TOTAL)));
}
$o = $orders->add(9_990_000, 'USD', 'cs_test_t');
pin('the reason is given', 'tax figures do not add up to the order', $decide(event('checkout.session.completed', $taxed($o, 'exclusive', 200, 1100)))->getMessage());

harness_section('tax inside the price');

$order = $orders->add(9_990_000, 'USD', 'cs_test_i');
$r     = $decide(event('checkout.session.completed', $taxed($order, 'inclusive', 167, 999)));
pin('a payment of the price, tax inside, settles', array(CallbackResult::OUTCOME_PAID, 9_990_000), array($r->getOutcome(), $r->getAmount()));
$saved = $orders->find($order->getId());
pin('the order notes the net, tax and total', array('8.32 USD', '1.67 USD', '9.99 USD'), array($saved->meta(StripeGateway::META_VAT_NET), $saved->meta(StripeGateway::META_VAT_AMOUNT), $saved->meta(StripeGateway::META_VAT_TOTAL)));

$yen = $orders->add(1_000_000_000, 'JPY', 'cs_test_y');
$r   = $decide(event('checkout.session.completed', $taxed($yen, 'exclusive', 100, 1100, array('currency' => 'jpy', 'amount_subtotal' => 1000))));
pin('a zero-decimal currency', array(CallbackResult::OUTCOME_PAID, 1_000_000_000, '100 JPY', '1100 JPY'), array($r->getOutcome(), $r->getAmount(), $orders->find($yen->getId())->meta(StripeGateway::META_VAT_AMOUNT), $orders->find($yen->getId())->meta(StripeGateway::META_VAT_TOTAL)));

harness_section('company details');

$order = $orders->add(9_990_000, 'USD', 'cs_test_c');
$decide(event('checkout.session.completed', $taxed($order, 'exclusive', 0, 999, array('customer_details' => array(
    'email'         => 'buyer@example.test',
    'business_name' => 'Acme OÜ',
    'tax_exempt'    => 'reverse',
    'tax_ids'       => array(array('type' => 'eu_vat', 'value' => 'EE123456789')),
)))));
$saved = $orders->find($order->getId());
pin('the business name and tax ID are noted', array('Acme OÜ', 'eu_vat EE123456789'), array($saved->meta(StripeGateway::META_COMPANY), $saved->meta(StripeGateway::META_VAT_ID)));

$plain = $orders->add(9_990_000, 'USD', 'cs_test_p');
$decide(event('checkout.session.completed', session($plain, array('customer_details' => array('email' => 'buyer@example.test', 'tax_ids' => array())))));
pin('none when the buyer gave none', array(null, null), array($orders->find($plain->getId())->meta(StripeGateway::META_COMPANY), $orders->find($plain->getId())->meta(StripeGateway::META_VAT_ID)));

harness_section('no tax: as before');

$order = $orders->add(9_990_000, 'USD', 'cs_test_n');
$r     = $decide(event('checkout.session.completed', session($order, array('amount_subtotal' => 999, 'total_details' => array('amount_tax' => 0)))));
pin('Stripe\'s total goes to core', array(CallbackResult::OUTCOME_PAID, 9_990_000), array($r->getOutcome(), $r->getAmount()));
pin('and no tax is noted', array(null, null, null), array($orders->find($order->getId())->meta(StripeGateway::META_VAT_TOTAL), $orders->find($order->getId())->meta(StripeGateway::META_TOTAL), $orders->find($order->getId())->meta(StripeGateway::META_VAT_NET)));
$short = $orders->add(9_990_000, 'USD', 'cs_test_s');
pin('a different total still goes to core as Stripe\'s figure, for core to refuse', 10_000, $decide(event('checkout.session.completed', session($short, array('amount_total' => 1))))->getAmount());

harness_section('a failed or expired taxed checkout');

$order = $orders->add(9_990_000, 'USD', 'cs_test_e');
$r     = $decide(event('checkout.session.expired', $taxed($order, 'exclusive', 200, 1199, array('status' => 'expired', 'payment_status' => 'unpaid'))));
pin('an expired session with tax on top fails the order', CallbackResult::OUTCOME_FAILED, $r->getOutcome());
$order = $orders->add(9_990_000, 'USD', 'cs_test_f');
$r     = $decide(event('checkout.session.async_payment_failed', $taxed($order, 'exclusive', 200, 1199, array('payment_status' => 'unpaid'))));
pin('so does a failed payment', CallbackResult::OUTCOME_FAILED, $r->getOutcome());
$order = $orders->add(9_990_000, 'USD', 'cs_test_g');
$r     = $decide(event('checkout.session.expired', $taxed($order, 'exclusive', 200, 1199, array('status' => 'expired', 'payment_status' => 'unpaid', 'amount_subtotal' => 900))));
pin('one for another net is refused', CallbackResult::OUTCOME_IGNORED, $r->getOutcome());
$order = $orders->add(9_990_000, 'USD', 'cs_test_h');
$r     = $decide(event('checkout.session.expired', $taxed($order, 'exclusive', 200, 1300, array('status' => 'expired', 'payment_status' => 'unpaid'))));
pin('so is one whose tax does not add up, as for a payment', CallbackResult::OUTCOME_IGNORED, $r->getOutcome());

harness_section('a refund of the gross');

$paid = $orders->add(9_990_000, 'USD', 'pi_test_tax', Order::STATUS_PAID, 'stripe', '2026-01-01 00:00:00', array(StripeGateway::META_TOTAL => 1199));
$charge = array('id' => 'ch_t', 'object' => 'charge', 'amount' => 1199, 'amount_refunded' => 1199, 'currency' => 'usd', 'refunded' => true, 'payment_intent' => 'pi_test_tax', 'metadata' => array('order_id' => (string) $paid->getId(), 'site' => SITE, 'tax' => 'exclusive'));
$r      = $decide(event('charge.refunded', $charge));
pin('a full refund of net plus tax refunds the order', array(CallbackResult::OUTCOME_REFUNDED, $paid->getId()), array($r->getOutcome(), $r->getOrderId()));
pin('one of another amount is refused', CallbackResult::OUTCOME_IGNORED, $decide(event('charge.refunded', array('amount' => 1100, 'amount_refunded' => 1100) + $charge))->getOutcome());
pin('the net alone does not refund a taxed order', CallbackResult::OUTCOME_IGNORED, $decide(event('charge.refunded', array('amount' => 999, 'amount_refunded' => 999) + $charge))->getOutcome());
pin('a part refund changes nothing', 'partial refund', $decide(event('charge.refunded', array('refunded' => false, 'amount_refunded' => 999) + $charge))->getMessage());
$untaxed = $orders->add(9_990_000, 'USD', 'pi_test_untaxed', Order::STATUS_PAID);
pin('a gross on an order that noted no tax is refused', CallbackResult::OUTCOME_IGNORED, $decide(event('charge.refunded', array('payment_intent' => 'pi_test_untaxed', 'metadata' => array('order_id' => (string) $untaxed->getId(), 'site' => SITE)) + $charge))->getOutcome());

harness_section('amounts as text');

$format = new ReflectionMethod(StripeGateway::class, 'format');
$format->setAccessible(true);
pin('cents under ten keep their leading zero', array('2.05 USD', '0.07 USD', '10.10 USD'), array($format->invoke(null, 205, 'USD'), $format->invoke(null, 7, 'USD'), $format->invoke(null, 1010, 'USD')));
pin('a negative amount keeps its sign', array('-2.05 USD', '-100 JPY'), array($format->invoke(null, -205, 'USD'), $format->invoke(null, -100, 'JPY')));

exit(harness_result());
