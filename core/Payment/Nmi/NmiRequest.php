<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment\Nmi;

/**
 * One call to NMI's v5 REST API, as {@see NmiHttpClient} sends it.
 *
 * There is no vendored NMI client package the way {@see \AsterMD\VrioClient\API}
 * and {@see \AsterMD\CheckoutChampClient\API} exist for the other two
 * third-party providers, so this adapter carries its own minimal transport
 * seam rather than reach for a general-purpose HTTP library. The shape is
 * deliberately the same one those packages expose (`Request`/`Response`/an
 * injectable interface), so the wire log, the refusing transport and the
 * fake test transport all read the same way a reviewer already expects from
 * {@see \AsterMD\Storefront\Payment\CheckoutChamp\CheckoutChampWireLog} and its
 * neighbours.
 */
final readonly class NmiRequest
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers,
        public ?string $body,
    ) {
    }
}
