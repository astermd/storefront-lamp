<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Payment\Nmi;

use AsterMD\Storefront\Payment\BillingAddress;
use AsterMD\Storefront\Payment\Buyer;
use AsterMD\Storefront\Payment\Nmi\NmiPayload;
use AsterMD\Storefront\Payment\OrderEnvelope;
use AsterMD\Storefront\Payment\OrderLine;
use AsterMD\Storefront\Payment\PaymentCredential;
use AsterMD\Storefront\Payment\SettlementMode;
use PHPUnit\Framework\TestCase;

final class NmiPayloadTest extends TestCase
{
    /** @param list<OrderLine>|null $lines */
    private function envelope(?array $lines = null, ?BillingAddress $billing = null): OrderEnvelope
    {
        $lines ??= [new OrderLine(
            'tirzepatide-5mg',
            'Tirzepatide (5mg/mL)',
            '337',
            '3414',
            12000,
            1,
            emrProductId: '6a8a54e795801fcd85920c37',
            emrVariantId: '6a8a54e795801fcd85920c38',
        )];
        $subtotal = array_sum(array_map(static fn (OrderLine $l): int => $l->lineTotalCents(), $lines));

        return new OrderEnvelope(
            lines: $lines,
            buyer: new Buyer(
                'Patient',
                'Aaad',
                'buyer@example.com',
                '2125551234',
                '350 5th Avenue',
                'New York',
                'NY',
                '10118',
                billing: $billing,
            ),
            subtotalCents: $subtotal,
            discountCents: 0,
            totalCents: $subtotal,
            currency: 'USD',
            promotionCode: null,
            attribution: [],
            sessionUuid: 'sess-uuid-1',
            clientIp: '203.0.113.7',
            userAgent: 'Mozilla/5.0 (probe)',
            idempotencyKey: 'idem-1',
            anchorSlug: 'tirzepatide-5mg',
        );
    }

    private function card(): PaymentCredential
    {
        return PaymentCredential::card('4111111100084444', '12', '2030', '123');
    }

    private function body(OrderEnvelope $order): array
    {
        return NmiPayload::forOrder(
            $order,
            NmiPayload::paymentFor($this->card()),
            NmiPayload::lineItemsFor($order) ?? [],
            SettlementMode::Capture,
            null,
        );
    }

    public function testShippingAddressIsSentWhenBillingIsTheSameAsShipping(): void
    {
        // `sales` reads fulfilment routing off `shipping_address` alone and
        // has no billing fallback: an order with no shipping block reaches it
        // with no state to route on and fails `fulfillment_route_not_found`,
        // even though the buyer typed an address and `billing_address`
        // carries it.
        $body = $this->body($this->envelope());

        self::assertArrayHasKey('shipping_address', $body);
        self::assertSame([
            'first_name' => 'Patient',
            'last_name' => 'Aaad',
            'address1' => '350 5th Avenue',
            'city' => 'New York',
            'state' => 'NY',
            'zip' => '10118',
            'country' => 'US',
            'phone' => '2125551234',
        ], $body['shipping_address']);
    }

    public function testShippingAddressIsSentWhenBillingDiffers(): void
    {
        $billing = new BillingAddress('Patient', 'Aaad', '1 Billing Plaza', 'Austin', 'TX', '73301');
        $body = $this->body($this->envelope(billing: $billing));

        self::assertArrayHasKey('shipping_address', $body);
        self::assertSame('350 5th Avenue', $body['shipping_address']['address1']);
        self::assertSame('New York', $body['shipping_address']['city']);
        self::assertSame('NY', $body['shipping_address']['state']);

        // Billing still carries the buyer's separate billing address -- this
        // fix only changes when shipping is sent, not what billing carries.
        self::assertSame('1 Billing Plaza', $body['billing_address']['address1']);
        self::assertSame('Austin', $body['billing_address']['city']);
        self::assertSame('TX', $body['billing_address']['state']);
    }

    public function testNoShippingAddressIsSentWhenTheBuyerHasNoAddressAtAll(): void
    {
        $order = new OrderEnvelope(
            lines: [new OrderLine(
                'tirzepatide-5mg',
                'Tirzepatide (5mg/mL)',
                '337',
                '3414',
                12000,
                1,
                emrProductId: '6a8a54e795801fcd85920c37',
                emrVariantId: '6a8a54e795801fcd85920c38',
            )],
            buyer: new Buyer('Patient', 'Aaad', 'buyer@example.com', '', '', '', '', ''),
            subtotalCents: 12000,
            discountCents: 0,
            totalCents: 12000,
            currency: 'USD',
            promotionCode: null,
            attribution: [],
            sessionUuid: 'sess-uuid-1',
            clientIp: '203.0.113.7',
            userAgent: 'Mozilla/5.0 (probe)',
            idempotencyKey: 'idem-1',
            anchorSlug: 'tirzepatide-5mg',
        );

        $body = $this->body($order);

        self::assertArrayNotHasKey('shipping_address', $body);
    }
}
