<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Emr;

use AsterMD\Storefront\Support\AfterResponse;

/**
 * Sends each session event after the response rather than during it.
 *
 * Every event here is stateless — nothing the journey records depends on it
 * landing — which is the one condition {@see AfterResponse} sets. The queue
 * runs in order, so events raised by one request reach the EMR in that order. A page view
 * fires on every page, so sending it inline would put an EMR round trip in
 * front of every page the storefront serves.
 */
final class DeferredSessionEventGateway implements SessionEventGateway
{
    public function __construct(
        private readonly SessionEventGateway $inner,
        private readonly AfterResponse $after,
    ) {
    }

    public function pageView(string $session, PageView $page): void
    {
        $this->after->defer('page_view', fn () => $this->inner->pageView($session, $page));
    }

    public function identityVerificationInitiated(string $session): void
    {
        $this->after->defer('identity_verification_initiated', fn () => $this->inner->identityVerificationInitiated($session));
    }

    public function identityVerificationInProgress(string $session, array $meta = []): void
    {
        $this->after->defer('identity_verification_inprogress', fn () => $this->inner->identityVerificationInProgress($session, $meta));
    }

    public function identityVerificationCompleted(string $session, array $meta = []): void
    {
        $this->after->defer('identity_verification_completed', fn () => $this->inner->identityVerificationCompleted($session, $meta));
    }
}
