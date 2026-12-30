<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Checkout;

/**
 * One recorded order as an entry of the treatment sync's `order_ids`.
 *
 * The EMR reads a Stripe or NMI order back from the payment itself, so the
 * reference alone names it. It does not read a Vrio or CheckoutChamp order's
 * contents from the CRM: such an order has to say what was bought, and the EMR
 * answers `treatments.purchase.missing` for one that does not.
 *
 * Built from the order row and nothing else. The checkout, the receipt batch
 * and the reconciliation sweep all sync the same order, and the EMR refuses a
 * repeat whose details differ (`treatments.purchase.mismatch`), so all three
 * have to read the one record that cannot change between them.
 */
final class TreatmentOrder
{
    /** The provider categories whose orders must carry their purchase. */
    private const array DESCRIBED_PROVIDERS = ['vrio', 'checkout_champ'];

    private const string CYCLE = 'cycle';

    private const string STRAIGHT_SALE = 'straight_sale';

    /**
     * An order with no local row is sent by its reference alone: there is
     * nothing to describe it from, and the EMR's refusal is what gets logged.
     *
     * `unit_amount` is integer cents and the price *before* any discount. The
     * EMR works the discount out as the sum of `unit_amount × quantity` less
     * what was charged, so a discounted price here would hide it. `coupon` is
     * the code the buyer applied.
     *
     * @param array<string, mixed>|null $order as {@see \AsterMD\Storefront\Repository\OrderRepository::findByReference()} returns it
     * @return string|array{order_id: string, order_type: string, items: list<array<string, string|int>>, coupon?: string, upsell?: true}
     */
    public static function entry(string $reference, ?array $order): string|array
    {
        if ($order === null || !in_array($order['provider_category'] ?? null, self::DESCRIBED_PROVIDERS, true)) {
            return $reference;
        }

        $items = [];
        $type = self::STRAIGHT_SALE;

        foreach ((array) ($order['lines'] ?? []) as $line) {
            // A line the provider was never told about is not part of the
            // order the EMR is importing.
            if (($line['sent_to_provider'] ?? false) !== true) {
                continue;
            }

            $items[] = self::item($line);

            if (self::text($line['plan_id'] ?? null) !== null) {
                $type = self::CYCLE;
            }
        }

        $entry = ['order_id' => $reference, 'order_type' => $type, 'items' => $items];

        $coupon = self::text($order['promotion_code'] ?? null);
        if ($coupon !== null) {
            $entry['coupon'] = $coupon;
        }

        if (($order['is_upsell'] ?? false) === true) {
            $entry['upsell'] = true;
        }

        return $entry;
    }

    /**
     * A plan line is named by its plan alone, any other by product and variant.
     *
     * The catalog gives a product without variants one synthetic variant whose
     * id is the product's own; the EMR wants `variant_id` left out for those.
     *
     * @param array<string, mixed> $line
     * @return array<string, string|int>
     */
    private static function item(array $line): array
    {
        $plan = self::text($line['plan_id'] ?? null);
        $product = self::text($line['emr_product_id'] ?? null);
        $variant = self::text($line['emr_variant_id'] ?? null);

        $named = $plan !== null
            ? ['plan_id' => $plan]
            : ['product_id' => $product, 'variant_id' => $variant === $product ? null : $variant];

        return array_filter([
            ...$named,
            'quantity' => (int) $line['quantity'],
            'unit_amount' => (int) $line['unit_price_cents'],
            'name' => self::text($line['name'] ?? null),
        ], static fn (mixed $value): bool => $value !== null);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
