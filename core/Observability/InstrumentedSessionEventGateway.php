<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Observability;

use AsterMD\Storefront\Emr\PageView;
use AsterMD\Storefront\Emr\SessionEventGateway;

/**
 * `[20.9]` over the session-event boundary.
 *
 * The page type is logged and the path is not: a product path names the
 * product, and on this storefront that is a prescription.
 */
final class InstrumentedSessionEventGateway implements SessionEventGateway
{
    public function __construct(
        private readonly SessionEventGateway $inner,
        private readonly BoundaryTimer $timer,
    ) {
    }

    public function pageView(string $session, PageView $page): void
    {
        $this->timer->measure(
            Boundary::SessionEvent,
            fn () => $this->inner->pageView($session, $page),
            null,
            ['operation' => 'page_view', 'session' => $session, 'page_type' => $page->type->value],
        );
    }

    public function identityVerificationInitiated(string $session): void
    {
        $this->measure('identity_verification_initiated', $session, [], fn () => $this->inner->identityVerificationInitiated($session));
    }

    /** The attempt number and verdict are logged; neither carries identity detail (`[22.21]`). */
    public function identityVerificationInProgress(string $session, array $meta = []): void
    {
        $this->measure('identity_verification_inprogress', $session, $meta, fn () => $this->inner->identityVerificationInProgress($session, $meta));
    }

    public function identityVerificationCompleted(string $session, array $meta = []): void
    {
        $this->measure('identity_verification_completed', $session, $meta, fn () => $this->inner->identityVerificationCompleted($session, $meta));
    }

    /**
     * Only the scalar `attempt` and `status` reach the log line — `$meta` is
     * free-form by contract, and a field added to it later must not become a
     * log field by accident.
     *
     * @param array<string, mixed> $meta
     */
    private function measure(string $operation, string $session, array $meta, \Closure $call): void
    {
        $this->timer->measure(
            Boundary::SessionEvent,
            $call,
            null,
            ['operation' => $operation, 'session' => $session]
                + array_filter(
                    array_intersect_key($meta, ['attempt' => true, 'status' => true]),
                    static fn (mixed $value): bool => is_scalar($value),
                ),
        );
    }
}
