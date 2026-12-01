<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Emr;

/**
 * The browsing events only the storefront can see: which page a visitor
 * opened, and that they started identity verification.
 *
 * An interface for the reason {@see SessionGateway} is one — a deployment with
 * EMR analytics off binds {@see NullSessionEventGateway} and every caller stays
 * the same. Neither method returns anything or throws: these are tracking
 * calls, and nothing on the page may depend on whether they landed (`[20.1]`).
 */
interface SessionEventGateway
{
    public function pageView(string $session, PageView $page): void;

    /**
     * The visitor opened the identity-verification step.
     *
     * The only verification event a client sends. The EMR records
     * `identity_verification_inprogress` and `identity_verification_completed`
     * itself, when it runs the check and when the verdict or the document
     * review lands, and refuses both from a client.
     */
    public function identityVerificationInitiated(string $session): void;
}
