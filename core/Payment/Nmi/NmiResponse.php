<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment\Nmi;

/**
 * What came back from one NMI call, or why nothing did.
 *
 * **HTTP success is not the verdict.** NMI answers a declined card with
 * HTTP 200 and a real transaction id, same as an approval — the body's own
 * `response` field is what {@see NmiOutcome} reads to tell them apart. A
 * validation error on the request itself is HTTP 400. So `$statusCode` is
 * kept for the operator log and for the unreachable/unexpected cases, never
 * as the thing a caller branches on.
 *
 * `$transportError` is set instead of `$statusCode`/`$body` when the call
 * never reached NMI at all (DNS, TLS, a timeout) — the same three-way split
 * {@see \AsterMD\CheckoutChampClient\Http\Response} and
 * {@see \AsterMD\VrioClient\Http\Response} already use for the other two
 * providers.
 */
final readonly class NmiResponse
{
    public function __construct(
        public ?int $statusCode,
        public ?string $body,
        public ?string $transportError = null,
    ) {
    }
}
