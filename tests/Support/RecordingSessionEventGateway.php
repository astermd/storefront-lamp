<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Support;

use AsterMD\Storefront\Emr\PageView;
use AsterMD\Storefront\Emr\SessionEventGateway;

/**
 * In-memory {@see SessionEventGateway}: records every call, in order, and
 * sends nothing. Bound in place of the deferred production gateway, so a test
 * sees the event the moment the request is handled.
 */
final class RecordingSessionEventGateway implements SessionEventGateway
{
    /** @var list<array{session: string, page: PageView}> */
    public array $pageViews = [];

    /**
     * Every identity-verification event, in the order raised.
     *
     * @var list<array{event: string, session: string, meta: array<string, mixed>}>
     */
    public array $verification = [];

    public function pageView(string $session, PageView $page): void
    {
        $this->pageViews[] = ['session' => $session, 'page' => $page];
    }

    public function identityVerificationInitiated(string $session): void
    {
        $this->verification[] = ['event' => 'identity_verification_initiated', 'session' => $session, 'meta' => []];
    }

    public function identityVerificationInProgress(string $session, array $meta = []): void
    {
        $this->verification[] = ['event' => 'identity_verification_inprogress', 'session' => $session, 'meta' => $meta];
    }

    public function identityVerificationCompleted(string $session, array $meta = []): void
    {
        $this->verification[] = ['event' => 'identity_verification_completed', 'session' => $session, 'meta' => $meta];
    }

    /** @return list<string> the verification events' names, in order */
    public function verificationEvents(): array
    {
        return array_column($this->verification, 'event');
    }
}
