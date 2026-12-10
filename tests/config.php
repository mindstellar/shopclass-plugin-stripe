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
    return '';
}
function osc_get_preference($name, $section = 'osclass')
{
    return $name === 'site_id' ? 'a1b2c3d4e5f60718' : '';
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

exit(harness_result());
