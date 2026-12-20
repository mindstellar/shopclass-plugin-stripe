<?php
/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The buyer's company, VAT number and its check, and the tax figures on the admin order page.
 */

require __DIR__ . '/lib/bootstrap.php';

use mindstellar\billing\Order;
use mindstellar\stripe\Plugin;
use mindstellar\stripe\StripeGateway;

$row = static fn (string $label, string $value): array => array('label' => $label, 'value' => $value);
$full = new Order(9, 7, 'stripe', 'pi_9', 9_990_000, 'USD', 0, Order::STATUS_PAID, array(
    StripeGateway::META_COMPANY    => 'Acme GmbH',
    StripeGateway::META_VAT_ID     => 'gb_vat GB123456789',
    StripeGateway::META_VAT_STATUS => 'unverified',
    StripeGateway::META_VAT_NET    => '9.99 USD',
    StripeGateway::META_VAT_AMOUNT => '2.00 USD',
    StripeGateway::META_VAT_TOTAL  => '11.99 USD',
), '2026-01-01 00:00:00');
$kept = array($row('Payment', 'pi_9'));
pin('a Stripe order with VAT data adds its rows after the others', array(
    $row('Payment', 'pi_9'),
    $row('Company', 'Acme GmbH'),
    $row('VAT number', 'GB123456789'),
    $row('VAT check', 'Not verified'),
    $row('Net', '9.99 USD'),
    $row('VAT', '2.00 USD'),
    $row('Total', '11.99 USD'),
), Plugin::orderDetails($kept, $full));

$labels = array();
foreach (array('verified' => 'Verified', 'pending' => 'Pending', 'unavailable' => 'Not available') as $code => $label) {
    $o        = new Order(9, 7, 'stripe', 'pi_9', 9_990_000, 'USD', 0, Order::STATUS_PAID, array(StripeGateway::META_VAT_ID => 'eu_vat DE1', StripeGateway::META_VAT_STATUS => $code), '2026-01-01 00:00:00');
    $labels[] = Plugin::orderDetails(array(), $o)[1]['value'] ?? null;
}
pin('each check has its own words', array('Verified', 'Pending', 'Not available'), $labels);

$odd  = new Order(12, 7, 'stripe', 'pi_12', 9_990_000, 'USD', 0, Order::STATUS_PAID, array(StripeGateway::META_VAT_ID => 'eu_vat DE1', StripeGateway::META_VAT_STATUS => 'mystery'), '2026-01-01 00:00:00');
pin('an unknown check adds no VAT check row', array('VAT number'), array_column(Plugin::orderDetails(array(), $odd), 'label'));

$bare = new Order(10, 7, 'stripe', 'pi_10', 9_990_000, 'USD', 0, Order::STATUS_PAID, array(StripeGateway::META_VAT_STATUS => 'verified'), '2026-01-01 00:00:00');
pin('a Stripe order without VAT data adds nothing', $kept, Plugin::orderDetails($kept, $bare));

$paypal = new Order(11, 7, 'paypal', 'PAY-1', 9_990_000, 'USD', 0, Order::STATUS_PAID, $full->getMeta(), '2026-01-01 00:00:00');
pin('another gateway\'s order gets no rows', $kept, Plugin::orderDetails($kept, $paypal));

exit(harness_result());
