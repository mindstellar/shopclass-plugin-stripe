<?php

/*
 * This file is part of the Stripe Payment plugin for Shopclass.
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\stripe;

use Closure;
use mindstellar\billing\CallbackResult;
use mindstellar\billing\Order;
use mindstellar\stripe\Http\HttpException;
use Throwable;

/**
 * Stripe's check of the VAT number a buyer gave: read when the order is paid, and updated by the
 * customer.tax_id.updated event on the orders it belongs to.
 */
final class VatCheck
{
    /** The check results Stripe reports for a tax ID. */
    public const STATUSES = array('pending', 'verified', 'unverified', 'unavailable');

    /**
     * @param StripeApi $api
     * @param Closure   $orderOf fn(array $session): ?Order -- this site's order for a checkout session
     * @param Closure   $note    fn(int $orderId, string $key, string $value): void -- store order meta
     */
    public function __construct(private StripeApi $api, private Closure $orderOf, private Closure $note)
    {
    }

    /**
     * The admin's words for a check result, or null for one this plugin does not know.
     *
     * @param string $status
     *
     * @return string|null
     */
    public static function label(string $status): ?string
    {
        return match ($status) {
            'verified'    => __('Verified', 'stripe'),
            'unverified'  => __('Not verified', 'stripe'),
            'pending'     => _x('Pending', 'VAT check status', 'stripe'),
            'unavailable' => __('Not available', 'stripe'),
            default       => null,
        };
    }

    /**
     * Stripe's check of the tax IDs a buyer gave: "pending" when Stripe cannot say yet, null when
     * Stripe does not check that kind of ID. One request; a failure only means "pending".
     *
     * @param string|null $customer
     * @param string      $taxIds As noted on the order: "eu_vat DE1" or "eu_vat DE1, gb_vat GB2"
     *
     * @return string|null
     */
    public function statusFor(?string $customer, string $taxIds): ?string
    {
        if ($customer === null || !str_starts_with($customer, 'cus_')) {
            return 'pending';
        }
        try {
            $list = $this->api->taxIds($customer)['data'] ?? null;
        } catch (Throwable) {
            return 'pending';
        }
        $wanted = explode(', ', $taxIds);
        foreach (is_array($list) ? $list : array() as $item) {
            if (is_array($item) && in_array(self::text($item), $wanted, true)) {
                return self::statusOf($item);
            }
        }

        return 'pending';
    }

    /**
     * A tax ID Stripe has checked again. Read from Stripe, then noted on this site's orders that
     * customer paid with that ID, found through the customer's checkout sessions at Stripe.
     *
     * @param array<string,mixed> $object The event's tax ID, trusted only for its ids
     *
     * @return CallbackResult
     * @throws HttpException when Stripe cannot be reached or fails, so the event is retried
     */
    public function updated(array $object): CallbackResult
    {
        $id       = (string) ($object['id'] ?? '');
        $customer = self::customerOf($object) ?? '';
        if (!preg_match('/^txi_[A-Za-z0-9_]{1,250}$/D', $id) || !preg_match('/^cus_[A-Za-z0-9_]{1,250}$/D', $customer)) {
            return CallbackResult::ignored('not a customer\'s tax ID');
        }
        try {
            $taxId = $this->api->taxId($customer, $id);
        } catch (HttpException $e) {
            if ($e->getCode() === 404) {
                return CallbackResult::ignored('no such tax ID');
            }
            throw $e;
        }
        $text   = self::text($taxId);
        $status = self::statusOf($taxId);
        if (($taxId['id'] ?? null) !== $id || self::customerOf($taxId) !== $customer || $text === null || $status === null) {
            return CallbackResult::ignored('tax ID not checked by Stripe');
        }

        $sessions = $this->api->customerSessions($customer)['data'] ?? null;
        $noted    = 0;
        foreach (is_array($sessions) ? $sessions : array() as $session) {
            $order = is_array($session) ? ($this->orderOf)($session) : null;
            if (!$order instanceof Order || $order->meta(StripeGateway::META_CUSTOMER) !== $customer
                || !in_array($text, explode(', ', (string) $order->meta(StripeGateway::META_VAT_ID)), true)
                || $order->meta(StripeGateway::META_VAT_STATUS) === $status) {
                continue;
            }
            ($this->note)($order->getId(), StripeGateway::META_VAT_STATUS, $status);
            $noted++;
        }

        return CallbackResult::ignored($noted === 0 ? 'no order to update' : 'tax ID check noted on ' . $noted . ' order(s)');
    }

    /**
     * A tax ID as the order notes it, such as "eu_vat EE123456789".
     *
     * @param array<string,mixed> $taxId
     *
     * @return string|null
     */
    private static function text(array $taxId): ?string
    {
        return is_string($taxId['type'] ?? null) && is_string($taxId['value'] ?? null) ? $taxId['type'] . ' ' . $taxId['value'] : null;
    }

    /**
     * The customer a tax ID belongs to. Newer API versions name it under owner as well.
     *
     * @param array<string,mixed> $taxId
     *
     * @return string|null
     */
    private static function customerOf(array $taxId): ?string
    {
        foreach (array($taxId['customer'] ?? null, $taxId['owner']['customer'] ?? null) as $value) {
            if (is_array($value)) {
                $value = $value['id'] ?? null;
            }
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Stripe's check of a tax ID, or null when Stripe does not check that kind.
     *
     * @param array<string,mixed> $taxId
     *
     * @return string|null
     */
    private static function statusOf(array $taxId): ?string
    {
        $status = $taxId['verification']['status'] ?? null;

        return in_array($status, self::STATUSES, true) ? $status : null;
    }
}
