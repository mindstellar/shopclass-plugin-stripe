<?php
/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The plugin loads without a database and registers what it should.
 */

require __DIR__ . '/lib/bootstrap.php';

$GLOBALS['__hooks']    = array();
$GLOBALS['__routes']   = array();
$GLOBALS['__settings'] = array();
$GLOBALS['__install']  = null;
$GLOBALS['__filters']  = array();
$GLOBALS['__billing']  = true;
$GLOBALS['__mode']     = 'test';

function osc_plugin_path($file)
{
    return 'stripe/index.php';
}
function osc_register_plugin($path, $fn)
{
    $GLOBALS['__install'] = array($path, $fn);
}
function osc_add_hook($name, $fn, $priority = 10)
{
    $GLOBALS['__hooks'][$name][] = $fn;
}
function osc_register_settings_page($id, $spec)
{
    $GLOBALS['__settings'][$id] = $spec;
}
function osc_add_route_hook($id, $regexp, $url)
{
    $GLOBALS['__routes'][$id] = array($regexp, $url);
}
function osc_add_filter($name, $fn, $priority = 10)
{
    $GLOBALS['__filters'][$name][] = $fn;
}
function osc_billing_enabled()
{
    return $GLOBALS['__billing'];
}
function osc_settings_value($page, $key)
{
    return $key === 'mode' ? $GLOBALS['__mode'] : ($GLOBALS['__keys'][$key] ?? '');
}
function osc_settings_page_url($page)
{
    return 'https://example.test/oc-admin/?page=plugins&action=renderplugin&id=' . $page;
}

function osc_admin_base_url($withIndex = false)
{
    return 'https://example.test/oc-admin/index.php';
}
function osc_esc_html($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES);
}
class Plugins
{
    public static function hasHook($hook)
    {
        return !empty($GLOBALS['__filters'][$hook]);
    }
}

require __DIR__ . '/../index.php';

use mindstellar\stripe\Plugin;

harness_section('what the plugin registers');

pin('install runs Plugin::install', array('stripe/index.php', array(Plugin::class, 'install')), $GLOBALS['__install']);
pin('uninstall runs Plugin::uninstall', array(array(Plugin::class, 'uninstall')), $GLOBALS['__hooks']['stripe/index.php_uninstall'] ?? null);
check('the configure link has a handler', isset($GLOBALS['__hooks']['stripe/index.php_configure']));
if (defined(\mindstellar\billing\PaymentGatewayRegistry::class . '::HOOK')) {
    pin('the gateway registers when a page first asks for payment methods', array(array(Plugin::class, 'register')), $GLOBALS['__hooks']['register_payment_gateways'] ?? null);
    pin('and not on every page', array(null, null), array($GLOBALS['__hooks']['init'] ?? null, $GLOBALS['__hooks']['init_billing_non_secure'] ?? null));
} else {
    pin('before 7.0 the gateway registers on init and on the webhook route', array(array(array(Plugin::class, 'register')), array(array(Plugin::class, 'register'))), array($GLOBALS['__hooks']['init'] ?? null, $GLOBALS['__hooks']['init_billing_non_secure'] ?? null));
}
pin('the settings page is declared under the plugin id', array('stripe'), array_keys($GLOBALS['__settings']));
$names = array();
foreach ($GLOBALS['__settings']['stripe']['groups'] as $group) {
    $names = array_merge($names, array_column($group['fields'], 'name'));
}
pin('its fields', array('mode', 'test_secret_key', 'test_webhook_secret', 'live_secret_key', 'live_webhook_secret', 'webhook_info', 'name', 'currencies', 'invoices', 'invoice_warning', 'automatic_tax', 'tax_status', 'cart_tax_warning', 'tax_behavior', 'tax_code', 'company_details', 'tax_id_required'), $names);
$secrets = array_filter($GLOBALS['__settings']['stripe']['groups'][0]['fields'], static fn ($f) => $f['type'] === 'secret');
check('every secret is masked, so it is never drawn back', array_filter($secrets, static fn ($f) => empty($f['masked'])) === array());
check('and a blank box keeps the stored one', array_filter($secrets, static fn ($f) => ($f['persist'])('') !== null) === array());
pin('the return route', array('stripe/return/([0-9]+)', 'stripe/return/{order}'), $GLOBALS['__routes'][Plugin::ROUTE_RETURN] ?? null);
pin('answered by Plugin::returnPage', array(array(Plugin::class, 'returnPage')), $GLOBALS['__hooks'][Plugin::ROUTE_RETURN] ?? null);
pin('jobs, the daily check and the give-up mail', array(
    array(array(Plugin::class, 'registerJobs')),
    array(array(Plugin::class, 'daily')),
    array(array(Plugin::class, 'jobGaveUp')),
), array($GLOBALS['__hooks']['register_jobs'] ?? null, $GLOBALS['__hooks']['cron_daily'] ?? null, $GLOBALS['__hooks']['job_gave_up'] ?? null));
if (class_exists(\mindstellar\billing\event\PaymentTestModes::class)) {
    pin('the test-mode notice is core\'s shared one', 1, count($GLOBALS['__filters']['admin_payment_test_modes'] ?? array()));
    pin('and no banner of its own', null, $GLOBALS['__hooks']['admin_page_header'] ?? null);
    $modes = $GLOBALS['__filters']['admin_payment_test_modes'][0];
    pin('test mode names Stripe with its settings link', array('Stripe' => osc_settings_page_url(Plugin::PAGE)), $modes(array()));
    $GLOBALS['__mode'] = 'live';
    pin('live mode adds nothing', array(), $modes(array()));
    $GLOBALS['__mode']    = 'test';
    $GLOBALS['__billing'] = false;
    pin('billing off adds nothing', array(), $modes(array()));
} else {
    pin('the test-mode notice', array(array(Plugin::class, 'adminNotice')), $GLOBALS['__hooks']['admin_page_header'] ?? null);
}
if (class_exists(\mindstellar\billing\event\PaymentKeysMissing::class)) {
    $GLOBALS['__billing'] = true;
    $missing = $GLOBALS['__filters']['admin_payment_keys_missing'][0];
    pin('no key for the active mode names Stripe', array('Stripe' => osc_settings_page_url(Plugin::PAGE)), $missing(array()));
    $GLOBALS['__keys'] = array('live_secret_key' => 'sk_live_x');
    pin('a live key does not cover test mode', array('Stripe' => osc_settings_page_url(Plugin::PAGE)), $missing(array()));
    $GLOBALS['__mode'] = 'live';
    pin('the active mode has a key, so nothing', array(), $missing(array()));
    $GLOBALS['__mode']    = 'test';
    $GLOBALS['__keys']    = array();
    $GLOBALS['__billing'] = false;
    pin('billing off adds nothing', array(), $missing(array()));
}

harness_section('the warning about tax from two sides');

$fields  = array_column($GLOBALS['__settings']['stripe']['groups'][3]['fields'], null, 'name');
$warning = static function (bool $stripeTax, array $listeners) use ($fields): string {
    $GLOBALS['__keys']                    = array('automatic_tax' => $stripeTax);
    $GLOBALS['__filters']['cart_tax_lines'] = $listeners;
    ob_start();
    $fields['cart_tax_warning']['render']();

    return (string) ob_get_clean();
};
check('shown while Stripe Tax is on and a plugin adds cart tax, with a link', str_contains($warning(true, array('strlen')), 'Stripe Tax skips the orders it taxes') && str_contains($warning(true, array('strlen')), 'href="https://example.test/oc-admin/index.php?page=plugins"'));
pin('not when no plugin adds cart tax', '', $warning(true, array()));
pin('not while Stripe Tax is off', '', $warning(false, array('strlen')));

check('job types are namespaced', preg_match('/^[a-z0-9_]+\.[a-z0-9_.]+$/', Plugin::JOB_EVENT) && preg_match('/^[a-z0-9_]+\.[a-z0-9_.]+$/', Plugin::JOB_RECONCILE));

exit(harness_result());
