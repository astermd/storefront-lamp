<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment\Nmi;

/**
 * Builds the provider's client, and is the seam a test replaces.
 *
 * The transport is injectable for the same reason it is on every other
 * provider's own factory: a test that swaps it can assert the exact JSON
 * body NMI would have received, rather than only that a method was called.
 */
final class NmiApiFactory
{
    public function __construct(private readonly ?NmiHttpClient $transport = null)
    {
    }

    public function create(NmiCredentials $credentials): NmiClient
    {
        return new NmiClient($credentials, $this->transport ?? new NmiCurlClient());
    }
}
