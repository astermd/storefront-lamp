<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Domain;

/**
 * Every rule §7 states about a cart, as pure code over a {@see Cart} and a
 * {@see ProductCatalog}. No I/O, no framework types, no persistence — which
 * is what makes the whole rule set cheap to cover exhaustively, and what
 * keeps the rules identical whether the mutation arrived from the mini-cart
 * drawer, from a checkout order bump (`[27.11]`), or from a product page
 * whose cart view was bypassed entirely (`[8.0c]`: removing a view must never
 * remove a rule).
 *
 * Two rules here are the ones that cost money when they are wrong. A
 * `free-addon` line is priced at zero whatever the catalog says its
 * standalone price is (`[7.14a]`), because a supply appearing as a charge on
 * a receipt is a refund request. A `priced-addon` is the opposite case: the
 * channel put a price on it, so it rides along with its parent as its own
 * charged line at that price. And an attachment that cannot be added blocks its parent with a
 * stated reason rather than dropping quietly (`[7.20]`) — shipping an
 * injectable with no syringe is the failure this rule exists to prevent.
 *
 * A second prescription joins the first rather than replacing it (`[8.0f]`,
 * `[8.0h]`). What keeps that safe is not here: a cart with two or more
 * collects no questionnaire on the storefront at all (`[8.0i]`,
 * {@see \AsterMD\Storefront\Funnel\FunnelRules::collectsOnStorefront()}), so
 * no single intake is ever mistaken for an assessment of every treatment.
 */
final class CartRules
{
    public const string UNKNOWN_PRODUCT = 'That product is not available.';

    public const string GEO_BLOCKED = 'This product is not available in your region.';

    public const string UNKNOWN_VARIANT = 'Choose a treatment plan before continuing.';

    public const string UNKNOWN_SUBSCRIPTION = 'That subscription is not available for this treatment.';

    /** sprintf: parent name, unavailable child slug. */
    public const string CHILD_UNAVAILABLE = '%s cannot be added right now: a required item (%s) is unavailable.';

    /** sprintf: child name, parent name. */
    public const string CHILD_LOCKED = '%s is included with %s and cannot be changed on its own.';

    public const string RX_QTY_FIXED = 'Prescription quantities are fixed at one per order.';

    /** sprintf: cap, product name. */
    public const string QTY_CAPPED = 'You can order up to %d of %s.';

    /** sprintf: comma-joined product names. */
    public const string TERRITORY_BLOCKED = 'These products are not available in your region: %s.';

    public function __construct(private readonly ProductCatalog $catalog)
    {
    }

    /**
     * `[7.1]`–`[7.7]`, `[7.13]`, `[7.14a]`, `[7.20]`, `[8.0h]`, `[12.4]`,
     * `[12.7]`. Every gate is evaluated before anything is mutated, so a
     * rejected add leaves the cart byte-identical to what it was.
     *
     * `[7.8]` establishes that a bundled line is not the buyer's to change;
     * this guard applies that same rule to `add()` when a request names the
     * child's slug directly, checked before the existing-line lookup is used
     * for anything else, so posting a child's slug is refused before it can
     * change any line.
     */
    public function add(Cart $cart, string $slug, ?string $variantId = null, int $quantity = 1): CartOutcome
    {
        $product = $this->catalog->product($slug);
        if ($product === null) {
            return CartOutcome::rejected(self::UNKNOWN_PRODUCT);
        }

        if (self::blocksTerritory($product, $cart->shippingTerritory)) {
            return CartOutcome::rejected(self::GEO_BLOCKED);
        }

        if ($variantId !== null && self::variant($product, $variantId) === null) {
            return CartOutcome::rejected(self::UNKNOWN_VARIANT);
        }

        $unattachable = $this->unattachableDescendant($slug, $cart->shippingTerritory);
        if ($unattachable !== null) {
            return CartOutcome::rejected(sprintf(
                self::CHILD_UNAVAILABLE,
                (string) ($product['name'] ?? $product['slug']),
                $unattachable,
            ));
        }

        $line = $cart->line($slug);
        if ($line !== null && $line->isChild()) {
            $parent = $cart->line($line->parentSlug ?? '');

            return CartOutcome::rejected(sprintf(
                self::CHILD_LOCKED,
                $line->name,
                $parent?->name ?? (string) $line->parentSlug,
            ));
        }


        if ($line === null) {
            $line = self::newLine($product, null);
            $line->quantity = 0;
            $cart->put($line);
        }

        if ($variantId !== null) {
            $line->variantId = $variantId;
        }
        $line->planId = self::planFor($product, $line->variantId, $line->planId);
        $line->unitPriceCents = self::priceFor($product, $line->variantId, $line->planId);
        $line->quantity = self::clampQuantity($product, $line->quantity + max(1, $quantity));

        $this->attachChildren($cart, $slug);

        return CartOutcome::accepted();
    }

    /** `[7.8]`, `[7.9]`. */
    public function remove(Cart $cart, string $slug): CartOutcome
    {
        $line = $cart->line($slug);
        if ($line === null) {
            return CartOutcome::rejected(self::UNKNOWN_PRODUCT);
        }

        if ($line->isChild()) {
            $parent = $cart->line($line->parentSlug ?? '');

            return CartOutcome::rejected(sprintf(
                self::CHILD_LOCKED,
                $line->name,
                $parent?->name ?? (string) $line->parentSlug,
            ));
        }

        $cart->forget($slug);
        $this->reattachRequiredChildren($cart);

        return CartOutcome::accepted();
    }

    /**
     * `[7.16]`: the explicit quantity operation the cart never had, bounded by
     * a per-product maximum and re-running the geo and bundle rules on every
     * change — which is what closes `[7.13]`, where an increment used to slip
     * past both.
     *
     * Zero routes through {@see self::remove()} rather than deleting the line
     * here, so a bundled child gets the same refusal whether the buyer pressed
     * the bin or stepped the quantity down to nothing.
     *
     * The descendant check (`[7.20]`) runs before the quantity is assigned,
     * the same discipline {@see self::add()} follows, so a rejected call
     * leaves the line byte-identical — a required attachment that is
     * currently blocked in this territory must refuse the change rather than
     * let the quantity move while the bundle it depends on stays unshippable.
     */
    public function setQuantity(Cart $cart, string $slug, int $quantity): CartOutcome
    {
        $line = $cart->line($slug);
        if ($line === null) {
            return CartOutcome::rejected(self::UNKNOWN_PRODUCT);
        }

        if ($line->isChild()) {
            $parent = $cart->line($line->parentSlug ?? '');

            return CartOutcome::rejected(sprintf(
                self::CHILD_LOCKED,
                $line->name,
                $parent?->name ?? (string) $line->parentSlug,
            ));
        }

        if ($quantity <= 0) {
            return $this->remove($cart, $slug);
        }

        if ($line->kind === 'rx') {
            return CartOutcome::rejected(self::RX_QTY_FIXED);
        }

        $product = $this->catalog->product($slug);
        if ($product === null) {
            return CartOutcome::rejected(self::UNKNOWN_PRODUCT);
        }

        if (self::blocksTerritory($product, $cart->shippingTerritory)) {
            return CartOutcome::rejected(self::GEO_BLOCKED);
        }

        $unattachable = $this->unattachableDescendant($slug, $cart->shippingTerritory);
        if ($unattachable !== null) {
            return CartOutcome::rejected(sprintf(self::CHILD_UNAVAILABLE, $line->name, $unattachable));
        }

        $clamped = self::clampQuantity($product, $quantity);
        $line->quantity = $clamped;
        $this->attachChildren($cart, $slug);

        return $clamped < $quantity
            ? CartOutcome::accepted(sprintf(self::QTY_CAPPED, $clamped, $line->name))
            : CartOutcome::accepted();
    }

    /**
     * `[12.4]`, `[12.7]`: a variant is a plan, so choosing one is the moment an
     * Rx line stops being zero-priced. An identifier that does not belong to
     * that product is refused rather than falling back to the first variant,
     * because silently substituting a plan the buyer did not choose makes the
     * charge and the fulfilment disagree with what was displayed (`[12.9]`).
     */
    public function chooseVariant(Cart $cart, string $slug, string $variantId): CartOutcome
    {
        $line = $cart->line($slug);
        $product = $this->catalog->product($slug);
        if ($line === null || $product === null) {
            return CartOutcome::rejected(self::UNKNOWN_PRODUCT);
        }

        if (self::variant($product, $variantId) === null) {
            return CartOutcome::rejected(self::UNKNOWN_VARIANT);
        }

        $line->variantId = $variantId;
        $line->planId = self::planFor($product, $variantId, $line->planId);
        $line->unitPriceCents = self::priceFor($product, $variantId, $line->planId);

        return CartOutcome::accepted();
    }

    /**
     * `[12.4]`: which of its variant's subscription plans a line is sold on,
     * re-pricing it at that plan's first payment -- or, with
     * {@see VariantPlans::ONE_TIME}, buying it once at that price instead,
     * where the channel sells the variant both ways. A plan the line's variant
     * is not sold on is refused rather than replaced by the default, for the
     * reason a foreign variant is (`[12.9]`): the order would name a plan the
     * buyer was never shown.
     */
    public function chooseSubscription(Cart $cart, string $slug, string $planId): CartOutcome
    {
        $line = $cart->line($slug);
        $product = $this->catalog->product($slug);
        if ($line === null || $product === null) {
            return CartOutcome::rejected(self::UNKNOWN_PRODUCT);
        }

        if (!VariantPlans::offers(self::pricedVariant($product, $line->variantId), $planId)) {
            return CartOutcome::rejected(self::UNKNOWN_SUBSCRIPTION);
        }

        $line->planId = $planId;
        $line->unitPriceCents = self::priceFor($product, $line->variantId, $planId);

        return CartOutcome::accepted();
    }

    /**
     * Moves every line whose stored choice the catalog no longer offers onto
     * what it now resolves to, re-priced, and returns their names. That is a
     * plan a re-sync retired, or buying once where the channel stopped
     * selling the variant that way.
     *
     * Left alone, such a line is ordered on whatever
     * {@see VariantPlans::chosen()} falls back to -- the default plan --
     * while it still carries the price of the choice that went away, so the
     * order would name one thing and charge for another. A line whose choice
     * still stands is not touched, so a price it was given on purpose, an
     * accepted order bump's, survives. So is a line whose variant is not known
     * yet, or no longer exists: it has no choice to re-resolve.
     *
     * @return list<string>
     */
    public function refreshChoices(Cart $cart): array
    {
        $changed = [];

        foreach ($cart->lines() as $line) {
            if ($line->isChild() || $line->planId === null) {
                continue;
            }

            $product = $this->catalog->product($line->slug);
            if ($product === null || ($line->variantId !== null && self::variant($product, $line->variantId) === null)) {
                continue;
            }

            $variant = self::pricedVariant($product, $line->variantId);
            if ($variant === null || VariantPlans::stillOffered($variant, $line->planId)) {
                continue;
            }

            $line->planId = self::planFor($product, $line->variantId, $line->planId);
            $line->unitPriceCents = self::priceFor($product, $line->variantId, $line->planId);
            $changed[] = $line->name;
        }

        return $changed;
    }

    /**
     * `[13.6]`, `[13.7]`: the gate is re-run against the freshly submitted
     * territory across every line, not just against whatever was known when
     * each was added. A block leaves the cart completely intact and names the
     * products — the buyer decides what to drop, not the storefront.
     *
     * Each line is also checked for an unattachable descendant (`[7.20]`),
     * not merely its own `geo_blocks`: a shared child cascaded away when its
     * first parent departed leaves a surviving parent that still requires
     * it, and that requirement is invisible to a check that only looks at
     * lines presently in the cart — which is exactly the gap that let a
     * later `setQuantity()` or `remove()` silently restore a line this
     * territory cannot ship.
     */
    public function applyTerritory(Cart $cart, string $territory): CartOutcome
    {
        $blocked = [];
        foreach ($cart->lines() as $line) {
            $product = $this->catalog->product($line->slug);
            if ($product === null) {
                continue;
            }

            $blockedHere = self::blocksTerritory($product, $territory)
                || $this->unattachableDescendant($line->slug, $territory) !== null;

            if ($blockedHere) {
                $blocked[] = $line->name;
            }
        }

        if ($blocked !== []) {
            return CartOutcome::rejected(sprintf(self::TERRITORY_BLOCKED, implode(', ', $blocked)));
        }

        $cart->shippingTerritory = $territory;

        return CartOutcome::accepted();
    }

    /**
     * Re-establishes the invariant that a child line exists exactly while some
     * surviving line still requires it.
     *
     * A child records one parent, but two products may legitimately require the
     * same lab test or the same supply ([7.7]), so removing the parent that
     * happened to attach it first would otherwise take a line the surviving
     * parent still needs — a required supply dropping in silence, which is the
     * failure [7.20] exists to prevent. Re-running the attachment over every
     * surviving top-level line restores it and re-parents it to a requirer that
     * is actually still in the cart.
     */
    private function reattachRequiredChildren(Cart $cart): void
    {
        foreach ($cart->lines() as $line) {
            if (!$line->isChild()) {
                $this->attachChildren($cart, $line->slug);
            }
        }
    }

    /**
     * Adds every mandatory bundle and free attachment declared on $slug, and
     * recurses into theirs (`[7.5]`, `[7.6]`). An item already in the cart is
     * left alone, so two parents needing the same lab test produce one line
     * (`[7.7]`); the visited set is what stops a catalog that references
     * itself from recursing forever.
     *
     * @param array<string, bool> $visited
     */
    private function attachChildren(Cart $cart, string $parentSlug, array $visited = []): void
    {
        if (isset($visited[$parentSlug])) {
            return;
        }
        $visited[$parentSlug] = true;

        $parent = $this->catalog->product($parentSlug);
        if ($parent === null) {
            return;
        }

        foreach (self::childSlugs($parent) as $childSlug) {
            $child = $this->catalog->product($childSlug);
            if ($child === null) {
                continue;
            }

            if (!$cart->has($childSlug)) {
                $line = self::newLine($child, $parentSlug);
                $line->unitPriceCents = self::priceFor($child, null);
                $cart->put($line);
            }

            $this->attachChildren($cart, $childSlug, $visited);
        }
    }

    /**
     * The first bundle or attachment beneath $slug that cannot be added —
     * missing from the catalog, or blocked in this territory. `[7.20]`.
     *
     * @param array<string, bool> $visited
     */
    private function unattachableDescendant(string $slug, ?string $territory, array $visited = []): ?string
    {
        if (isset($visited[$slug])) {
            return null;
        }
        $visited[$slug] = true;

        $product = $this->catalog->product($slug);
        if ($product === null) {
            return null;
        }

        foreach (self::childSlugs($product) as $childSlug) {
            $child = $this->catalog->product($childSlug);
            if ($child === null || self::blocksTerritory($child, $territory)) {
                return $childSlug;
            }

            $deeper = $this->unattachableDescendant($childSlug, $territory, $visited);
            if ($deeper !== null) {
                return $deeper;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $product
     *
     * @return list<string>
     */
    private static function childSlugs(array $product): array
    {
        $slugs = [];
        foreach (['bundles', 'attachments'] as $key) {
            foreach ((array) ($product[$key] ?? []) as $slug) {
                if (is_string($slug) && $slug !== '') {
                    $slugs[] = $slug;
                }
            }
        }

        return $slugs;
    }

    /** @param array<string, mixed> $product */
    private static function newLine(array $product, ?string $parentSlug): CartLine
    {
        return new CartLine(
            slug: (string) $product['slug'],
            name: (string) ($product['name'] ?? $product['slug']),
            kind: (string) ($product['kind'] ?? 'otc'),
            emrProductId: isset($product['emr_product_id']) && is_scalar($product['emr_product_id'])
                ? (string) $product['emr_product_id']
                : null,
            parentSlug: $parentSlug,
        );
    }

    /**
     * `[7.4]` with `[7.14a]` on top: a `free-addon` is always zero, an `rx`
     * with no plan chosen yet is zero because its price is not knowable until
     * the variant is (`[12.4]`), and everything else takes the chosen
     * variant's price or the first variant's -- or, for a variant sold on a
     * subscription plan the buyer chose over its default, that plan's first
     * payment.
     *
     * @param array<string, mixed> $product
     */
    private static function priceFor(array $product, ?string $variantId, ?string $planId = null): int
    {
        if (($product['kind'] ?? null) === 'free-addon') {
            return 0;
        }

        if ($variantId !== null) {
            $variant = self::variant($product, $variantId);
            if ($variant !== null) {
                return self::planPrice($variant, $planId) ?? (int) ($variant['price_cents'] ?? 0);
            }
        }

        if (($product['kind'] ?? null) === 'rx') {
            return 0;
        }

        $variants = self::variants($product);
        $planned = isset($variants[0]) ? self::planPrice($variants[0], $planId) : null;

        return $planned ?? (int) ($variants[0]['price_cents'] ?? $product['price_cents'] ?? 0);
    }

    /**
     * The first payment of the plan the buyer chose for this variant, or null
     * when the variant's own price stands: it is sold one-off, or on its
     * default plan, whose first payment `theme:sync` already wrote into
     * `price_cents` -- where a deployment's override of that price must keep
     * winning, as it did before a plan could be chosen.
     *
     * Bought once by the buyer's choice, on a variant also sold on plans, is
     * neither: `price_cents` holds the default plan's first payment there, so
     * the price buying once costs has to be asked for.
     *
     * @param array<string, mixed> $variant
     */
    private static function planPrice(array $variant, ?string $planId): ?int
    {
        $plan = VariantPlans::chosen($variant, $planId);
        $default = VariantPlans::of($variant)[0] ?? null;

        if ($plan === null && $default !== null) {
            return VariantPlans::oneTimePriceCents($variant);
        }

        if ($plan === null || $plan['id'] === ($default['id'] ?? null) || !is_int($plan['first_payment_cents'] ?? null)) {
            return null;
        }

        return $plan['first_payment_cents'];
    }

    /**
     * The plan a line is on once its variant is known: the one it is already
     * on while that variant is still sold on it, otherwise the variant's
     * default; bought once while the buyer chose that and the variant still
     * offers it; null for a variant sold one-off only, and for an Rx line
     * whose variant is not chosen yet, which has no plan until it has a
     * variant (`[12.9]`).
     *
     * @param array<string, mixed> $product
     */
    private static function planFor(array $product, ?string $variantId, ?string $planId): ?string
    {
        return VariantPlans::choice(self::pricedVariant($product, $variantId), $planId);
    }

    /**
     * The variant a line is priced on, by {@see self::priceFor()}'s rule: the
     * chosen one, or the first for anything but an Rx line, whose variant has
     * to be chosen.
     *
     * @param array<string, mixed> $product
     *
     * @return array<string, mixed>|null
     */
    private static function pricedVariant(array $product, ?string $variantId): ?array
    {
        $variant = $variantId !== null ? self::variant($product, $variantId) : null;
        if ($variant !== null || ($product['kind'] ?? null) === 'rx') {
            return $variant;
        }

        return self::variants($product)[0] ?? null;
    }

    /**
     * @param array<string, mixed> $product
     *
     * @return array<string, mixed>|null
     */
    private static function variant(array $product, string $variantId): ?array
    {
        foreach (self::variants($product) as $variant) {
            if ((string) ($variant['id'] ?? '') === $variantId) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $product
     *
     * @return list<array<string, mixed>>
     */
    private static function variants(array $product): array
    {
        $variants = is_array($product['variants'] ?? null) ? $product['variants'] : [];

        return array_values(array_filter($variants, 'is_array'));
    }

    /**
     * A prescription line's quantity is always one; everything else is
     * capped by the catalog's own `max_buy_qty` when it declares one, and by
     * {@see self::DEFAULT_MAX_QUANTITY} when it does not, because `[7.16]`
     * requires a ceiling and an uncapped quantity field is an invitation.
     *
     * @param array<string, mixed> $product
     */
    private static function clampQuantity(array $product, int $quantity): int
    {
        if (($product['kind'] ?? null) === 'rx') {
            return 1;
        }

        $max = isset($product['max_buy_qty']) && is_numeric($product['max_buy_qty'])
            ? max(1, (int) $product['max_buy_qty'])
            : self::DEFAULT_MAX_QUANTITY;

        return max(1, min($quantity, $max));
    }

    /** @param array<string, mixed> $product */
    private static function blocksTerritory(array $product, ?string $territory): bool
    {
        if ($territory === null || $territory === '') {
            return false;
        }

        foreach ((array) ($product['geo_blocks'] ?? []) as $blocked) {
            if (is_string($blocked) && strcasecmp($blocked, $territory) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ceiling for a product whose catalog entry declares no `max_buy_qty`.
     * Deliberately low: this is an accessory stepper in a mini-cart, not a
     * wholesale channel, and there is no stock concept behind it (`[7.15]`).
     */
    public const int DEFAULT_MAX_QUANTITY = 10;
}
