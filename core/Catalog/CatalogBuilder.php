<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Catalog;

use AsterMD\Storefront\Payment\SettlementMode;

/**
 * Pure transform: the `data` subtree of an EMR Channel Details response ->
 * the generated catalog every later step of the pipeline (rendering, provider
 * resolution, validation) consumes. No I/O, no SDK types — `build()` is a
 * deterministic function of its input, which makes the whole class
 * exhaustively unit-testable against the fixture without any test doubles.
 *
 * A static method is used (rather than an instance) because the class holds
 * no state between calls — every rule below reads only its arguments.
 *
 * Bracketed numbers ([2.10], [2.12]-[2.15], [2.18], ...) are behaviour-rule
 * ids, resolved in `docs/SPEC-REFERENCE.md` under "2. Configuration and the
 * catalog model". Every rule below implements one of them.
 */
final class CatalogBuilder
{
    public const string PLACEHOLDER_IMAGE = '/assets/img/product-placeholder.svg';

    private const string PRICE_UNIT = '/ month';

    /**
     * @param array<string, mixed> $channelData the `data` subtree of a Channel Details response
     * @param list<array<string, mixed>> $plans the channel's sellable subscription plans, each
     *                                          naming the product and variant it sells
     *                                          ({@see SubscriptionPlans}); empty for none
     * @return array{
     *     channel: array{id: mixed, name: mixed, currency: string},
     *     products: array<string, array<string, mixed>>,
     * }
     */
    public static function build(array $channelData, string $currency = 'USD', array $plans = []): array
    {
        $planIndex = self::planIndex($plans);

        /** @var array<string, array<string, mixed>> $products keyed by slug, in first-seen order */
        $products = [];

        /** @var array<string, true> $seen EMR ids of top-level products already considered */
        $seen = [];

        foreach ($channelData['products'] ?? [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $product = is_array($entry['product'] ?? null) ? $entry['product'] : [];
            if (isset($product['_id'])) {
                $seen[(string) $product['_id']] = true;
            }
            self::addEntry($products, $entry, $planIndex, planOnly: false);
        }

        // Rule 12 [plan-only products]: a channel can sell a product through
        // a subscription plan without listing it under `products` — the
        // Channel Details response then carries it only on the plan's row
        // (`subscriptions[].product`, same shape as `products[].product`).
        // Such a product is built from that row, once however many plans sell
        // it, and only when at least one of those plans parsed into
        // `$planIndex`: that keeps it off a channel whose provider takes no
        // plans (the sync passes no plans there) and off a plan the storefront
        // cannot price. A product the channel also lists is built from
        // `products` above and skipped here.
        foreach ($channelData['subscriptions'] ?? [] as $row) {
            $product = is_array($row) && is_array($row['product'] ?? null) ? $row['product'] : null;
            if ($product === null || !isset($product['_id'])) {
                continue;
            }
            $productId = (string) $product['_id'];
            if (isset($seen[$productId]) || !self::hasPlanFor($planIndex, $productId)) {
                continue;
            }
            $seen[$productId] = true;
            self::addEntry($products, $row, $planIndex, planOnly: true);
        }

        return [
            'channel' => [
                'id' => $channelData['_id'] ?? null,
                'name' => $channelData['name'] ?? null,
                'currency' => $currency,
            ],
            'products' => $products,
        ];
    }

    /**
     * Builds one top-level channel entry — a `products[]` entry, or a
     * `subscriptions[]` row for a plan-only product — into `$products`.
     *
     * A plan-only product keeps only the variants a plan sells: the channel
     * never offered its other variants for one-off sale, so emitting them at
     * their list price would sell something the channel does not. When no
     * variant is left, nothing is emitted.
     *
     * @param array<string, array<string, mixed>> $products
     * @param array<string, mixed> $entry
     * @param array<string, list<array{id: string, name: string, description: string, first_payment_cents: int, allow_coupons: bool, settlement: string}>> $planIndex
     */
    private static function addEntry(array &$products, array $entry, array $planIndex, bool $planOnly): void
    {
        $product = is_array($entry['product'] ?? null) ? $entry['product'] : [];

        // Rule 11 [visibility gate]: only channel products that are both
        // active (`status === 1`) and public are surfaced in the
        // generated catalog. Nested lab/add-on children are NOT
        // re-checked here — as long as their parent survives, they are
        // kept regardless of their own status/visibility fields.
        if (($product['status'] ?? null) !== 1 || ($product['visibility'] ?? null) !== 'Public') {
            return;
        }

        $mappings = is_array($entry['product_mappings'] ?? null) ? $entry['product_mappings'] : [];

        $variants = self::attachPlans(
            self::sellOneTime(self::buildVariants($product['variants'] ?? [], $product, $mappings), $entry, $product, $planOnly),
            (string) $product['_id'],
            $planIndex,
        );

        // A variant the channel sells neither once nor on a plan is not for
        // sale here at all. For a plan-only product that is every variant no
        // plan sells: the channel never offered the others, so emitting them
        // at their list price would sell something the channel does not.
        $variants = array_values(array_filter(
            $variants,
            static fn (array $variant): bool => isset($variant['plan']) || isset($variant['one_time']),
        ));
        if ($variants === []) {
            return;
        }

        // Rule 6 [2.12, 2.14]: every labtest entry becomes a standalone
        // `lab` product; the same nested `_id` referenced by more than
        // one parent is emitted once (checked via slug membership in
        // self::addNestedProduct), and every parent that references it
        // records its slug in `bundles`.
        $bundles = [];
        foreach ($product['labtest'] ?? [] as $lab) {
            if (is_array($lab)) {
                $bundles[] = self::addNestedProduct($products, $lab, 'lab');
            }
        }

        // Rule 7 [2.13]: every add_ons entry becomes a standalone
        // product, recorded in the parent's `attachments`. It is a
        // `free-addon` unless the channel prices it, in which case it is
        // a `priced-addon` (see addNestedProduct).
        $attachments = [];
        foreach ($entry['add_ons'] ?? [] as $addOn) {
            if (is_array($addOn)) {
                $attachments[] = self::addNestedProduct($products, $addOn, 'free-addon');
            }
        }

        $slug = self::makeSlug((string) $product['_id'], (string) $product['name']);

        // Unlike addNestedProduct's intentional dedupe (rule 6/7, same
        // shared lab/add-on referenced by multiple parents -> one
        // product), two DIFFERENT top-level EMR products colliding on
        // the same slug is a data-integrity problem, not a legitimate
        // dedupe: silently overwriting one with the other is catalog
        // data loss. Fail loudly, naming both colliding EMR product ids,
        // so the operator can re-key via overrides at sync time.
        if (isset($products[$slug])) {
            throw new \RuntimeException(sprintf(
                'CatalogBuilder: slug collision "%s" between EMR product ids "%s" and "%s"',
                $slug,
                (string) $products[$slug]['emr_product_id'],
                (string) $product['_id'],
            ));
        }

        $products[$slug] = [
            'slug' => $slug,
            'name' => $product['name'],
            'subtitle' => null,
            // Rule 2: EMR `type` of `prescription` -> `rx`; every other
            // type (`standard`, etc.) -> `otc`.
            'kind' => self::kindOf($product['type'] ?? null),
            'categories' => self::namesOf($product['categories'] ?? []),
            'condition_treated' => self::namesOf($product['condition_treated'] ?? []),
            'description' => $product['description_long'] ?? $product['description_short'] ?? '',
            // Product-level price mirrors the first variant's price.
            'price_cents' => $variants[0]['price_cents'] ?? 0,
            'price_unit' => self::PRICE_UNIT,
            'image' => self::PLACEHOLDER_IMAGE,
            'gallery' => [self::PLACEHOLDER_IMAGE],
            'badges' => [],
            'emr_product_id' => $product['_id'],
            'remote_image' => $product['image'] ?? null,
            // Rule 8: first teleform's id, or null when none configured.
            'teleform_id' => $product['teleforms'][0]['_id'] ?? null,
            'max_buy_qty' => $product['max_buy_qty'] ?? null,
            'min_buy_qty' => $product['min_buy_qty'] ?? null,
            'restrict_multiple' => (bool) ($product['restrict_multiple'] ?? false),
            'variants' => $variants,
            'bundles' => $bundles,
            'attachments' => $attachments,
        ];
    }

    /**
     * Builds a nested labtest/add_ons entry into a standalone product and
     * registers it in the shared `$products` map, deduping by slug (which is
     * a deterministic function of the source `_id` + name, so the same
     * entity referenced twice always maps to the same slug) [2.14]. A nested
     * entry carries its own `product_mappings`, independent of its parent's:
     * an add-on is a separate line item at the provider, so it resolves
     * against its own mappings and never inherits the parent's offer. An
     * entry without the key gets `provider: null` on every variant, and
     * validation reports the gap ([2.18]).
     *
     * @param array<string, array<string, mixed>> $products
     * @param array<string, mixed> $item
     */
    private static function addNestedProduct(array &$products, array $item, string $kind): string
    {
        $slug = self::makeSlug((string) $item['_id'], (string) $item['name']);

        if (isset($products[$slug])) {
            return $slug;
        }

        $mappings = is_array($item['product_mappings'] ?? null) ? $item['product_mappings'] : [];
        $variants = self::buildVariants($item['variants'] ?? [], $item, $mappings);

        // An add-on the channel gives a price is sold at that price, attached
        // to its parent like a free one: `free-addon` is the kind the cart
        // forces to zero, so a priced add-on must not carry it. Labs keep
        // their kind whatever they cost.
        if ($kind === 'free-addon' && ($variants[0]['price_cents'] ?? 0) > 0) {
            $kind = 'priced-addon';
        }

        $products[$slug] = [
            'slug' => $slug,
            'name' => $item['name'],
            'subtitle' => null,
            'kind' => $kind,
            'categories' => self::namesOf($item['categories'] ?? []),
            'condition_treated' => self::namesOf($item['condition_treated'] ?? []),
            'description' => $item['description_long'] ?? $item['description_short'] ?? '',
            'price_cents' => $variants[0]['price_cents'] ?? 0,
            'price_unit' => self::PRICE_UNIT,
            'image' => self::PLACEHOLDER_IMAGE,
            'gallery' => [self::PLACEHOLDER_IMAGE],
            'badges' => [],
            'emr_product_id' => $item['_id'],
            'remote_image' => $item['image'] ?? null,
            'teleform_id' => $item['teleforms'][0]['_id'] ?? null,
            'max_buy_qty' => $item['max_buy_qty'] ?? null,
            'min_buy_qty' => $item['min_buy_qty'] ?? null,
            'restrict_multiple' => (bool) ($item['restrict_multiple'] ?? false),
            'variants' => $variants,
            'bundles' => [],
            'attachments' => [],
        ];

        return $slug;
    }

    /**
     * Rule 4 [2.15]: a product/lab/add-on with an empty `variants` list
     * sells as a single SKU; synthesize one variant from the product's own
     * id/name/price so downstream code always sees a uniform, non-empty
     * variants list. A synthesized variant's id equals the product id,
     * which is exactly what the EMR emits as `variant_id` in
     * `product_mappings` for single-SKU products (rule 5).
     *
     * @param array<int, mixed> $variants
     * @param array<string, mixed> $product
     * @param array<int, array<string, mixed>> $mappings
     * @return list<array{id: string, name: mixed, price_cents: int, provider: array{offer_id: string, product_id: string}|null, one_time: array{price_cents: int}}>
     */
    private static function buildVariants(array $variants, array $product, array $mappings): array
    {
        if ($variants === []) {
            $id = (string) ($product['_id'] ?? $product['product_id'] ?? '');

            $cents = self::toCents(self::defaultDollarPrice($product));

            return [[
                'id' => $id,
                'name' => $product['name'] ?? '',
                'price_cents' => $cents,
                'provider' => self::providerFor($id, $mappings),
                'one_time' => ['price_cents' => $cents],
            ]];
        }

        $out = [];
        foreach ($variants as $variant) {
            if (!is_array($variant)) {
                continue;
            }

            $id = (string) $variant['_id'];
            $cents = self::toCents(isset($variant['default_price']) ? (float) $variant['default_price'] : null);
            $out[] = [
                'id' => $id,
                // Rule 3: `default_price` is decimal dollars in the EMR;
                // `price_cents = (int) round($dollars * 100)`.
                'name' => $variant['name'] ?? '',
                'price_cents' => $cents,
                'provider' => self::providerFor($id, $mappings),
                'one_time' => ['price_cents' => $cents],
            ];
        }

        return $out;
    }

    /**
     * Rule 13 [one-time sale]: which variants the channel sells once.
     *
     * {@see self::buildVariants()} marks every variant as sold once at its
     * own price, which is true of a lab or add-on and of a product the
     * channel lists. This takes the mark back where it is not true. A
     * plan-only product was never assigned to the channel as a product, so
     * none of its variants is sold once. A listed product is sold once in
     * exactly the variants its `variant_ids` names. An empty or absent list
     * means all of them: that is what a single-SKU product's row carries, and
     * what every row meant before the storefront read the field. A product
     * with no variants of its own has the one synthesized from it, which its
     * row always sells.
     *
     * Channel Details already narrows a listed row's variants to its
     * `variant_ids`, so for the EMR's own payload the list only confirms
     * what is there; it is read anyway so that a payload that does not
     * narrow them cannot sell a dose the channel never assigned.
     *
     * @param list<array<string, mixed>> $variants
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $product
     * @return list<array<string, mixed>>
     */
    private static function sellOneTime(array $variants, array $entry, array $product, bool $planOnly): array
    {
        $listed = [];
        foreach (is_array($entry['variant_ids'] ?? null) ? $entry['variant_ids'] : [] as $id) {
            if (is_scalar($id) || $id instanceof \Stringable) {
                $listed[(string) $id] = true;
            }
        }

        $restricted = $planOnly || ($listed !== [] && ($product['variants'] ?? []) !== []);
        if (!$restricted) {
            return $variants;
        }

        foreach ($variants as $i => $variant) {
            if ($planOnly || !isset($listed[(string) $variant['id']])) {
                unset($variants[$i]['one_time']);
            }
        }

        return $variants;
    }

    /**
     * The EMR's sellable subscription plans, keyed by the product and variant
     * each one sells, every plan for a variant kept and ordered by plan id.
     *
     * The EMR lets several plans sell one variant -- a monthly and a
     * three-month plan of the same dose -- and the checkout offers each of
     * them, so none is dropped here. Ordering by id makes a re-sync of the
     * same plans write the same catalog, and makes the lowest id the default
     * the variant is priced on until the buyer picks another. A row missing
     * any identifier, or whose first payment is not a non-negative integer, is
     * skipped rather than repaired: a plan the storefront cannot price is one
     * it must not sell.
     *
     * @param list<array<string, mixed>> $plans as the EMR lists them
     * @return array<string, list<array{id: string, name: string, description: string, first_payment_cents: int, allow_coupons: bool, settlement: string}>>
     */
    private static function planIndex(array $plans): array
    {
        $index = [];

        foreach ($plans as $plan) {
            if (!is_array($plan)) {
                continue;
            }

            $id = $plan['plan_id'] ?? null;
            $productId = $plan['product_id'] ?? null;
            $variantId = $plan['variant_id'] ?? null;
            $firstPayment = $plan['first_payment_cents'] ?? null;

            if (!is_string($id) || $id === '' || !is_string($productId) || !is_string($variantId)
                || !is_int($firstPayment) || $firstPayment < 0) {
                continue;
            }

            $name = $plan['display_name'] ?? $plan['name'] ?? '';
            $description = $plan['description'] ?? '';
            $index[$productId . '|' . $variantId][$id] = [
                'id' => $id,
                'name' => is_string($name) ? $name : '',
                'description' => is_string($description) ? $description : '',
                'first_payment_cents' => $firstPayment,
                'allow_coupons' => ($plan['allow_coupons'] ?? true) !== false,
                // The EMR's own default when the plan says nothing is to take
                // the money, so an unreadable mode is that and not a hold.
                'settlement' => (SettlementMode::parse($plan['settlement'] ?? null) ?? SettlementMode::Capture)->value,
            ];
        }

        foreach ($index as $key => $byId) {
            ksort($byId, SORT_STRING);
            $index[$key] = array_values($byId);
        }

        return $index;
    }

    /**
     * Whether any parsed plan sells a variant of `$productId` — the gate for
     * building a plan-only product (Rule 12).
     *
     * @param array<string, list<array<string, mixed>>> $planIndex keyed `product_id|variant_id`
     */
    private static function hasPlanFor(array $planIndex, string $productId): bool
    {
        foreach (array_keys($planIndex) as $key) {
            if (str_starts_with((string) $key, $productId . '|')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Puts each variant the EMR sells on plans onto them.
     *
     * `plans` is every plan that sells the variant, and `plan` is the first of
     * them: the default, and the one that says the variant is sold on a plan
     * at all. A variant on a plan is sold at the plan's first payment, which
     * is what the EMR's own checkout charges for it and what the buyer must be
     * shown, so `price_cents` becomes the default's first payment and the
     * variant's own price is kept beside it as `list_price_cents`. Done here,
     * once, rather than at each place a price is read, so the product page,
     * the cart and the charge cannot disagree. A buyer who picks another of
     * the plans at checkout is priced on that one instead
     * ({@see \AsterMD\Storefront\Domain\VariantPlans}). The subscription stays
     * the default even where the channel also sells the variant once: that
     * is offered beside the plans at checkout, at the price its `one_time`
     * node keeps, and `price_cents` is left as the plan's. A deployment that
     * sells the variant one-off only sets `plan` to null and `price_cents`
     * back in the override layer; `plans` is never read without `plan`.
     *
     * @param list<array<string, mixed>> $variants
     * @param array<string, list<array{id: string, name: string, description: string, first_payment_cents: int, allow_coupons: bool, settlement: string}>> $planIndex
     * @return list<array<string, mixed>>
     */
    private static function attachPlans(array $variants, string $productId, array $planIndex): array
    {
        if ($planIndex === []) {
            return $variants;
        }

        foreach ($variants as $i => $variant) {
            $plans = $planIndex[$productId . '|' . (string) $variant['id']] ?? [];
            if ($plans === []) {
                continue;
            }

            $variants[$i]['list_price_cents'] = $variant['price_cents'];
            $variants[$i]['price_cents'] = $plans[0]['first_payment_cents'];
            $variants[$i]['plan'] = $plans[0];
            $variants[$i]['plans'] = $plans;
        }

        return $variants;
    }

    /**
     * Rule 5: find the first `product_mappings[]` entry whose `variant_id`
     * matches this variant's id and attach its offer/product identifiers.
     * "First" matters because the fixture can carry more than one mapping
     * per variant_id across different payment processors (e.g. a vrio entry
     * and a checkout_champ entry for the same variant) — the earliest one
     * in array order wins. No match -> `null`; validation reports the gap
     * later ([2.18]).
     *
     * @param array<int, array<string, mixed>> $mappings
     * @return array{offer_id: string, product_id: string}|null
     */
    private static function providerFor(string $variantId, array $mappings): ?array
    {
        foreach ($mappings as $mapping) {
            if (is_array($mapping) && (string) ($mapping['variant_id'] ?? '') === $variantId) {
                return [
                    'offer_id' => (string) $mapping['mapping']['offer_id'],
                    'product_id' => (string) $mapping['mapping']['product_id'],
                ];
            }
        }

        return null;
    }

    /**
     * Best-effort decimal-dollar price for a product/lab/add-on that has no
     * explicit variants (rule 4, [2.15]): prefer `single[0].default_price`
     * (standard/add_on shape), fall back to a top-level `price` field (the
     * labtest shape), else null (rendered as 0 cents by
     * {@see self::toCents()} — surfaced here in the PHPDoc since this is
     * pure code with no logging channel).
     *
     * @param array<string, mixed> $item
     */
    private static function defaultDollarPrice(array $item): ?float
    {
        if (isset($item['single'][0]['default_price'])) {
            return (float) $item['single'][0]['default_price'];
        }

        if (isset($item['price'])) {
            return (float) $item['price'];
        }

        return null;
    }

    /** Rule 3: decimal dollars -> integer cents. Missing price -> 0 cents. */
    private static function toCents(?float $dollars): int
    {
        return (int) round(($dollars ?? 0.0) * 100);
    }

    /** Rule 2: EMR `prescription` type -> `rx`; everything else -> `otc`. */
    private static function kindOf(mixed $type): string
    {
        return $type === 'prescription' ? 'rx' : 'otc';
    }

    /**
     * Rule 9: `categories`/`condition_treated` are lists of `{_id, name}`
     * objects in the standard shape, but the add_ons fixture shape stores
     * `condition_treated` as bare id strings with no `name` — those entries
     * are silently skipped rather than raising, since there is no name to
     * surface.
     *
     * @param array<int, mixed> $items
     * @return array<int, string>
     */
    private static function namesOf(array $items): array
    {
        $names = [];
        foreach ($items as $item) {
            if (is_array($item) && isset($item['name'])) {
                $names[] = (string) $item['name'];
            }
        }

        return $names;
    }

    /**
     * Rule 1 [2.10]: slug = first 6 chars of the EMR `_id` + '-' + slugified
     * name. Deterministic and collision-free for same-name products because
     * the id prefix disambiguates them.
     */
    private static function makeSlug(string $id, string $name): string
    {
        return substr($id, 0, 6) . '-' . self::slugify($name);
    }

    /** Lowercase; any run of non-alphanumeric characters collapses to a single '-'; trim leading/trailing '-'. */
    private static function slugify(string $name): string
    {
        $slug = strtolower($name);
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', $slug);

        return trim($slug, '-');
    }
}
