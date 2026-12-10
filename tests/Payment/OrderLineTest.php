<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Payment;

use AsterMD\Storefront\Payment\OrderLine;
use PHPUnit\Framework\TestCase;

final class OrderLineTest extends TestCase
{
    public function testALineCarriesTheCatalogKindItWasBuiltWith(): void
    {
        $rx = new OrderLine('semaglutide', 'Semaglutide', '337', '3414', 12000, 1, kind: 'rx');

        self::assertSame('rx', $rx->kind);
        self::assertSame('otc', (new OrderLine('mask', 'Sleeping Mask', null, null, 0, 1))->kind);
    }

    public function testAPricedLineWithNoProviderMappingIsNotChargeableToACrm(): void
    {
        $line = new OrderLine('saridon', 'Saridon', null, null, 5000, 1, emrProductId: 'p1', emrVariantId: 'v1');

        self::assertFalse($line->isChargeable());
    }

    public function testALineTheProviderNamesByEmrIdsIsChargeableWithoutAProviderMapping(): void
    {
        $line = new OrderLine('saridon', 'Saridon', null, null, 5000, 1, emrProductId: 'p1', emrVariantId: 'v1', namedByEmr: true);
        $onPlan = new OrderLine('saridon', 'Saridon', null, null, 5000, 1, planId: 'plan1', namedByEmr: true);
        $noIds = new OrderLine('saridon', 'Saridon', null, null, 5000, 1, namedByEmr: true);

        self::assertTrue($line->isChargeable());
        self::assertTrue($onPlan->isChargeable());
        self::assertFalse($noIds->isChargeable(), 'with no EMR ids there is nothing to name the line by');
    }
}
