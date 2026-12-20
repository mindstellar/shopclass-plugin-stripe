<?php
/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Config::fromSettings(): the currency an empty list falls back to, in a shop and on a classifieds site.
 */

require __DIR__ . '/lib/bootstrap.php';

use mindstellar\stripe\Config;

function osc_settings_value($page, $name)
{
    return $GLOBALS['settings'][$name] ?? '';
}
function osc_get_preference($name, $section = 'osclass')
{
    return $name === 'site_id' ? 'a1b2c3d4e5f60718' : ($GLOBALS['prefs'][$name] ?? '');
}
function osc_billing_currency(): string
{
    // What a core before 7.2 returns in a shop: the stored fees currency.
    return 'usd';
}
function osc_is_shop_mode(): bool
{
    return $GLOBALS['shop'] ?? false;
}
function osc_currency()
{
    return $GLOBALS['site_currency'] ?? 'inr';
}
function osc_route_url($id, $args = array())
{
    return 'https://shop.test/' . $id . '/' . ($args['order'] ?? '');
}
function osc_billing_buy_url(): string
{
    return 'https://shop.test/buy';
}
function osc_page_title()
{
    return 'Shop';
}
function osc_admin_is_browsing(): bool
{
    return false;
}

harness_section('the currency that applies');

pin('a classifieds site keeps the fees currency, upper case', 'USD', Config::fromSettings()->billingCurrency);
$GLOBALS['shop'] = true;
pin('a shop on site INR with fees USD takes INR', 'INR', Config::fromSettings()->billingCurrency);
$GLOBALS['site_currency'] = '';
pin('a shop with no site currency keeps what core gave', 'USD', Config::fromSettings()->billingCurrency);

harness_section('invoices and tax');

$c = Config::fromSettings();
pin('all off by default', array(false, false, 'exclusive', '', false, false), array($c->invoices, $c->automaticTax, $c->taxBehavior, $c->taxCode, $c->companyDetails, $c->taxIdRequired));

$GLOBALS['settings'] = array('invoices' => true, 'automatic_tax' => true, 'tax_behavior' => 'inclusive', 'tax_code' => 'txcd_20030000', 'company_details' => true, 'tax_id_required' => true);
$c = Config::fromSettings();
pin('each is read when on', array(true, true, 'inclusive', 'txcd_20030000', true, true), array($c->invoices, $c->automaticTax, $c->taxBehavior, $c->taxCode, $c->companyDetails, $c->taxIdRequired));

$GLOBALS['settings'] = array('automatic_tax' => false, 'tax_behavior' => 'inclusive', 'tax_code' => 'txcd_20030000', 'company_details' => false, 'tax_id_required' => true);
$c = Config::fromSettings();
pin('a value kept from before its switch went off is not used', array('exclusive', '', false), array($c->taxBehavior, $c->taxCode, $c->taxIdRequired));

$GLOBALS['settings'] = array('automatic_tax' => true, 'tax_behavior' => 'nonsense', 'tax_code' => 'txcd_123');
$c = Config::fromSettings();
pin('an unknown tax behaviour reads as exclusive, a bad tax code as none', array('exclusive', ''), array($c->taxBehavior, $c->taxCode));
$GLOBALS['settings'] = array();

foreach (array('txcd_20030000' => true, 'txcd_2003000' => false, 'txcd_200300000' => false, 'TXCD_20030000' => false, 'txcd_2003000a' => false, '' => false, "txcd_20030000\n" => false) as $code => $ok) {
    pin('tax code ' . json_encode($code), $ok, Config::isTaxCode((string) $code));
}

harness_section('the settings page');

function osc_esc_html($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES);
}
function osc_admin_base_url($with_index = false)
{
    return 'https://shop.test/oc-admin/' . ($with_index ? 'index.php' : '');
}
$page   = require __DIR__ . '/../settings.php';
$fields = array();
foreach ($page['groups'] as $group) {
    foreach ($group['fields'] as $field) {
        $fields[$field['name']] = $field;
    }
}
foreach (array('invoices', 'automatic_tax', 'company_details', 'tax_id_required') as $name) {
    pin($name . ' is a checkbox, off by default', array('checkbox', false), array($fields[$name]['type'] ?? null, $fields[$name]['default'] ?? null));
}
pin('prices exclude tax by default', 'exclusive', $fields['tax_behavior']['default']);
pin('the tax options show only with Stripe Tax on', array('automatic_tax', 'automatic_tax'), array($fields['tax_behavior']['depends'], $fields['tax_code']['depends']));
pin('requiring a tax ID shows only with company details on', 'company_details', $fields['tax_id_required']['depends']);
pin('an empty tax code is fine', null, ($fields['tax_code']['validate'])(''));
pin('a good one too', null, ($fields['tax_code']['validate'])(($fields['tax_code']['sanitize'])(' TXCD_20030000 ')));
pin('a bad one is refused', 'A tax code is txcd_ followed by 8 digits', ($fields['tax_code']['validate'])('txcd_1'));

$warning = static function (): string {
    ob_start();
    ($GLOBALS['fields']['invoice_warning']['render'])();

    return (string) ob_get_clean();
};
pin('no invoice warning while Stripe invoices are off', '', $warning());
$GLOBALS['settings'] = array('invoices' => true);
if (class_exists('mindstellar\\billing\\Invoices')) {
    $GLOBALS['prefs']['billing_invoice_on'] = '1';
    check('with both Stripe and core invoices on, a warning links to the billing settings', str_contains($warning(), 'href="https://shop.test/oc-admin/index.php?page=settings&amp;action=billing"'));
    $GLOBALS['prefs']['billing_invoice_on'] = '0';
    pin('none when core invoices are off', '', $warning());
} else {
    pin('none on a core without its own invoices', '', $warning());
}
$GLOBALS['settings'] = array();

exit(harness_result());
