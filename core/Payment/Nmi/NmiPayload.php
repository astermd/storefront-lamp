<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment\Nmi;

use AsterMD\Storefront\Payment\Buyer;
use AsterMD\Storefront\Payment\OrderEnvelope;
use AsterMD\Storefront\Payment\PaymentCredential;
use AsterMD\Storefront\Payment\SettlementMode;

/**
 * A neutral order envelope → the body `POST /payments/sale` or
 * `POST /payments/auth` takes, in the shape the sales service's
 * `treatments.sync` reads back.
 *
 * **Lines are named by the EMR's own ids, like Stripe and unlike
 * CheckoutChamp or Vrio.** `product_code` is `"{product_id}:{variant_id}"`,
 * so the catalog needs no provider-specific mapping for this provider either
 * -- the same ids every order already carries.
 *
 * **A line sold on a plan is named by the plan alone** -- `product_code` is
 * `"plan:{plan_id}"`, with no product or variant id -- and makes `field_2`
 * `cycle`: `sales` resolves the plan's own product and variant itself, as it
 * does for Stripe's `plan_id` line item. Every other line still carries
 * `"{product_id}:{variant_id}"`, and an order with no plan line is
 * `straight_sale`; a cart may mix the two; one plan line makes the whole
 * order `cycle`, on the same terms
 * {@see \AsterMD\Storefront\Payment\Stripe\StripePayload::orderType()}
 * already does for Stripe. {@see self::lineItemsFor()} still returns null for
 * a plan id that is not an EMR ObjectId, or for a line it cannot name any
 * other way, so the adapter declines before the wire rather than send a gap.
 *
 * **The card is vaulted on every order, including a charge-now one.** A
 * multi-prescription order is settled by `sales` as separate merchant-initiated
 * charges against the same saved card once each prescription is approved on its
 * own ({@see \AsterMD\Storefront\Payment\Nmi\NmiAdapter} capture docs), so the
 * vault entry has to exist from the first call regardless of whether this
 * order holds or charges.
 *
 * **The vault id is NMI's to mint, not this storefront's.** `customer_vault.id`
 * on an add-to-vault request is documented as "generated if omitted" --
 * confirmed against NMI's own published v5 `CustomerVaultAdd` schema -- and
 * the response's `customer_vault_id` is whichever id that turned out to be.
 * {@see NmiAdapter} omits `id` on a fresh card for exactly that reason and
 * reads the vault id back from the response rather than inventing one, then
 * carries it forward as the reusable credential's handle so a later
 * merchant-initiated charge on the same order names the same vaulted card.
 * A plan's renewals reuse it too, but that reuse is `sales`'s to make,
 * citing this first transaction as `initial_transaction_id` on its own
 * merchant-initiated charges -- this storefront's own involvement ends at
 * checkout.
 *
 * **Address keys are `address1`/`address2`/`zip`, confirmed against NMI's own
 * published v5 `BillingAddressRest`/`ShippingAddressRest` schema.** This
 * matters because NMI's API is not internally consistent here: the *response*
 * envelope happens to echo the same names back, but other NMI schemas outside
 * this request (its classic API among them) use `address_1`/`postal_code`
 * instead -- a real divergence worth `docs/INTEGRATION-NOTES.md` if it trips
 * up a future change near this code. `address1` is mandatory whenever an
 * address block is sent: an order with no street address is not one `sales`
 * can run AVS against.
 */
final class NmiPayload
{
    /** The one value `field_1` may carry from this storefront; `preauth_charge` is reserved for `sales`. */
    private const string FIELD_1_CHECKOUT = 'checkout';

    /** `field_2` for an order with no plan line. */
    private const string FIELD_2_STRAIGHT_SALE = 'straight_sale';

    /** `field_2` for an order with at least one plan line -- `sales` resolves that plan's own product and variant. */
    private const string FIELD_2_CYCLE = 'cycle';

    /** An EMR (DocumentDB) ObjectId: what `sales` refuses anything else for in `field_6`. */
    private const string OBJECT_ID = '/^[a-f\d]{24}$/i';

    /** The catalog's own kind for a prescription line. */
    private const string PRESCRIPTION = 'rx';

    /** Canonical attribution key → the merchant-defined field `sales` reads it from. */
    private const array ATTRIBUTION = [
        'affiliate_id' => 'field_8',
        'c1' => 'field_9',
        'c2' => 'field_10',
        'c3' => 'field_11',
        'c4' => 'field_12',
        'c5' => 'field_13',
        'utm_source' => 'field_14',
        'utm_medium' => 'field_15',
        'utm_campaign' => 'field_16',
    ];

    /**
     * What this order may do with the money, given what was asked.
     *
     * The same policy {@see \AsterMD\Storefront\Payment\Stripe\StripePayload::settlementFor()}
     * applies, for the same reason: the EMR's doctor-approval capture
     * mechanism this storefront reported to `sales` works identically
     * whichever provider holds the money, so a hold nothing would ever
     * capture is exactly as wrong here as there.
     */
    public static function settlementFor(OrderEnvelope $order): SettlementMode
    {
        if (!$order->settlement->isAuthorize() || $order->followOn) {
            return SettlementMode::Capture;
        }

        foreach ($order->lines as $line) {
            if ($line->kind === self::PRESCRIPTION || $line->planId === null) {
                return SettlementMode::Authorize;
            }
        }

        return SettlementMode::Capture;
    }

    /**
     * `order_details.line_items`, or null when this order cannot be named the
     * way `sales` currently accepts -- refused rather than sent with a gap.
     *
     * @return list<array{product_code: string, description: string, quantity: int, unit_cost: float}>|null
     */
    public static function lineItemsFor(OrderEnvelope $order): ?array
    {
        $items = [];

        foreach ($order->chargeableLines() as $line) {
            $name = trim($line->name);
            $description = mb_substr($name !== '' ? $name : 'Item', 0, 255);

            if ($line->planId !== null) {
                if (preg_match(self::OBJECT_ID, $line->planId) !== 1) {
                    return null;
                }

                $items[] = [
                    'product_code' => 'plan:' . $line->planId,
                    'description' => $description,
                    'quantity' => $line->quantity,
                    'unit_cost' => self::decimal($line->unitPriceCents),
                ];

                continue;
            }

            if ($line->emrProductId === null || $line->emrVariantId === null
                || preg_match(self::OBJECT_ID, $line->emrProductId) !== 1
                || preg_match(self::OBJECT_ID, $line->emrVariantId) !== 1) {
                return null;
            }

            $items[] = [
                'product_code' => $line->emrProductId . ':' . $line->emrVariantId,
                'description' => $description,
                'quantity' => $line->quantity,
                'unit_cost' => self::decimal($line->unitPriceCents),
            ];
        }

        return $items === [] ? null : $items;
    }

    /**
     * Whether any line is sold on a plan, which is what makes `field_2`
     * `cycle` -- the same rule {@see \AsterMD\Storefront\Payment\Stripe\StripePayload::orderType()}
     * applies for Stripe.
     */
    private static function isCycle(OrderEnvelope $order): bool
    {
        foreach ($order->lines as $line) {
            if ($line->planId !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The payment-identifying part of the body for one credential, or an
     * empty array when this provider cannot charge against it.
     *
     * A fresh token adds the card to the vault with no `id` -- NMI mints one
     * and the adapter reads it back from the response's `customer_vault_id`
     * (`[see class docblock]`) -- and marks the charge customer-initiated; a
     * stored instrument reuses the vault id and the first transaction's id
     * from its handle and sends no card data at all -- NMI's own documented
     * shape for a merchant-initiated charge against a vaulted card.
     *
     * Public for the same reason {@see \AsterMD\Storefront\Payment\CheckoutChamp\CheckoutChampPayload::paymentFor()}
     * is: the adapter has to be able to ask before it posts, so an order body
     * with no payment identification is never sent as if it were a partial
     * request nobody is watching.
     *
     * @return array<string, mixed>
     */
    public static function paymentFor(PaymentCredential $credential): array
    {
        if ($credential->kind === PaymentCredential::KIND_TOKEN && $credential->reference !== '') {
            return [
                'payment_details' => ['payment_token' => $credential->reference],
                'customer_vault' => ['add_to_vault' => true],
                'cit_mit' => ['initiated_by' => 'customer', 'stored_credential_indicator' => 'stored'],
            ];
        }

        if ($credential->isReusable()) {
            $existingVaultId = (string) ($credential->handle['customer_vault_id'] ?? '');
            $initialTransactionId = (string) ($credential->handle['initial_transaction_id'] ?? '');

            if ($existingVaultId !== '' && $initialTransactionId !== '') {
                return [
                    'customer_vault' => ['id' => $existingVaultId],
                    'cit_mit' => [
                        'initiated_by' => 'merchant',
                        'stored_credential_indicator' => 'used',
                        'initial_transaction_id' => $initialTransactionId,
                    ],
                ];
            }
        }

        return [];
    }

    /**
     * The full request body for `/payments/sale` or `/payments/auth`.
     *
     * @param array<string, mixed> $payment from {@see self::paymentFor()}
     * @param list<array<string, mixed>> $lineItems from {@see self::lineItemsFor()}
     *
     * @return array<string, mixed>
     */
    public static function forOrder(
        OrderEnvelope $order,
        array $payment,
        array $lineItems,
        SettlementMode $settlement,
        ?string $processorId,
    ): array {
        $body = [
            'amount' => self::decimal($order->totalCents),
            'currency' => strtoupper($order->currency),
            'order_details' => [
                // The storefront's own idempotency key, not an id NMI mints:
                // refunds and reconciliation outside `sales` link back to the
                // order by this id, so it must be unique and never reused
                // (`[13.37]`'s guarantee already gives it that).
                'id' => $order->idempotencyKey,
                'line_items' => $lineItems,
            ],
            'billing_address' => self::billingAddress($order->buyer),
            'merchant_defined_fields' => self::merchantDefinedFields($order, $settlement),
        ] + $payment;

        $shipping = self::shippingAddress($order->buyer);
        if ($shipping !== null) {
            $body['shipping_address'] = $shipping;
        }

        // Only when the merchant has several MIDs -- absent rather than empty
        // otherwise, on the same no-invented-value terms every optional field
        // here follows.
        if ($processorId !== null && $processorId !== '') {
            $body['processor_id'] = $processorId;
        }

        return $body;
    }

    /**
     * Canonical attribution keys `sales` has no `field_*` slot for, so the
     * adapter can log what it dropped, on the same terms
     * {@see \AsterMD\Storefront\Payment\Stripe\StripePayload::droppedAttribution()}
     * does for Stripe.
     *
     * @param array<string, string> $attribution
     * @return list<string>
     */
    public static function droppedAttribution(array $attribution): array
    {
        $dropped = [];

        foreach ($attribution as $key => $value) {
            if (trim((string) $value) !== '' && !isset(self::ATTRIBUTION[$key])) {
                $dropped[] = (string) $key;
            }
        }

        return $dropped;
    }

    /** @return array<string, string> */
    private static function merchantDefinedFields(OrderEnvelope $order, SettlementMode $settlement): array
    {
        $fields = [
            'field_1' => self::FIELD_1_CHECKOUT,
            'field_2' => self::isCycle($order) ? self::FIELD_2_CYCLE : self::FIELD_2_STRAIGHT_SALE,
        ];

        if ($order->sessionUuid !== null && $order->sessionUuid !== '') {
            $fields['field_3'] = $order->sessionUuid;
        }

        if ($order->followOn) {
            $fields['field_4'] = '1';
        }

        // `field_5` (the plan's next renewal date) is never sent: the synced
        // plan row carries only its first payment and settlement
        // ({@see \AsterMD\Storefront\Catalog\SubscriptionPlans}), never its
        // cadence, so this storefront has no renewal date to state without
        // guessing one. Omitted rather than invented -- `sales` already reads
        // a missing `field_5` as unknown, not as a particular date.

        // `sales` reads only the coupon's own EMR id, never the raw typed
        // code -- there is no field reserved for it, so sending it anywhere
        // else would risk colliding with a slot `sales` assigns a meaning to.
        if ($order->promotionReference !== null && preg_match(self::OBJECT_ID, $order->promotionReference) === 1) {
            $fields['field_6'] = $order->promotionReference;
        }

        if ($settlement->isAuthorize()) {
            $fields['field_7'] = 'pre_auth';
        }

        foreach ($order->attribution as $key => $value) {
            $slot = self::ATTRIBUTION[$key] ?? null;
            $value = trim((string) $value);

            if ($slot !== null && $value !== '') {
                $fields[$slot] = $value;
            }
        }

        return $fields;
    }

    /** @return array<string, string> */
    private static function billingAddress(Buyer $buyer): array
    {
        $billing = $buyer->billing;

        $address = [
            'first_name' => $billing->firstName ?? $buyer->firstName,
            'last_name' => $billing->lastName ?? $buyer->lastName,
            'address1' => $billing->addressLine ?? $buyer->addressLine,
            'city' => $billing->city ?? $buyer->city,
            'state' => $billing->territory ?? $buyer->territory,
            'zip' => $billing->postalCode ?? $buyer->postalCode,
            'country' => $billing->country ?? $buyer->country,
            // Required: `sales` refuses an order with no customer email.
            'email' => $buyer->email,
        ];

        if ($buyer->phone !== '') {
            $address['phone'] = $buyer->phone;
        }

        return $address;
    }

    /**
     * The delivery address, sent whether or not it differs from billing.
     *
     * `sales` reads fulfilment routing off NMI's own `shipping_address` and
     * has no billing fallback for it: an order with no shipping block reaches
     * `sales` with no state to route on and fails `fulfillment_route_not_found`
     * even though the buyer typed one and billing carries it. Matching
     * {@see \AsterMD\Storefront\Payment\Stripe\StripePayload::shipping()},
     * this is always the delivery address `$buyer` itself carries -- never
     * `$buyer->billing`, which answers a different question -- and null only
     * when there is no address at all to send.
     *
     * @return array<string, string>|null
     */
    private static function shippingAddress(Buyer $buyer): ?array
    {
        if ($buyer->addressLine === '') {
            return null;
        }

        $address = [
            'first_name' => $buyer->firstName,
            'last_name' => $buyer->lastName,
            'address1' => $buyer->addressLine,
            'city' => $buyer->city,
            'state' => $buyer->territory,
            'zip' => $buyer->postalCode,
            'country' => $buyer->country,
        ];

        if ($buyer->phone !== '') {
            $address['phone'] = $buyer->phone;
        }

        return $address;
    }

    /**
     * Integer cents as the two-place float NMI's money fields take.
     *
     * A JSON *number*, confirmed against NMI's own v5 schema (`amount` and
     * `unit_cost` are both `type: number`, not strings) -- sent as anything
     * else is a shape NMI's own examples never show and `config:validate`
     * cannot catch.
     */
    private static function decimal(int $cents): float
    {
        return round($cents / 100, 2);
    }
}
