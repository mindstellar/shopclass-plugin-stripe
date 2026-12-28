<?php
/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The gateway against core's real billing layer and a scratch database, with Stripe faked:
 * a webhook credits once, a replay credits nothing, a wrong amount is refused, a goods order
 * settles with no credits, the return page and the daily check settle, and a refund followed
 * by its webhook takes credits once.
 *
 * Needs core's scratch MySQL (see core's tests/lib/scratchdb.php). Usage:
 *   SHOPCLASS_CORE=/path/to/core php tests/integration/billing.php
 */

$core = rtrim(getenv('SHOPCLASS_CORE') ?: dirname(__DIR__, 3) . '/shopclass', '/');
require_once $core . '/tests/lib/scratchdb.php';
require_once $core . '/tests/lib/harness.php';

$admin = scratchdb_session('osc_stripe_plugin');

if (!defined('PLUGINS_PATH')) {
    define('PLUGINS_PATH', ABS_PATH . 'oc-content/plugins/');
}
if (!defined('WEB_PATH')) {
    define('WEB_PATH', 'http://localhost/');
}
function osc_plugins_path()
{
    return PLUGINS_PATH;
}
function osc_register_render_target($id, $path)
{
}
function osc_base_url($with_index = false)
{
    return WEB_PATH . ($with_index ? 'index.php' : '');
}
function _m($key)
{
    return $key;
}
require_once $core . '/tests/lib/stubs.php';
function osc_route_url($id, $args = array())
{
    return WEB_PATH . 'index.php?page=route&route=' . $id . '&' . http_build_query($args);
}
function osc_core_url($name, $args = array())
{
    return \mindstellar\routing\CoreRoutes::url($name, $args);
}
function osc_add_flash_error_message($msg, $section = 'pubMessages')
{
}

require_once ABS_PATH . 'oc-includes/osclass/helpers/hBilling.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSettings.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'mindstellar\\stripe\\';
    if (strncmp($class, $prefix, strlen($prefix)) === 0) {
        require __DIR__ . '/../../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
require_once __DIR__ . '/../lib/fakes.php';

use mindstellar\billing\Billing;
use mindstellar\billing\CallbackResult;
use mindstellar\billing\Order;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\billing\Wallet;
use mindstellar\stripe\CoreOrderStore;
use mindstellar\stripe\Plugin;
use mindstellar\stripe\StripeGateway;

// Core's order store: OrderStore from Shopclass 7.0, Orders before it.
$orders = class_exists('mindstellar\\billing\\OrderStore') ? 'mindstellar\\billing\\OrderStore' : 'mindstellar\\billing\\Orders';

$status = static fn (Order $order): string => $orders::find($order->getId())->getStatus();
$ledger = static function (Order $order) use ($admin): int {
    return (int) $admin->query(
        'SELECT COUNT(*) c FROM ' . DB_TABLE_PREFIX . "t_billing_ledger WHERE s_ref_type = 'order' AND i_ref_id = " . $order->getId()
    )->fetch_assoc()['c'];
};

harness_section('settings page declaration');

$threw = null;
try {
    osc_register_settings_page(Plugin::PAGE, require __DIR__ . '/../../settings.php');
} catch (InvalidArgumentException $e) {
    $threw = $e->getMessage();
}
pin('core accepts the declaration', null, $threw);
pin('test mode until an admin picks live', 'test', osc_settings_value(Plugin::PAGE, 'mode'));
pin('no keys until an admin adds them', '', osc_settings_value(Plugin::PAGE, 'test_secret_key'));
$fields = \mindstellar\settings\SettingsPageRegistry::getInstance()->fields(Plugin::PAGE);
check('a key with the wrong prefix is refused', osc_settings_validate($fields['test_secret_key'], 'pk_test_123') !== null);
pin('a restricted key is fine', null, osc_settings_validate($fields['live_secret_key'], 'rk_live_123'));
check('a currency Stripe does not take is refused', osc_settings_validate($fields['currencies'], 'USD, XYZ') !== null);

$id = \mindstellar\stripe\Config::siteId();
pin('the site id is made once and kept', $id, \mindstellar\stripe\Config::siteId());
Plugin::uninstall();
Plugin::install();
pin('it survives an uninstall and reinstall', $id, \mindstellar\stripe\Config::siteId());
osc_delete_preference('site_id', Plugin::PAGE);
osc_reset_preferences();
Plugin::install();
check('install makes a new one when none is stored', preg_match('/^[a-f0-9]{16}$/', (string) osc_get_preference('site_id', Plugin::PAGE)) === 1);

harness_section('fixtures');

osc_set_preference(Billing::PREF_ENABLED, '1', Billing::PREF_GROUP, 'BOOLEAN');
osc_reset_preferences();

$http    = new FakeHttp();
$store   = new CoreOrderStore();
$queued  = array();
$gateway = new StripeGateway(
    fake_config(),
    $http,
    $store,
    static fn (): array => $GLOBALS['input'],
    null, // the real Billing::handleCallback
    static function (string $id) use (&$queued): void {
        $queued[] = $id;
    }
);
PaymentGatewayRegistry::getInstance()->register($gateway);
check('offered at checkout for USD', isset(PaymentGatewayRegistry::getInstance()->available('USD')[StripeGateway::ID]));
check('not for a currency it does not list', !isset(PaymentGatewayRegistry::getInstance()->available('INR')[StripeGateway::ID]));
$billingIs = static function (string $code): void {
    osc_set_preference('billing_currency', $code, 'osclass', 'STRING');
    osc_reset_preferences();
};
$billingIs('INR');
$inrBilling = new StripeGateway(fake_config(array('billing' => 'INR', 'currencies' => array('USD'))), $http, $store, static fn (): array => $GLOBALS['input'], null, static function (string $id) use (&$queued): void {
    $queued[] = $id;
});
PaymentGatewayRegistry::getInstance()->register($inrBilling);
check('offered for a USD order with INR billing', isset(PaymentGatewayRegistry::getInstance()->available('USD')[StripeGateway::ID]));
check('not for an INR order', !isset(PaymentGatewayRegistry::getInstance()->available('INR')[StripeGateway::ID]));
check('a credit package in INR billing does not list it', !isset(osc_billing_gateways()[StripeGateway::ID]));
$billingIs('USD');
PaymentGatewayRegistry::getInstance()->register($gateway);
check('and in USD billing it does', isset(osc_billing_gateways()[StripeGateway::ID]));

$buyer    = seed_user($admin, 'buyer', 'buyer@example.test');
$newOrder = static fn (int $amount = 9_990_000, string $currency = 'USD'): Order => $orders::create($buyer, StripeGateway::ID, $amount, $currency, 100);
$webhook  = static function (array $event): CallbackResult {
    deliver($event);

    // What core's callback route does with a POST from Stripe.
    return Billing::handleCallback(StripeGateway::ID, array());
};

harness_section('checkout');

$order = $newOrder();
$http->on('POST', 'checkout/sessions', 200, session($order));
$intent = $gateway->createCheckout($order);
check('the buyer is sent to Stripe', $intent->isRedirect());
pin('the session id is stored on the order', 'cs_test_abc' . $order->getId(), $orders::find($order->getId())->getExternalRef());
pin('which is still pending', Order::STATUS_PENDING, $status($order));
pin('the buyer\'s e-mail is sent along', 'buyer@example.test', $http->lastParams()['customer_email'] ?? null);

$intent = $gateway->createCheckout($orders::find($order->getId()));
check('a retry that gets back the same session still goes to Stripe', $intent->getPayload() === session($order)['url']);

$other = $newOrder();
$intent = $gateway->createCheckout($other); // Stripe answers with the first order's session
pin('core refuses a session another order holds, so the buyer is not sent to pay', 'https://shop.test/buy', $intent->getPayload());
pin('that order is closed', Order::STATUS_FAILED, $status($other));
pin('and the first order keeps its session', 'cs_test_abc' . $order->getId(), $orders::find($order->getId())->getExternalRef());

harness_section('webhook: paid once, replay credits nothing');

$paid = event('checkout.session.completed', session($order));
$r    = $webhook($paid);
check('the route answers 200', !$r->isRetryable());
pin('the credits land', 100, Wallet::balance($buyer));
pin('the order is paid', Order::STATUS_PAID, $status($order));
pin('the payment intent is stored', 'pi_test_' . $order->getId(), $orders::find($order->getId())->getExternalRef());
pin('the admin order screen links to it in Stripe', 'https://dashboard.stripe.com/test/payments/pi_test_' . $order->getId(), $gateway->dashboardUrl($orders::find($order->getId())));
pin('the order records it was paid in test mode', false, $orders::find($order->getId())->meta(StripeGateway::META_LIVEMODE));
$liveGateway = new StripeGateway(fake_config(array('mode' => 'live')), $http, $store);
pin('after a switch to live, its link still opens the test dashboard', 'https://dashboard.stripe.com/test/payments/pi_test_' . $order->getId(), $liveGateway->dashboardUrl($orders::find($order->getId())));

$webhook($paid);
$webhook(event('checkout.session.async_payment_succeeded', session($order), false, 'evt_test_2'));
pin('a replay credits nothing more', 100, Wallet::balance($buyer));
pin('one ledger row', 1, $ledger($order));

harness_section('webhook: refused');

$short = $newOrder();
$webhook(event('checkout.session.completed', session($short, array('amount_total' => 1))));
pin('a session for another amount is refused by core', Order::STATUS_PENDING, $status($short));
$webhook(event('checkout.session.completed', session($short, array('currency' => 'eur'))));
pin('so is another currency', Order::STATUS_PENDING, $status($short));
deliver($paid, 'whsec_forged');
Billing::handleCallback(StripeGateway::ID, array('raw' => event('checkout.session.completed', session($short))));
pin('so is a forged signature', Order::STATUS_PENDING, $status($short));
pin('none credited anything', 100, Wallet::balance($buyer));

$webhook(event('checkout.session.expired', session($short, array('status' => 'expired', 'payment_status' => 'unpaid'))));
pin('an expired session fails the order', Order::STATUS_FAILED, $status($short));
$http->on('POST', 'refunds', 200, array('id' => 're_late', 'status' => 'succeeded'));
$webhook(event('checkout.session.completed', session($short)));
pin('and a late paid event cannot reopen it', Order::STATUS_FAILED, $status($short));
pin('it is refunded at Stripe instead', 're_late', $orders::find($short->getId())->meta(StripeGateway::META_CLOSED_REFUND));
unset($http->routes['POST refunds']);

harness_section('a goods order');

$goods = $orders::create($buyer, StripeGateway::ID, 9_990_000, 'USD', 0, array('_kind' => 'goods', '_label' => 'Linen tee × 2 and 1 more'));
$http->on('POST', 'checkout/sessions', 200, session($goods));
$gateway->createCheckout($goods);
if (method_exists($goods, 'isGoods')) {
    pin('Stripe is told what was bought', 'Linen tee × 2 and 1 more', $http->lastParams()['line_items'][0]['price_data']['product_data']['name'] ?? null);
}
$balance = Wallet::balance($buyer);
$webhook(event('checkout.session.completed', session($goods, array('amount_total' => 1)), false, 'evt_goods_short'));
pin('a session for another amount is refused by core', Order::STATUS_PENDING, $status($goods));
$webhook(event('checkout.session.completed', session($goods), false, 'evt_goods'));
pin('the right amount settles it', Order::STATUS_PAID, $status($goods));
pin('with no credits', array($balance, 0), array(Wallet::balance($buyer), $ledger($goods)));
$webhook(event('checkout.session.completed', session($goods), false, 'evt_goods_2'));
pin('a replay changes nothing', array(Order::STATUS_PAID, $balance), array($status($goods), Wallet::balance($buyer)));

harness_section('return page');

$back = $newOrder();
$store->attachSession($back->getId(), 'cs_test_abc' . $back->getId());
$http->on('GET', 'checkout/sessions/cs_test_abc' . $back->getId(), 200, session($back));
$gateway->processSession('cs_test_abc' . $back->getId(), $back->getId());
pin('the return page settles a paid session', Order::STATUS_PAID, $status($back));
pin('credits added', 200, Wallet::balance($buyer));
$webhook(event('checkout.session.completed', session($back)));
pin('and the webhook that follows adds nothing', 200, Wallet::balance($buyer));

harness_section('daily check');

$stale = $newOrder();
$store->attachSession($stale->getId(), 'cs_test_abc' . $stale->getId());
$admin->query('UPDATE ' . DB_TABLE_PREFIX . "t_billing_order SET dt_date = NOW() - INTERVAL 2 HOUR WHERE pk_i_id = " . $stale->getId());
$fresh = $newOrder();
$store->attachSession($fresh->getId(), 'cs_test_abc' . $fresh->getId());
pin('only the stale order is due', array($stale->getId()), array_map(static fn (Order $o): int => $o->getId(), $store->stalePending(3600, 100)));
$http->on('GET', 'checkout/sessions/cs_test_abc' . $stale->getId(), 200, session($stale));
pin('it is checked', 1, $gateway->reconcile());
pin('and settled', Order::STATUS_PAID, $status($stale));
pin('the fresh one is left alone', Order::STATUS_PENDING, $status($fresh));

harness_section('refund, then its webhook');

$http->on('POST', 'refunds', 200, array('id' => 're_1', 'status' => 'succeeded'));
$paidOrder = $orders::find($order->getId());
$r         = $gateway->refund($paidOrder);
pin('Stripe accepts the refund', CallbackResult::OUTCOME_REFUNDED, $r->getOutcome());
pin('refunded from the stored payment intent', 'pi_test_' . $order->getId(), $http->lastParams()['payment_intent']);
Billing::refund($paidOrder);
pin('core takes the credits back', 200, Wallet::balance($buyer));

$charge = array(
    'id' => 'ch_1', 'object' => 'charge', 'amount' => 999, 'amount_refunded' => 999, 'currency' => 'usd',
    'refunded' => true, 'payment_intent' => 'pi_test_' . $order->getId(), 'metadata' => array(),
);
$webhook(event('charge.refunded', $charge, false, 'evt_test_refund'));
pin('the charge.refunded webhook that follows takes nothing more', 200, Wallet::balance($buyer));
pin('the order stays refunded', Order::STATUS_REFUNDED, $status($order));

$webhook(event('charge.refunded', array('payment_intent' => 'pi_test_' . $back->getId()) + $charge, false, 'evt_test_refund2'));
pin('a refund made in the Stripe dashboard is recorded too', Order::STATUS_REFUNDED, $status($back));
pin('and takes its credits back', 100, Wallet::balance($buyer));

harness_section('Stripe Tax');

$taxed = $newOrder();
$taxedSession = session($taxed, array(
    'metadata'        => array('order_id' => (string) $taxed->getId(), 'site' => SITE, 'tax' => 'exclusive'),
    'amount_subtotal' => 999,
    'amount_total'    => 1199,
    'total_details'   => array('amount_discount' => 0, 'amount_shipping' => 0, 'amount_tax' => 200),
    'payment_intent'  => 'pi_test_taxed',
));
$before = Wallet::balance($buyer);
$tampered = array('amount_total' => 999) + $taxedSession;
$webhook(event('checkout.session.completed', $tampered, false, 'evt_tax_bad'));
pin('a taxed session whose total is only the net is refused', array(Order::STATUS_PENDING, $before), array($status($taxed), Wallet::balance($buyer)));
$webhook(event('checkout.session.completed', $taxedSession, false, 'evt_tax'));
pin('net plus tax settles the order at its own amount', array(Order::STATUS_PAID, $before + 100), array($status($taxed), Wallet::balance($buyer)));
$stored = $orders::find($taxed->getId());
pin('the tax is noted on the order', array('9.99 USD', '2.00 USD', '11.99 USD', 1199), array($stored->meta(StripeGateway::META_VAT_NET), $stored->meta(StripeGateway::META_VAT_AMOUNT), $stored->meta(StripeGateway::META_VAT_TOTAL), $stored->meta(StripeGateway::META_TOTAL)));
$webhook(event('charge.refunded', array(
    'id' => 'ch_tax', 'object' => 'charge', 'amount' => 1199, 'amount_refunded' => 1199, 'currency' => 'usd',
    'refunded' => true, 'payment_intent' => 'pi_test_taxed', 'metadata' => array(),
), false, 'evt_tax_refund'));
pin('a full refund of the gross refunds it', array(Order::STATUS_REFUNDED, $before), array($status($taxed), Wallet::balance($buyer)));

harness_section('Stripe Tax and an order core already taxed');

if (class_exists('mindstellar\\billing\\OrderLineStore')) {
    $withLines = static function (array $lines) use ($orders, $buyer): Order {
        $o = $orders::create($buyer, StripeGateway::ID, 9_990_000, 'USD', 0, array('_kind' => 'goods', '_label' => 'Linen tee'));
        \mindstellar\billing\OrderLineStore::add($o->getId(), $lines);

        return $o;
    };
    $item     = array('kind' => 'item', 'title' => 'Linen tee', 'unit' => 8_325_000, 'amount' => 8_325_000);
    $onTop    = $withLines(array($item, array('kind' => 'tax', 'title' => 'VAT 20%', 'unit' => 1_665_000, 'amount' => 1_665_000)));
    $included = $withLines(array(array('unit' => 9_990_000, 'amount' => 9_990_000) + $item, array('kind' => 'tax', 'title' => 'VAT 20%', 'unit' => 1_665_000, 'amount' => 0, 'meta' => array('included' => true))));
    $untaxed  = $withLines(array(array('unit' => 9_990_000, 'amount' => 9_990_000) + $item));
    $taxOn    = new StripeGateway(fake_config(array('tax' => true)), $http, $store);
    $asks     = static function (Order $o) use ($taxOn, $http): bool {
        $http->on('POST', 'checkout/sessions', 200, session($o));
        $taxOn->createCheckout($o);

        return isset($http->lastParams()['automatic_tax']);
    };
    pin('Stripe Tax is left out for tax on top and for tax in the price', array(false, false), array($asks($onTop), $asks($included)));
    pin('and asked for on goods without tax and on a credit package', array(true, true), array($asks($untaxed), $asks($newOrder())));
    $webhook(event('checkout.session.completed', session($onTop), false, 'evt_core_tax'));
    pin('the order\'s own amount settles it', Order::STATUS_PAID, $status($onTop));

    pin('core itself adds no cart tax', false, Plugins::hasHook('cart_tax_lines'));
    Plugins::addHook('cart_tax_lines', static function (\mindstellar\billing\event\CartTaxLines $event): void {
    });
    pin('a plugin that does is seen', true, Plugins::hasHook('cart_tax_lines'));
}

harness_section('the Stripe customer of a returning buyer');

$noted = static function (bool $live, string $customer) use ($newOrder, $store): Order {
    $o = $newOrder();
    $store->setMeta($o->getId(), StripeGateway::META_LIVEMODE, $live);
    $store->setMeta($o->getId(), StripeGateway::META_CUSTOMER, $customer);

    return $o;
};
$noted(false, 'cus_int_old');
$noted(false, 'cus_int_new');
$noted(true, 'cus_int_live');
$next = $newOrder();
pin('the newest order paid in test mode gives its customer', 'cus_int_new', $store->lastCustomer($next, false));
pin('in live mode the live one', 'cus_int_live', $store->lastCustomer($next, true));
$stranger = $orders::create(seed_user($admin, 'stranger', 'stranger@example.test'), StripeGateway::ID, 9_990_000, 'USD', 100);
pin('another buyer gets none', null, $store->lastCustomer($stranger, false));

pin('nothing needed the queue', array(), $queued);

exit(harness_result());
