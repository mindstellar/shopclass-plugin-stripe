<?php

/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\stripe\Config;
use mindstellar\stripe\Money;
use mindstellar\stripe\Plugin;
use mindstellar\stripe\StripeGateway;

/*
 * The settings page declaration. Core renders the form, checks CSRF and the admin's
 * capability, validates each field and stores it under the "stripe" section.
 */

$secret = static function (string $name, string $label, string $prefix, string $help): array {
    return array(
        'type'        => 'secret',
        'name'        => $name,
        'label'       => $label,
        'help'        => $help,
        'placeholder' => $prefix . '…',
        'masked'      => true,
        'reveal'      => true,
        'write_only'  => false,
        'attrs'       => array('autocomplete' => 'new-password', 'spellcheck' => 'false'),
        // A blank box keeps the stored key.
        'persist'     => static fn ($value) => trim((string) $value) === '' ? null : trim((string) $value),
        'validate'    => static function ($value) use ($prefix) {
            $value = trim((string) $value);
            if ($value === '') {
                return null;
            }
            $prefixes = $prefix === 'whsec_' ? array('whsec_') : array($prefix, 'r' . substr($prefix, 1));

            foreach ($prefixes as $p) {
                if (str_starts_with($value, $p)) {
                    return null;
                }
            }

            return sprintf(__('This should start with "%s"', 'stripe'), $prefix);
        },
    );
};

$webhook = static function (): void {
    echo '<p><code>' . osc_esc_html(Plugin::webhookUrl()) . '</code></p>';
    echo '<p>' . osc_esc_html(__('In Stripe, open Developers > Webhooks, add an endpoint with this URL, and select these events:', 'stripe')) . '</p><ul>';
    foreach (StripeGateway::EVENTS as $event) {
        echo '<li><code>' . osc_esc_html($event) . '</code></li>';
    }
    echo '</ul><p>' . osc_esc_html(__('Then copy the endpoint\'s signing secret into the webhook secret field for the same mode.', 'stripe')) . '</p>';
};

$warning = static function (string $text, string $url, string $label, bool $newTab = false): void {
    echo '<div class="flashmessage flashmessage-warning" role="status">'
        . osc_esc_html($text)
        . ' <a href="' . osc_esc_html($url) . '"' . ($newTab ? ' target="_blank" rel="noopener"' : '') . '>'
        . osc_esc_html($label) . '</a></div>';
};

// Core 7.1 and later issue their own numbered invoices; one payment should not get two.
$invoiceWarning = static function () use ($warning): void {
    if (!(bool) osc_settings_value(Plugin::PAGE, 'invoices') || !class_exists('mindstellar\\billing\\Invoices') || !\mindstellar\billing\Invoices::enabled()) {
        return;
    }
    $warning(
        __('Shopclass also issues numbered invoices, so each buyer gets two invoices for one payment. Turn off "Issue numbered invoices" in the billing settings, or turn off Stripe invoices here.', 'stripe'),
        osc_admin_base_url(true) . '?page=settings&action=billing',
        __('Billing settings', 'stripe')
    );
};

// Any plugin that adds tax to the cart does it on core's cart_tax_lines, from Shopclass 7.1.
$cartTaxWarning = static function () use ($warning): void {
    if (!(bool) osc_settings_value(Plugin::PAGE, 'automatic_tax') || !Plugins::hasHook('cart_tax_lines')) {
        return;
    }
    $warning(
        __('Another plugin can add tax to shop orders. Stripe Tax skips the orders it taxes, so nobody pays tax twice.', 'stripe'),
        osc_admin_base_url(true) . '?page=plugins',
        __('Plugins', 'stripe')
    );
};

// Asked only while Stripe Tax is on, so the page does not call Stripe for owners who do not use it.
$taxStatus = static function () use ($warning): void {
    if (!(bool) osc_settings_value(Plugin::PAGE, 'automatic_tax')) {
        return;
    }
    $gateway = Plugin::gateway();
    if ($gateway->taxReady() !== false) {
        return;
    }
    $warning(
        __('Stripe Tax is not set up in your Stripe account yet, so no tax is added at checkout. Add your business address and tax registrations in the Stripe dashboard.', 'stripe'),
        $gateway->taxSettingsUrl(),
        __('Stripe Tax settings', 'stripe'),
        true
    );
};

return array(
    'title'      => __('Stripe Payment', 'stripe'),
    'menu'       => 'plugins',
    'menu_title' => __('Stripe', 'stripe'),
    'intro'  => __('Take card payments for credit packages through Stripe Checkout. Buyers pay on a page hosted by Stripe, so no card data reaches this site.', 'stripe'),
    'groups' => array(
        array(
            'title'  => __('Account', 'stripe'),
            'fields' => array(
                array(
                    'type'    => 'radio',
                    'name'    => 'mode',
                    'label'   => __('Mode', 'stripe'),
                    'help'    => __('Test mode uses your test keys and Stripe\'s test cards. No real money moves.', 'stripe'),
                    'options' => array(
                        'test' => __('Test', 'stripe'),
                        'live' => __('Live', 'stripe'),
                    ),
                    'default' => 'test',
                ),
                $secret('test_secret_key', __('Test secret key', 'stripe'), 'sk_test_', __('From Developers > API keys, with "Viewing test data" on. Leave blank to keep the saved key.', 'stripe')),
                $secret('test_webhook_secret', __('Test webhook secret', 'stripe'), 'whsec_', __('The signing secret of your test webhook endpoint. Leave blank to keep the saved one.', 'stripe')),
                $secret('live_secret_key', __('Live secret key', 'stripe'), 'sk_live_', __('From Developers > API keys. A restricted key needs write access to Checkout Sessions and Refunds, and read access to Events and PaymentIntents.', 'stripe')),
                $secret('live_webhook_secret', __('Live webhook secret', 'stripe'), 'whsec_', __('The signing secret of your live webhook endpoint. Leave blank to keep the saved one.', 'stripe')),
            ),
        ),
        array(
            'title'  => __('Webhook', 'stripe'),
            'fields' => array(
                array(
                    'type'   => 'custom',
                    'name'   => 'webhook_info',
                    'label'  => __('Endpoint URL', 'stripe'),
                    'render' => $webhook,
                ),
            ),
        ),
        array(
            'title'  => __('Checkout', 'stripe'),
            'fields' => array(
                array(
                    'type'      => 'text',
                    'name'      => 'name',
                    'label'     => __('Name at checkout', 'stripe'),
                    'default'   => __('Card (Stripe)', 'stripe'),
                    'maxlength' => 60,
                    'required'  => true,
                ),
                array(
                    'type'        => 'text',
                    'name'        => 'currencies',
                    'label'       => __('Currencies', 'stripe'),
                    'placeholder' => 'USD, EUR',
                    'help'        => __('Comma-separated codes. Leave empty to use the site\'s currency (the fees currency on a classifieds site).', 'stripe'),
                    'sanitize'    => static function ($value) {
                        $codes = array_filter(array_map('trim', explode(',', strtoupper((string) $value))));

                        return implode(', ', array_unique($codes));
                    },
                    'validate'    => static function ($value) {
                        foreach (array_filter(array_map('trim', explode(',', (string) $value))) as $code) {
                            if (!in_array($code, Money::SUPPORTED, true)) {
                                return sprintf(__('Stripe does not take "%s"', 'stripe'), $code);
                            }
                        }

                        return null;
                    },
                ),
            ),
        ),
        array(
            'title'  => __('Invoices and tax', 'stripe'),
            'fields' => array(
                array(
                    'type'    => 'checkbox',
                    'name'    => 'invoices',
                    'label'   => __('Stripe invoices', 'stripe'),
                    'help'    => __('Stripe makes an invoice for each payment. Buyers get it by e-mail when customer e-mails are on in your Stripe dashboard.', 'stripe'),
                    'default' => false,
                ),
                array(
                    'type'   => 'custom',
                    'name'   => 'invoice_warning',
                    'label'  => '',
                    'render' => $invoiceWarning,
                ),
                array(
                    'type'    => 'checkbox',
                    'name'    => 'automatic_tax',
                    'label'   => __('Stripe Tax', 'stripe'),
                    'help'    => __('Stripe works out the tax at checkout from the buyer\'s address. Turn on Stripe Tax and add your tax registrations in the Stripe dashboard first.', 'stripe'),
                    'default' => false,
                ),
                array(
                    'type'   => 'custom',
                    'name'   => 'tax_status',
                    'label'  => '',
                    'render' => $taxStatus,
                ),
                array(
                    'type'   => 'custom',
                    'name'   => 'cart_tax_warning',
                    'label'  => '',
                    'render' => $cartTaxWarning,
                ),
                array(
                    'type'    => 'radio',
                    'name'    => 'tax_behavior',
                    'label'   => __('Prices', 'stripe'),
                    'options' => array(
                        'exclusive' => __('Exclude tax: Stripe adds tax on top of the price', 'stripe'),
                        'inclusive' => __('Include tax: the price already holds the tax', 'stripe'),
                    ),
                    'default' => 'exclusive',
                    'depends' => 'automatic_tax',
                ),
                array(
                    'type'        => 'text',
                    'name'        => 'tax_code',
                    'label'       => __('Product tax code', 'stripe'),
                    'placeholder' => 'txcd_20030000',
                    'help'        => __('Optional. The Stripe tax code for what you sell, such as txcd_20030000 for general services. Leave empty to use the default in your Stripe tax settings.', 'stripe'),
                    'maxlength'   => 13,
                    'depends'     => 'automatic_tax',
                    'sanitize'    => static fn ($value) => strtolower(trim((string) $value)),
                    'validate'    => static function ($value) {
                        return $value === '' || Config::isTaxCode((string) $value) ? null : __('A tax code is txcd_ followed by 8 digits', 'stripe');
                    },
                ),
                array(
                    'type'    => 'checkbox',
                    'name'    => 'company_details',
                    'label'   => __('Company details', 'stripe'),
                    'help'    => __('Ask buyers for a billing address, a business name and a tax ID (such as a VAT number) at checkout.', 'stripe'),
                    'default' => false,
                ),
                array(
                    'type'    => 'checkbox',
                    'name'    => 'tax_id_required',
                    'label'   => __('Require a tax ID', 'stripe'),
                    'help'    => __('Buyers in countries where Stripe can collect a tax ID must enter one to pay.', 'stripe'),
                    'default' => false,
                    'depends' => 'company_details',
                ),
            ),
        ),
    ),
);
