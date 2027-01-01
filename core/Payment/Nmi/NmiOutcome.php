<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment\Nmi;

use AsterMD\Storefront\Payment\PaymentCredential;
use AsterMD\Storefront\Payment\PlacementOutcome;
use AsterMD\Storefront\Payment\SettlementMode;
use AsterMD\Storefront\Support\CardScrubber;

/**
 * NMI's response envelope → an outcome (`[13.24]`).
 *
 * **HTTP status is not the verdict; the body's `response` field is.** NMI
 * answers both an approval and a declined card with HTTP 200 and a real
 * transaction id -- confirmed both against the sandbox by the team's NMI
 * playground session and against NMI's own published v5 `TransactionResponse`
 * schema -- so only a request-level fault (malformed body, failed validation)
 * is HTTP 400, shaped as an `ErrorResponse` (`type`, `error_code`, `message`)
 * with none of `TransactionResponse`'s fields at all. `response`: `"1"`
 * approved, `"2"` declined, `"3"` error. This class trusts that field and
 * nothing about the HTTP status beyond "did a body come back at all".
 *
 * **The transaction id is `id`, not `transaction_id`.** NMI's v5 REST shape
 * is not its older Classic API's: `TransactionResponse.id` is the field,
 * confirmed against NMI's own schema, and this is the identifier `sales`
 * reads back at `/v1/sales/treatments/sync` and the one every later
 * merchant-initiated charge on this order cites as `cit_mit.initial_transaction_id`.
 *
 * **A decline and an error are shown differently on purpose.** `"2"` is a
 * card the issuer refused -- `response_text` is NMI's own buyer-facing
 * decline reason (`"Insufficient funds"`, `"Card declined"`), the same kind
 * of text {@see \AsterMD\Storefront\Payment\Stripe\StripeOutcome} shows
 * verbatim from a Stripe `CardException` -- so it is shown as given. `"3"`,
 * and a 400 `ErrorResponse` with no `response` field at all, are a fault in
 * the request itself, which says something about this deployment a buyer
 * should not see and nothing they can act on, so both degrade to the generic
 * refusal, on the same terms {@see \AsterMD\Storefront\Payment\CheckoutChamp\CheckoutChampOutcome}
 * withholds its own provider's field-map errors.
 *
 * **A duplicate refusal is the one fault that gets its own words.** NMI refuses
 * a charge whose amount and card match one it approved minutes earlier, and
 * the generic text would send a buyer to re-check a card that just worked.
 *
 * **There is no charge-reconciliation check here, and that is not an
 * oversight.** {@see \AsterMD\Storefront\Payment\ChargeDiscrepancy} exists
 * because a provider can compute its own total from a coupon, a campaign
 * price, or a shipping profile the storefront never displayed. NMI prices
 * nothing: `/payments/sale` and `/payments/auth` charge exactly the `amount`
 * this adapter sends, so there is no second authority to disagree with it.
 *
 * **The vault id comes from the response, not from this adapter.** NMI's
 * `customer_vault.id` on an add-to-vault request is "generated if omitted",
 * and `TransactionResponse.customer_vault_id` is whichever id that turned out
 * to be -- confirmed against NMI's own schema. A fresh card's request omits
 * `id` entirely ({@see NmiPayload::paymentFor()}), so this is the only place
 * that id is ever learned; a reused vault falls back to the id already on the
 * credential's handle only if the response is surprising enough to omit it.
 */
final class NmiOutcome
{
    public const string GENERIC_DECLINE = 'We could not complete your payment. Please check your card details and try again.';

    /** Names no cause: the matching rule is the gateway's, and nothing a buyer can act on. */
    public const string DUPLICATE_DECLINE = 'It looks like a payment was just made with this card, so we did not charge it again. If you have already received an order confirmation, there is nothing more to do. Otherwise, please wait a little while before trying again, or contact support.';

    /** NMI's request-level refusal of a charge it takes for a repeat. */
    private const string ERROR_DUPLICATE = 'E_DUPLICATE';

    /** The processor's own version of the same refusal, as a `response_code`. */
    private const string CODE_DUPLICATE_AT_PROCESSOR = '430';

    private const string RESPONSE_APPROVED = '1';
    private const string RESPONSE_DECLINED = '2';

    /**
     * Whether a settle-style read (a future capture/void, once `sales` hands
     * one back for an operator to inspect) shows the transaction as approved.
     *
     * Not currently called from anywhere: this adapter never captures, voids
     * or refunds an NMI transaction itself (`sales` owns every money movement
     * after sync), so nothing here reads a transaction back to ask whether a
     * settle succeeded. Kept as the one place that question would be answered
     * from, rather than left for a future caller to reinvent against the raw
     * envelope.
     *
     * @param array<string, mixed> $envelope
     */
    public static function approvedFrom(array $envelope): bool
    {
        return self::text($envelope['response'] ?? null) === self::RESPONSE_APPROVED;
    }

    /**
     * @param ?string $existingVaultId              the handle's own `customer_vault_id`, when this placement
     *                                               reused a vaulted card -- consulted only as a fallback, since
     *                                               the response is the authoritative source; null on a fresh card
     * @param ?string $existingInitialTransactionId the handle's own value, when this placement reused a
     *                                               vaulted card; null on a fresh card, where this
     *                                               transaction becomes the one every later charge on
     *                                               this order points back to
     */
    public static function from(
        NmiResponse $response,
        SettlementMode $settlement,
        ?string $existingVaultId,
        ?string $existingInitialTransactionId,
    ): PlacementOutcome {
        if ($response->transportError !== null) {
            return PlacementOutcome::declined(null, self::GENERIC_DECLINE, 'transport_error');
        }

        $envelope = self::decode($response->body);
        if ($envelope === null) {
            return PlacementOutcome::declined(null, self::GENERIC_DECLINE, 'undecodable_response');
        }

        $reference = self::text($envelope['id'] ?? null);
        $verdict = self::text($envelope['response'] ?? null);
        $rawStatus = self::text($envelope['response_code'] ?? null) ?? $verdict ?? self::text($envelope['error_code'] ?? null);

        if ($verdict !== self::RESPONSE_APPROVED) {
            if ($rawStatus === self::ERROR_DUPLICATE || $rawStatus === self::CODE_DUPLICATE_AT_PROCESSOR) {
                return PlacementOutcome::declined($reference, self::DUPLICATE_DECLINE, $rawStatus, duplicateRefused: true);
            }

            return PlacementOutcome::declined($reference, self::reason($envelope, $verdict), $rawStatus);
        }

        // An approval with no transaction id is not a shape this provider is
        // documented to produce; treated as a decline rather than handed to
        // `PlacementOutcome::placed()`, which requires one, so a surprise here
        // fails as a stated refusal rather than a crash.
        if ($reference === null) {
            return PlacementOutcome::declined(null, self::GENERIC_DECLINE, 'approved_without_reference');
        }

        $vaultId = self::text($envelope['customer_vault_id'] ?? null) ?? $existingVaultId;
        $initialTransactionId = $existingInitialTransactionId !== null && $existingInitialTransactionId !== ''
            ? $existingInitialTransactionId
            : $reference;

        return PlacementOutcome::placed(
            $reference,
            $rawStatus,
            null,
            $vaultId !== null
                ? PaymentCredential::stored(['customer_vault_id' => $vaultId, 'initial_transaction_id' => $initialTransactionId])
                : null,
            $settlement,
        );
    }

    /** @return array<string, mixed>|null */
    private static function decode(?string $body): ?array
    {
        if ($body === null || $body === '') {
            return null;
        }

        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * The buyer-safe reason for a refusal, shown verbatim for a card decline
     * (`[13.28]`) and withheld for anything else -- see the class docblock.
     *
     * @param array<string, mixed> $envelope
     */
    private static function reason(array $envelope, ?string $verdict): string
    {
        if ($verdict === self::RESPONSE_DECLINED) {
            $text = $envelope['response_text'] ?? null;
            if (is_string($text) && trim($text) !== '') {
                return (string) CardScrubber::scrub(trim($text));
            }
        }

        return self::GENERIC_DECLINE;
    }

    /** One of the provider's identifiers as a non-empty string, or null when it sent none. */
    private static function text(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
