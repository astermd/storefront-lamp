<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Payment\Nmi;

use AsterMD\Storefront\Payment\Nmi\NmiOutcome;
use AsterMD\Storefront\Payment\Nmi\NmiResponse;
use AsterMD\Storefront\Payment\PlacementOutcome;
use AsterMD\Storefront\Payment\SettlementMode;
use PHPUnit\Framework\TestCase;

final class NmiOutcomeTest extends TestCase
{
    public function testARequestRefusedAsADuplicateIsMarkedAndDoesNotBlameTheCard(): void
    {
        $outcome = $this->outcome(400, [
            'type' => 'inputError',
            'error_code' => 'E_DUPLICATE',
            'message' => 'Duplicate transaction',
            'ref_id' => '100000001',
        ]);

        self::assertSame(PlacementOutcome::DECLINED, $outcome->state);
        self::assertTrue($outcome->duplicateRefused);
        self::assertSame('E_DUPLICATE', $outcome->rawStatus, 'the operator log still names the cause');
        self::assertSame(NmiOutcome::DUPLICATE_DECLINE, $outcome->reason);
    }

    public function testTheProcessorsOwnDuplicateCodeIsMarkedTheSameWay(): void
    {
        $outcome = $this->outcome(200, [
            'id' => '10000000002',
            'response' => '3',
            'response_code' => '430',
            'response_text' => 'Duplicate transaction at processor',
        ]);

        self::assertTrue($outcome->duplicateRefused);
        self::assertSame(NmiOutcome::DUPLICATE_DECLINE, $outcome->reason);
    }

    public function testAnyOtherRequestFaultKeepsTheGenericDecline(): void
    {
        $outcome = $this->outcome(400, [
            'type' => 'generalError',
            'error_code' => 'E_GENERIC_ERROR',
            'message' => 'Payment Token does not exist',
        ]);

        self::assertFalse($outcome->duplicateRefused);
        self::assertSame(NmiOutcome::GENERIC_DECLINE, $outcome->reason);
    }

    /** @param array<string, mixed> $body */
    private function outcome(int $status, array $body): PlacementOutcome
    {
        return NmiOutcome::from(
            new NmiResponse($status, json_encode($body, JSON_THROW_ON_ERROR)),
            SettlementMode::Capture,
            null,
            null,
        );
    }
}
