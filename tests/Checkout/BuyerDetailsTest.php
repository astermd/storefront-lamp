<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Checkout;

use AsterMD\Storefront\Checkout\BuyerDetails;
use PHPUnit\Framework\TestCase;

final class BuyerDetailsTest extends TestCase
{
    public function testTheDeliveryAddressReadsAsOneLine(): void
    {
        $details = BuyerDetails::fromSubmitted([
            'address_line' => '350 5th Ave',
            'city' => 'New York',
            'territory' => 'ny',
            'postal_code' => '10118',
        ]);

        self::assertSame('350 5th Ave, New York, NY 10118', $details->deliveryAddress());
    }

    public function testNoStreetMeansNoAddressToCheck(): void
    {
        // A city and ZIP alone would resolve to a valid locality, and
        // reporting that as a verified delivery address would be false.
        $details = BuyerDetails::fromSubmitted(['city' => 'New York', 'territory' => 'NY', 'postal_code' => '10118']);

        self::assertSame('', $details->deliveryAddress());
    }
}
