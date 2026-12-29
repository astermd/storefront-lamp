<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment\Nmi;

/**
 * The fence around this provider in the test environment, the counterpart to
 * {@see \AsterMD\Storefront\Payment\RefusingTransport},
 * {@see \AsterMD\Storefront\Payment\CheckoutChamp\CheckoutChampRefusingTransport}
 * and {@see \AsterMD\Storefront\Payment\Stripe\StripeRefusingTransport}.
 *
 * Payment is the one port with no environment-based Null implementation —
 * the adapter is chosen from synced channel data (`[14.3]`), not from
 * `APP_ENV` — so every provider's fence lives at its own transport instead.
 */
final class NmiRefusingTransport implements NmiHttpClient
{
    public function send(NmiRequest $request): NmiResponse
    {
        throw new \RuntimeException(
            'The payment provider was called from the test environment. '
            . 'Substitute a transport at the adapter seam, or override PaymentAdapter in the container. '
            . 'Refusing to send so a missing stub cannot place a real order.',
        );
    }
}
