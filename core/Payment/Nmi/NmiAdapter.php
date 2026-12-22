<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment\Nmi;

use AsterMD\Storefront\Emr\CouponGateway;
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
use AsterMD\Storefront\Support\CardScrubber;
use AsterMD\Storefront\Support\OperatorLog;

/**
 * NMI, through `POST /payments/sale` or `/payments/auth`, confirmed in the
 * same call -- the third third-party provider wired into `[14.1]`'s boundary.
 *
 * **Everything after the call belongs to `sales`, and this adapter is built
 * to make that structural rather than a convention to remember.** `sales`
 * reads the transaction back from NMI itself at `/v1/sales/treatments/sync`,
 * captures a held payment when a doctor completes the case, charges the
 * vaulted card for each later prescription share, and voids or refunds a
 * declined case -- all tracked in its own ledger. An action this storefront
 * took on the same transaction afterwards would be invisible to that ledger,
 * so {@see self::capture()} refuses on the same terms
 * {@see \AsterMD\Storefront\Payment\Stripe\StripeAdapter::capture()} refuses a
 * Stripe hold, and nothing here calls NMI's own `/capture`, `/void` or
 * `/refund` at all.
 *
 * **The card is vaulted on every order, charge-now included**, because
 * `sales` charges each later prescription's share to the same saved
 * instrument once it is approved on its own -- the pre-auth lifecycle `sales`
 * described is identical whether the first call was a hold or a charge.
 *
 * **The vault id is minted here, not issued by NMI.** Unlike Stripe, which
 * assigns a customer id this adapter looks up by email, NMI's vault write
 * takes the id as an input ({@see NmiPayload::generateVaultId()}). A fresh
 * card mints one and carries it forward as the reusable credential's handle
 * alongside this transaction's own id (the `initial_transaction_id` every
 * later merchant-initiated charge on the order must cite); a credential that
 * already holds one reuses both unchanged.
 *
 * **A plan line makes the order a `cycle`**, settled the same way a straight
 * sale is -- {@see NmiPayload::settlementFor()} holds it exactly when a
 * one-time or prescription line in the same cart would be held, and never
 * otherwise, so a cart sold entirely on plans with no prescription line
 * charges at once. `sales` resolves the plan's own product and variant from
 * the `"plan:{plan_id}"` line {@see NmiPayload::lineItemsFor()} sends, and
 * takes renewals from there -- this adapter's own involvement ends at the
 * first charge or hold, same as a straight sale's.
 *
 * **The error envelope (`type`/`error_code`/`message`/`ref_id`) and the
 * `401`/`404` behaviour behind {@see self::ping()} are confirmed live against
 * the sandbox.** The success envelope (`TransactionResponse`, what
 * {@see NmiOutcome} reads off an actual `/payments/sale` or `/payments/auth`
 * call) is not -- this session confirmed the read side of the API, not a real
 * placement, so that shape is still stated-per-documentation rather than
 * sandbox-proven. See {@see NmiOutcome}'s docblock for what that means for
 * how a surprise there degrades.
 */
final class NmiAdapter implements PaymentAdapter
{
    /** NMI holds are settled by `sales`; capturing one here would race its ledger. */
    private const string SETTLED_BY_SALES = 'settled_by_sales';

    public function __construct(
        private readonly NmiCredentials $credentials,
        private readonly NmiApiFactory $apiFactory,
        private readonly OperatorLog $log,
        private readonly CouponGateway $coupons,
    ) {
    }

    public function capabilities(): AdapterCapabilities
    {
        return new AdapterCapabilities(
            providerCategory: 'nmi',
            supportsPromotions: $this->coupons->available(),
            discountScope: AdapterCapabilities::SCOPE_ORDER_LEVEL,
            credentialStrategy: AdapterCapabilities::STRATEGY_TOKENIZATION,
            collectionSurface: AdapterCapabilities::SURFACE_PROVIDER_HOSTED,
            requiredConfigKeys: ['private_api_key', 'public_key', 'api_endpoint'],
            routingHintKeys: [],
            pciPosture: 'Tokenized: the card is entered only in NMI-hosted fields on the checkout page and '
                . 'reaches this storefront as a one-time token, never as card data. Every order also vaults the '
                . 'card, including a charge-now one, because `sales` charges each later prescription share against '
                . 'the same saved instrument. The checkout page hosts those fields, so the page itself stays in '
                . 'scope; nothing on the server handles a card.',
            supportsOrderSearch: false,
            supportsAuthorizeCapture: true,
            clientConfig: [
                'public_key' => $this->credentials->publicKey,
            ],
            supportsClientAction: false,
            requotesPromotionAtPayment: true,
            namesLinesByEmrIds: true,
        );
    }

    public function place(OrderEnvelope $order, PaymentCredential $credential): PlacementOutcome
    {
        if ($order->chargeableLines() === []) {
            $this->log->error('payment.no_chargeable_lines', ['anchor' => $order->anchorSlug]);

            return PlacementOutcome::declined(null, NmiOutcome::GENERIC_DECLINE, 'no_chargeable_lines');
        }

        $existingVaultId = (string) ($credential->handle['customer_vault_id'] ?? '');
        $existingInitialTransactionId = (string) ($credential->handle['initial_transaction_id'] ?? '');

        $payment = NmiPayload::paymentFor($credential);
        if ($payment === []) {
            $this->log->error('payment.credential_unusable', ['kind' => $credential->kind, 'anchor' => $order->anchorSlug]);

            return PlacementOutcome::declined(null, NmiOutcome::GENERIC_DECLINE, 'credential_unusable');
        }

        // Refused before anything is sent: an order `sales` cannot map back
        // to its own products, or a plan line whose plan id is not an EMR
        // ObjectId, is a payment with no treatment behind it.
        $lineItems = NmiPayload::lineItemsFor($order);
        if ($lineItems === null) {
            $this->log->error('payment.line_unmapped', ['anchor' => $order->anchorSlug]);

            return PlacementOutcome::declined(null, NmiOutcome::GENERIC_DECLINE, 'line_unmapped');
        }

        $settlement = NmiPayload::settlementFor($order);
        if ($settlement !== $order->settlement) {
            $this->log->info('payment.settlement_charged_instead', [
                'anchor' => $order->anchorSlug,
                'reason' => $order->followOn ? 'follow_on_order' : 'no_prescription_line',
            ]);
        }

        $dropped = NmiPayload::droppedAttribution($order->attribution);
        if ($dropped !== []) {
            $this->log->info('payment.attribution_dropped', ['keys' => $dropped]);
        }

        $body = NmiPayload::forOrder($order, $payment, $lineItems, $settlement, $this->credentials->processorId);

        try {
            $client = $this->apiFactory->create($this->credentials);
            $response = $settlement->isAuthorize() ? $client->auth($body) : $client->sale($body);
        } catch (\Throwable $e) {
            $this->log->error('payment.place_threw', ['reason' => CardScrubber::scrub($e->getMessage())]);

            return PlacementOutcome::declined(null, NmiOutcome::GENERIC_DECLINE, 'exception');
        }

        $outcome = NmiOutcome::from(
            $response,
            $settlement,
            $existingVaultId !== '' ? $existingVaultId : null,
            $existingInitialTransactionId !== '' ? $existingInitialTransactionId : null,
        );

        if (!$outcome->isPlaced()) {
            $this->log->warning('payment.not_placed', [
                'state' => $outcome->state,
                'reference' => $outcome->reference,
                'raw_status' => $outcome->rawStatus,
            ]);
        } elseif ($outcome->reusableCredential === null) {
            // Vaulting is mandatory on every order (see the class docblock),
            // so an approval with nothing to reuse breaks a later
            // merchant-initiated charge on this same order before it happens.
            $this->log->warning('payment.vault_id_missing_on_approval', ['reference' => $outcome->reference]);
        }

        return $outcome;
    }

    public function settlementFor(OrderEnvelope $order): SettlementMode
    {
        return NmiPayload::settlementFor($order);
    }

    /**
     * Not supported: nothing observed about this provider's integration
     * describes an async challenge a buyer resumes after leaving the page, so
     * no client action is declared and nothing should ask this to resume one.
     */
    public function resume(string $reference): PlacementOutcome
    {
        return PlacementOutcome::declined($reference, NmiOutcome::GENERIC_DECLINE, 'resume_unsupported');
    }

    /**
     * Price a code against the cart via the EMR, on the same terms
     * {@see \AsterMD\Storefront\Payment\Stripe\StripeAdapter::quotePromotion()}
     * does: NMI prices nothing of its own, so the EMR's coupon is the only
     * authority and the checkout requotes it as the buyer pays
     * (`requotesPromotionAtPayment`).
     */
    public function quotePromotion(OrderEnvelope $order, string $code): PromotionQuote
    {
        return $this->coupons->quote($code, $order->lines, $order->buyer->email, $order->opportunityId);
    }

    /**
     * Declared unsupported rather than guessed at: nothing handed to this
     * adapter describes a confirmed transaction-listing endpoint for NMI's v5
     * API, and a mapping guessed from general knowledge of the API family is
     * exactly the unverified-projection failure
     * {@see \AsterMD\Storefront\Payment\CheckoutChamp\CheckoutChampAdapter::searchOrders()}
     * documents for its own provider: `[21.9a]`'s sweep must report no
     * coverage here rather than a clean bill of health it cannot back up.
     */
    public function searchOrders(OrderSearch $search): OrderSearchResult
    {
        return OrderSearchResult::unsupported();
    }

    /**
     * Refused: `sales` captures an NMI hold once a doctor completes the case,
     * charges each later prescription share to the vaulted card, and voids or
     * refunds a declined one -- all against its own ledger. Capturing here
     * would take money (or release a hold) `sales` has no record of, so this
     * answers a failure rather than silently doing nothing.
     */
    public function capture(CaptureRequest $request): CaptureOutcome
    {
        $this->log->warning('payment.capture_refused', [
            'reference' => $request->reference,
            'reason' => 'NMI transactions are captured, voided and refunded by sales once a doctor completes the case.',
        ]);

        return CaptureOutcome::failed($request->reference, self::SETTLED_BY_SALES);
    }

    /**
     * Whether the credentials reach NMI.
     *
     * **Confirmed against the live sandbox.** `GET /payments/{id}` with a
     * numeric id (`transaction_id` must be numeric -- a non-numeric probe is
     * refused before auth is even checked, with `400 E_INVALID_SUBMISSION`)
     * that cannot exist answers `404 E_RESOURCE_NOT_FOUND` when the
     * credentials are good; a bad private key instead answers
     * `401 E_AUTHENTICATION_MISSING`. So `404` is the one expected shape --
     * reachable, authenticated, and the endpoint itself behaves as
     * documented -- and anything else (`401`, a stray `400`, `5xx`, or no
     * response at all) is a real problem this reports as one.
     *
     * @return array{ok: bool, detail: string}
     */
    public function ping(): array
    {
        // Eighteen digits: large enough that no real transaction id collides
        // with it, numeric so it passes the field-shape check this provider
        // runs before it even looks the id up.
        $probe = (string) random_int(100000000000000000, 999999999999999999);

        try {
            $response = $this->apiFactory->create($this->credentials)->get($probe);
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => sprintf('NMI refused or was unreachable (%s).', $e::class)];
        }

        if ($response->transportError !== null) {
            return ['ok' => false, 'detail' => sprintf('NMI %s — unreachable: %s', $this->credentials->apiBase, $response->transportError)];
        }

        return [
            'ok' => $response->statusCode === 404,
            'detail' => sprintf('NMI %s — HTTP %s', $this->credentials->apiBase, $response->statusCode ?? 'no status'),
        ];
    }
}
