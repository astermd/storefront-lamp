<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment;

/**
 * What an adapter says it can do, so the storefront adapts its UI rather than
 * discovering a missing capability at runtime (`[14.4]`).
 *
 * `$discountScope` is a declared property, not a fixed rule (`[14.6a]`):
 * attaching the code to the first line only is right for providers whose
 * discounts are per line item and wrong for providers whose discount is an
 * order-level object.
 *
 * `$collectionSurface` travels with `$credentialStrategy` because they are one
 * decision, not two (`[15.4b]`): tokenization only reduces PCI scope when the
 * card is collected in a surface the storefront does not control, so an
 * adapter declaring `tokenization` must also declare where its fields live.
 *
 * `$requiredConfigKeys` is what `config:validate` checks before a deployment
 * goes live, and `$pciPosture` is what it reports to the operator (`[15.15]`).
 *
 * `$requiredDeploymentKeys` is the same check one layer out: keys under
 * `payment.*` that this adapter needs and the EMR channel cannot supply, so a
 * deployment sets them by hand. Declared rather than hardcoded in the validator
 * because what is mandatory is a property of the provider -- the shipping
 * profile that one provider refuses every order without is a key the next one
 * has never heard of, and a validator that demanded both would fail every
 * deployment of each.
 *
 * `$supportsOrderSearch` is declared rather than assumed for the same reason
 * as the rest: `[21.9a]`'s reverse sweep has to be able to tell "this provider
 * cannot be asked what orders it holds" from "this provider was asked and
 * found nothing". Those look identical at the call site and mean opposite
 * things, and a deployment whose adapter cannot answer must produce no sweep
 * rather than a clean bill of health.
 *
 * `$supportsAuthorizeCapture` is the one capability whose absence must stop a
 * checkout rather than adapt a page. Everything else here degrades: a provider
 * with no promotions hides the promo control, a provider with no order search
 * produces no sweep. An adapter handed an authorize envelope it cannot honour
 * has no degraded form -- charging instead is taking money the deployment
 * said to hold, and that is the failure this whole flag exists to make
 * impossible. It defaults to false so an adapter written before this existed
 * refuses rather than silently captures.
 *
 * `$clientConfig` is what a provider-hosted surface needs on the page to mount
 * its fields (`[15.4c]`) -- a publishable key, never a secret. It is rendered
 * into the checkout page verbatim, so an adapter puts nothing in it that a
 * visitor may not read.
 *
 * `$supportsClientAction` says whether a pending outcome can be finished on
 * the page (`[14.22]`): the provider's own script runs the challenge, and
 * {@see PaymentAdapter::resume()} reads back what happened. An adapter that
 * declares it false has its challenge stop the checkout instead, which is what
 * every adapter did before the round trip existed -- so it defaults to false.
 *
 * `$namesLinesByEmrIds` says the provider identifies a line by the EMR's own
 * product and variant ids (or plan) rather than by an offer and product id the
 * channel mapped for it. Stripe is one: its PaymentIntent is read back by the
 * EMR, so a variant with no `provider` mapping is still sold. A CRM cannot
 * place such a line at all, so it defaults to false.
 *
 * `$requotesPromotionAtPayment` says the provider is told the amount to take
 * rather than the discount code, so nothing after the buyer pays prices the
 * code again: the checkout quotes it once more as it submits and charges what
 * that quote says. A provider that applies the code itself when the order is
 * placed declares it false, because a second quote there would only cost a
 * provider call.
 */
final class AdapterCapabilities
{
    public const string SCOPE_LINE_ITEM = 'line-item';

    public const string SCOPE_ORDER_LEVEL = 'order-level';

    public const string STRATEGY_TOKENIZATION = 'tokenization';

    public const string STRATEGY_RAW_CARRY_FORWARD = 'raw-card-carry-forward';

    public const string STRATEGY_ORDER_REFERENCE = 'reference-order';

    public const string SURFACE_THEME_FIELDS = 'theme-fields';

    public const string SURFACE_PROVIDER_HOSTED = 'provider-hosted';

    /**
     * @param list<string> $requiredConfigKeys     keys that must exist in the synced channel's
     *                                              `payment_processor.config` for this adapter to run
     * @param list<string> $routingHintKeys         opaque provider-side ids passed through untouched (`[14.6c]`)
     * @param list<string> $requiredDeploymentKeys  keys under `payment.*` in `config/payment.php` that this adapter
     *                                              needs and the EMR cannot supply, so a deployment sets them by hand
     * @param array<string, string> $clientConfig   public values a provider-hosted surface needs on the page
     */
    public function __construct(
        public readonly string $providerCategory,
        public readonly bool $supportsPromotions,
        public readonly string $discountScope,
        public readonly string $credentialStrategy,
        public readonly string $collectionSurface,
        public readonly array $requiredConfigKeys,
        public readonly array $routingHintKeys,
        public readonly string $pciPosture,
        public readonly bool $supportsRefund = false,
        public readonly bool $supportsRecurring = false,
        public readonly bool $supportsOrderSearch = false,
        public readonly bool $supportsAuthorizeCapture = false,
        public readonly array $requiredDeploymentKeys = [],
        public readonly array $clientConfig = [],
        public readonly bool $supportsClientAction = false,
        public readonly bool $requotesPromotionAtPayment = false,
        public readonly bool $namesLinesByEmrIds = false,
    ) {
    }

    /** Whether the theme renders its own card fields, or hosts the provider's (`[15.4c]`). */
    public function rendersOwnCardFields(): bool
    {
        return $this->collectionSurface === self::SURFACE_THEME_FIELDS;
    }
}
