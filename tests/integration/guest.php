<?php
/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The return page for a guest order and for an account order, against core's real billing layer
 * and a scratch database, with Stripe faked. On a core before guest orders only the account part runs.
 *
 * Needs core's scratch MySQL (see core's tests/lib/scratchdb.php). Usage:
 *   SHOPCLASS_CORE=/path/to/core php tests/integration/guest.php
 */

$core = rtrim(getenv('SHOPCLASS_CORE') ?: dirname(__DIR__, 3) . '/shopclass', '/');
require_once $core . '/tests/lib/boot.php';
require_once $core . '/tests/lib/harness.php';
require_once $core . '/tests/lib/api-admin-kit.php';

$admin = api_admin_boot('osc_stripe_guest');

spl_autoload_register(static function (string $class): void {
    $prefix = 'mindstellar\\stripe\\';
    if (strncmp($class, $prefix, strlen($prefix)) === 0) {
        require __DIR__ . '/../../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
require_once __DIR__ . '/../lib/fakes.php';

use mindstellar\billing\Billing;
use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\stripe\CoreOrderStore;
use mindstellar\stripe\Plugin;
use mindstellar\stripe\StripeGateway;

seed_locale($admin);
seed_currency($admin);
foreach (array('enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'billing_currency' => 'USD', 'rewriteEnabled' => '0') as $k => $v) {
    osc_set_preference($k, $v, 'osclass', 'STRING');
}
osc_set_preference(Billing::PREF_ENABLED, '1', Billing::PREF_GROUP, 'BOOLEAN');
scratchdb_forget_cache();
osc_reset_preferences();

$http    = new FakeHttp();
$store   = new CoreOrderStore();
$gateway = new StripeGateway(fake_config(), $http, $store, static fn (): array => array('', ''));
PaymentGatewayRegistry::getInstance()->register($gateway);

$tom = seed_user($admin, 'tom', 'tom@example.test');
$ann = seed_user($admin, 'ann', 'ann@example.test');

$guests = function_exists('osc_billing_can_view_order');
$goods  = static fn (int $userId): Order => OrderStore::create($userId, StripeGateway::ID, 9_990_000, 'USD', 0, array(
    '_kind'  => 'goods',
    '_label' => 'Linen tee',
    '_buyer' => array('email' => $userId === 0 ? 'Gail@example.test' : 'tom@example.test', 'name' => 'Gail', 'phone' => ''),
));
$status = static fn (Order $order): string => OrderStore::find($order->getId())->getStatus();
/** Sign in as $userId (0: signed out) and send `key` as a request parameter. */
$visit = static function (int $userId, string $key = ''): void {
    test_sign_in_user($userId > 0 ? User::getInstance()->findByPrimaryKey($userId) : null);
    $_GET     = $key === '' ? array() : array('key' => $key);
    $_REQUEST = $_GET;
    Params::init();
};
/** Start checkout as the buyer would, and give back the success URL Stripe was told. */
$checkout = static function (Order $order) use ($gateway, $http): string {
    if ($order->getUserId() === 0) {
        // The request that places a guest order may hand its key to the gateway.
        \mindstellar\billing\OrderLink::grant($order);
    }
    $http->on('POST', 'checkout/sessions', 200, session($order));
    $gateway->createCheckout($order);
    $http->on('GET', 'checkout/sessions/cs_test_abc' . $order->getId(), 200, session($order));

    return (string) ($http->lastParams()['success_url'] ?? '');
};
$keyOf = static function (string $url): string {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

    return (string) ($q['key'] ?? '');
};
$back = static fn (Order $order): string => Plugin::returnTarget($gateway, $store, $order->getId(), 'cs_test_abc' . $order->getId());
$asked = static fn (): int => count(array_filter($http->requests, static fn (array $r): bool => $r['method'] === 'GET'));

harness_section('a guest order');

if (!$guests) {
    check('skipped: this core has no guest orders', true);
} else {
    $order = $goods(0);
    $other = $goods(0);
    $url   = $checkout($order);
    $key   = $keyOf($url);
    check('the return URL Stripe is given carries the order\'s key', $key !== '' && hash_equals(osc_billing_order_key($order->getId()), $key), $url);
    check('and Stripe still fills in the session', str_contains($url, 'session_id={CHECKOUT_SESSION_ID}'));
    $cancel = (string) ($http->lastParams()['cancel_url'] ?? '');
    pin('backing out goes to the order\'s own page with the same key, not to sign in', [osc_billing_order_return_url($order->getId()), $key], [$cancel, $keyOf($cancel)]);
    pin('the e-mail sent along is the one given at checkout', 'Gail@example.test', $http->lastParams()['customer_email'] ?? null);
    pin('the gateway is offered to guests', true, $gateway instanceof \mindstellar\billing\GuestGateway);

    $calls = $asked();
    $visit(0);
    pin('a visitor with no key is sent to sign in', osc_user_login_url(), $back($order));
    $visit(0, \mindstellar\billing\OrderLink::key($other));
    pin('another guest order\'s key is refused', osc_billing_orders_url(), $back($order));
    $visit(0, substr($key, 0, -2) . (substr($key, -2) === 'AA' ? 'BB' : 'AA'));
    pin('a changed key is refused', osc_billing_orders_url(), $back($order));
    $visit($ann);
    pin('a signed-in user who is not the buyer is refused', osc_billing_orders_url(), $back($order));
    pin('none of them asked Stripe or settled it', array($calls, Order::STATUS_PENDING), array($asked(), $status($order)));

    $visit(0, $key);
    $to = $back($order);
    pin('the buyer with the key pays', Order::STATUS_PAID, $status($order));
    pin('and goes back to the order\'s own page', osc_billing_order_return_url($order->getId()), $to);
    $visit(0, $keyOf($to));
    check('which opens with the key it carries', osc_billing_can_view_order($order->getId()));
}

harness_section('the Stripe customer of a returning guest');

if (!$guests) {
    check('skipped: this core has no guest orders', true);
} else {
    $paid = $goods(0);
    \mindstellar\billing\GuestOrders::remember($paid);
    $store->setMeta($paid->getId(), StripeGateway::META_LIVEMODE, false);
    $store->setMeta($paid->getId(), StripeGateway::META_CUSTOMER, 'cus_guest_int');
    $next = $goods(0);
    pin('the last guest order with the same e-mail gives its customer', 'cus_guest_int', $store->lastCustomer($next, 'Gail@example.test', false));
    pin('another e-mail gets none', null, $store->lastCustomer($next, 'someone@example.test', false));
    pin('an account order never takes a guest\'s customer', null, $store->lastCustomer($goods($ann), 'Gail@example.test', false));
}

harness_section('an account order');

$mine = $goods($tom);
$url  = $checkout($mine);
pin('the return URL carries no key', '', $keyOf($url));
pin('backing out goes to the cancel URL set up, as before', 'https://shop.test/buy', $http->lastParams()['cancel_url'] ?? null);
pin('the e-mail sent along is the buyer\'s', 'tom@example.test', $http->lastParams()['customer_email'] ?? null);
$calls = $asked();
$visit(0);
pin('signed out, the buyer is sent to sign in', osc_user_login_url(), $back($mine));
$visit($ann);
pin('another user is refused', osc_billing_orders_url(), $back($mine));
if ($guests) {
    $guest = $goods(0);
    $visit($ann, \mindstellar\billing\OrderLink::key($guest));
    pin('so is another user holding a guest order\'s key', osc_billing_orders_url(), $back($mine));
}
pin('none of them asked Stripe', array($calls, Order::STATUS_PENDING), array($asked(), $status($mine)));
$visit($tom);
$to = $back($mine);
pin('the owner pays', Order::STATUS_PAID, $status($mine));
pin('and goes back as before', osc_billing_order_return_url($mine->getId()), $to);
pin('with no key on the way', '', $keyOf($to));

exit(harness_result());
