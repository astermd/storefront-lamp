<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Domain;

/**
 * Which subscription plan a cart line is sold on, read off the catalog in
 * the one place every reader asks it.
 *
 * `theme:sync` puts a variant the EMR sells on plans onto all of them:
 * `plans` lists every one, lowest id first, and `plan` is the default the
 * variant is priced on ({@see \AsterMD\Storefront\Catalog\CatalogBuilder}).
 * The cart prices a line on the plan the buyer chose, the order names it, the
 * settlement follows its first charge and the checkout offers the others. If
 * those four each resolved a line's plan their own way, the plan charged
 * could differ from the plan shown, the plan held from the plan named, and
 * nothing would say so.
 *
 * `plan` is what says a variant is sold on a plan at all. An override that
 * sells the variant one-off sets it to null and leaves the generated `plans`
 * beside it, so `plans` is never read without `plan`; and a catalog synced
 * before `plans` existed carries `plan` alone, which is one plan to choose
 * from.
 *
 * Whether the variant is also sold one-off is read here too, off the
 * `one_time` node `theme:sync` writes for every variant the channel sells
 * that way ({@see self::oneTime()}). When it is sold both ways the buyer
 * chooses, and the choice of buying once is stored where a plan's id would
 * be, as {@see self::ONE_TIME}. It resolves here to no plan at all, so the
 * order, the settlement and the coupon quote treat the line exactly as a
 * variant that was never on a plan, without any of them knowing the value.
 */
final class VariantPlans
{
    /**
     * What a cart line stores when the buyer chose to buy a variant once
     * rather than on one of its plans. Never a plan's id: those are the EMR's
     * object ids.
     */
    public const string ONE_TIME = 'one_time';

    /**
     * The variant an order line is on: the one chosen, or the first when
     * nothing was chosen or the product no longer has the one that was.
     *
     * @param array<string, mixed>|null $product
     * @return array<string, mixed>|null
     */
    public static function variant(?array $product, ?string $variantId): ?array
    {
        $variants = is_array($product['variants'] ?? null) ? array_values(array_filter($product['variants'], 'is_array')) : [];

        if ($variants === []) {
            return null;
        }

        if ($variantId !== null && $variantId !== '') {
            foreach ($variants as $variant) {
                if ((string) ($variant['id'] ?? '') === $variantId) {
                    return $variant;
                }
            }
        }

        return $variants[0];
    }

    /**
     * Every plan the variant is sold on, the default first; empty when it is
     * sold one-off.
     *
     * The default is whatever `plan` says rather than the first of `plans`,
     * so an override that names another plan as the default is obeyed.
     *
     * @param array<string, mixed>|null $variant
     * @return list<array<string, mixed>>
     */
    public static function of(?array $variant): array
    {
        $default = $variant['plan'] ?? null;
        if (!is_array($default) || !self::isPlan($default)) {
            return [];
        }

        $plans = [$default];
        foreach ((array) ($variant['plans'] ?? []) as $plan) {
            if (is_array($plan) && self::isPlan($plan) && $plan['id'] !== $default['id']) {
                $plans[] = $plan;
            }
        }

        return $plans;
    }

    /**
     * What the variant costs bought once, as `['price_cents' => int]`, or
     * null when the channel does not sell it that way.
     *
     * `theme:sync` writes the node for every variant the channel sells
     * one-off, and leaves it off a variant sold only through a plan. A node
     * set to null, or to anything that is not a non-negative price, is a
     * deployment's override saying "not one-off". With no node at all -- a
     * catalog synced before the node existed, or a product written by hand --
     * the variant is read the way it always was: one-off exactly when it is
     * on no plan, at its own `price_cents`.
     *
     * @param array<string, mixed>|null $variant
     * @return array{price_cents: int}|null
     */
    public static function oneTime(?array $variant): ?array
    {
        if ($variant === null) {
            return null;
        }

        if (!array_key_exists('one_time', $variant)) {
            return self::of($variant) === [] ? ['price_cents' => (int) ($variant['price_cents'] ?? 0)] : null;
        }

        $node = $variant['one_time'];
        if (!is_array($node) || !is_int($node['price_cents'] ?? null) || $node['price_cents'] < 0) {
            return null;
        }

        return ['price_cents' => $node['price_cents']];
    }

    /**
     * Whether the variant may be bought once.
     *
     * @param array<string, mixed>|null $variant
     */
    public static function offersOneTime(?array $variant): bool
    {
        return self::oneTime($variant) !== null;
    }

    /**
     * What buying the variant once costs. A variant that is not sold one-off
     * has only its `price_cents` to answer with; callers that must not charge
     * that ask {@see self::offersOneTime()} first.
     *
     * @param array<string, mixed> $variant
     */
    public static function oneTimePriceCents(array $variant): int
    {
        return self::oneTime($variant)['price_cents'] ?? (int) ($variant['price_cents'] ?? 0);
    }

    /**
     * Whether the variant can be bought at all: once, or on a plan. A
     * variant that is neither is one an override switched off both ways.
     *
     * @param array<string, mixed>|null $variant
     */
    public static function sellable(?array $variant): bool
    {
        return self::offersOneTime($variant) || self::of($variant) !== [];
    }

    /**
     * The plan the line is sold on: the one with this id when the variant is
     * sold on it, otherwise the default; null when the variant is sold
     * one-off, or bought once because the buyer chose that.
     *
     * Falling back rather than refusing is right for the readers that call
     * this -- the order, the settlement, the price -- because an id the
     * variant no longer offers can only come from a re-sync since the buyer
     * chose, and the default is the plan those readers priced the variant on
     * before choosing existed. The buyer's own choice is checked strictly,
     * with {@see self::offers()}, before it is ever stored. Buying once falls
     * back the same way once the variant stops offering it.
     *
     * @param array<string, mixed>|null $variant
     * @return array<string, mixed>|null
     */
    public static function chosen(?array $variant, ?string $planId): ?array
    {
        if ($planId === self::ONE_TIME && self::oneTimeIsAChoice($variant)) {
            return null;
        }

        $plans = self::of($variant);

        foreach ($plans as $plan) {
            if ($planId !== null && $plan['id'] === $planId) {
                return $plan;
            }
        }

        return $plans[0] ?? null;
    }

    /**
     * What a cart line stores as its choice: {@see self::ONE_TIME} while the
     * buyer chose to buy once and the variant is still sold once, otherwise
     * the plan {@see self::chosen()} resolves to, and null for a variant sold
     * one-off only that nobody chose for.
     *
     * Buying once has to be stored in so many words: null already means "the
     * default plan", for a line stored before plans could be chosen and for a
     * line nobody has chosen for yet, which is on its subscription. It is
     * kept on a dose sold once only, where it changes nothing, so that
     * switching through that dose to one also sold on plans does not quietly
     * put the buyer on a subscription they turned down.
     *
     * @param array<string, mixed>|null $variant
     */
    public static function choice(?array $variant, ?string $planId): ?string
    {
        if ($planId === self::ONE_TIME && self::offersOneTime($variant)) {
            return self::ONE_TIME;
        }

        $plan = self::chosen($variant, $planId);

        return is_string($plan['id'] ?? null) ? $plan['id'] : null;
    }

    /**
     * Whether the buyer may choose this for the variant: one of its plans,
     * or, for {@see self::ONE_TIME}, buying once where that is offered beside
     * its plans. A variant sold one-off only has nothing to choose.
     *
     * @param array<string, mixed>|null $variant
     */
    public static function offers(?array $variant, string $planId): bool
    {
        if ($planId === self::ONE_TIME) {
            return self::oneTimeIsAChoice($variant);
        }

        foreach (self::of($variant) as $plan) {
            if ($plan['id'] === $planId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a stored choice still stands: null always does (it is the
     * default plan, or one-off), a plan only while the variant is sold on
     * it, and buying once while the variant is still sold once -- even where
     * a re-sync took its plans away, since the buyer is still buying it the
     * way they chose, at the same price. One that does not stand is what a
     * re-sync leaves behind.
     *
     * @param array<string, mixed>|null $variant
     */
    public static function stillOffered(?array $variant, ?string $planId): bool
    {
        if ($planId === self::ONE_TIME) {
            return self::offersOneTime($variant);
        }

        return $planId === null || self::offers($variant, $planId);
    }

    /** @param array<string, mixed>|null $variant */
    private static function oneTimeIsAChoice(?array $variant): bool
    {
        return self::offersOneTime($variant) && self::of($variant) !== [];
    }

    /** @param array<string, mixed> $plan */
    private static function isPlan(array $plan): bool
    {
        return is_string($plan['id'] ?? null) && $plan['id'] !== '';
    }
}
