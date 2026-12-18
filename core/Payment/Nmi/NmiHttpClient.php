<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment\Nmi;

/**
 * Transport seam for NMI calls.
 *
 * Implement this to route requests through a different HTTP stack, a wire
 * log, or a recorded fixture, and pass the implementation to
 * {@see NmiApiFactory::__construct()}. The test suite stubs this seam so no
 * test performs real network I/O, on the same terms as every vendored
 * provider client's own `HttpClientInterface`.
 *
 * Implementations must not throw on a transport failure; report it through
 * {@see NmiResponse::$transportError} instead, so the adapter's own
 * never-throw-at-the-buyer contract ({@see \AsterMD\Storefront\Payment\PaymentAdapter::place()})
 * holds without every implementation having to know that rule itself.
 */
interface NmiHttpClient
{
    public function send(NmiRequest $request): NmiResponse;
}
