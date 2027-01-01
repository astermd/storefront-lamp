<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Payment;

use AsterMD\Storefront\Payment\AdapterCapabilities;
use AsterMD\Storefront\Payment\CaptureOutcome;
use AsterMD\Storefront\Payment\CaptureRequest;
use AsterMD\Storefront\Payment\OrderEnvelope;
use AsterMD\Storefront\Payment\OrderSearch;
use AsterMD\Storefront\Payment\OrderSearchResult;
use AsterMD\Storefront\Payment\PaymentAdapter;
use AsterMD\Storefront\Payment\PaymentCredential;
use AsterMD\Storefront\Payment\PlacementOutcome;
use AsterMD\Storefront\Payment\PromotionQuote;
use AsterMD\Storefront\Payment\SettlementMode;

/**
 * The shipped adapter with two of its declarations overridden.
 *
 * A decorator rather than a hand-written fake because the point of the cases
 * that use it is that the *storefront* adapts to what an adapter declares
 * (`[14.4]`, `[15.14]`) — so the placement behind the declaration has to stay
 * the real one, or the test would be proving something about a stub.
 *
 * `$supportsAuthorizeCapture` is nullable where the other two are not, because
 * inheriting is its common case: almost every test wants the shipped adapter's
 * own answer, and only the cases about a provider that cannot hold funds set
 * it. A non-nullable bool would have made every existing construction site
 * state an opinion it does not have.
 *
 * `$quote`, when given, is the answer to every promotion quote: the way a case
 * states a provider's refusal without a provider whose wire format can say it.
 *
 * `$namesLinesByEmrIds`, when given, stands the inner adapter in for one that
 * names a line by the EMR's own ids and prices it at runtime, as Stripe and
 * NMI do, rather than by a provider mapping in the catalog.
 */
final class RedeclaredAdapter implements PaymentAdapter
{
    public function __construct(
        private readonly PaymentAdapter $inner,
        private readonly ?string $credentialStrategy,
        private readonly bool $supportsPromotions,
        private readonly ?bool $supportsAuthorizeCapture = null,
        private readonly ?PromotionQuote $quote = null,
        private readonly ?bool $namesLinesByEmrIds = null,
    ) {
    }

    public function capabilities(): AdapterCapabilities
    {
        $inner = $this->inner->capabilities();

        return new AdapterCapabilities(
            providerCategory: $inner->providerCategory,
            supportsPromotions: $this->supportsPromotions,
            discountScope: $inner->discountScope,
            credentialStrategy: $this->credentialStrategy ?? $inner->credentialStrategy,
            collectionSurface: $inner->collectionSurface,
            requiredConfigKeys: $inner->requiredConfigKeys,
            routingHintKeys: $inner->routingHintKeys,
            pciPosture: $inner->pciPosture,
            supportsRefund: $inner->supportsRefund,
            supportsRecurring: $inner->supportsRecurring,
            supportsOrderSearch: $inner->supportsOrderSearch,
            supportsAuthorizeCapture: $this->supportsAuthorizeCapture ?? $inner->supportsAuthorizeCapture,
            requotesPromotionAtPayment: $inner->requotesPromotionAtPayment,
            namesLinesByEmrIds: $this->namesLinesByEmrIds ?? $inner->namesLinesByEmrIds,
        );
    }

    public function place(OrderEnvelope $order, PaymentCredential $credential): PlacementOutcome
    {
        return $this->inner->place($order, $credential);
    }

    public function settlementFor(OrderEnvelope $order): SettlementMode
    {
        return $this->inner->settlementFor($order);
    }

    public function resume(string $reference): PlacementOutcome
    {
        return $this->inner->resume($reference);
    }

    public function quotePromotion(OrderEnvelope $order, string $code): PromotionQuote
    {
        return $this->quote ?? $this->inner->quotePromotion($order, $code);
    }

    public function searchOrders(OrderSearch $search): OrderSearchResult
    {
        return $this->inner->searchOrders($search);
    }

    public function capture(CaptureRequest $request): CaptureOutcome
    {
        return $this->inner->capture($request);
    }

    /** @return array{ok: bool, detail: string} */
    public function ping(): array
    {
        return $this->inner->ping();
    }
}
