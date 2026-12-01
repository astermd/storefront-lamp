<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Emr;

/**
 * The browsing events only the storefront can see: which page a visitor
 * opened, and how far they got through identity verification.
 *
 * An interface for the reason {@see SessionGateway} is one — a deployment with
 * EMR analytics off binds {@see NullSessionEventGateway} and every caller stays
 * the same. Neither method returns anything or throws: these are tracking
 * calls, and nothing on the page may depend on whether they landed (`[20.1]`).
 */
interface SessionEventGateway
{
    public function pageView(string $session, PageView $page): void;

    /** The visitor opened the identity-verification step. */
    public function identityVerificationInitiated(string $session): void;

    /**
     * The visitor submitted the step and a check ran.
     *
     * @param array<string, mixed> $meta stored with the event as sent
     */
    public function identityVerificationInProgress(string $session, array $meta = []): void;

    /**
     * The check reached a final verdict.
     *
     * @param array<string, mixed> $meta stored with the event as sent
     */
    public function identityVerificationCompleted(string $session, array $meta = []): void;
}
