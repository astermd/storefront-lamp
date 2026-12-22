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
    private function envelope(?array $lines = null, ?BillingAddress $billing = null, SettlementMode $settlement = SettlementMode::Capture): OrderEnvelope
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
            settlement: $settlement,
        );
    }

    /** A plan line the way the checkout actually builds one for a `namesLinesByEmrIds` provider: no provider offer/item, named by the plan alone. */
    private function planLine(string $planId = '6c1a54e795801fcd85920c99', string $kind = 'otc'): OrderLine
    {
        return new OrderLine(
            'glp1-plan',
            'GLP-1 Monthly Plan',
            null,
            null,
            9000,
            1,
            kind: $kind,
            emrProductId: '6a8a54e795801fcd85920c37',
            emrVariantId: '6a8a54e795801fcd85920c38',
            planId: $planId,
            namedByEmr: true,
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

    public function testStraightSaleHasFieldTwoStraightSale(): void
    {
        $body = $this->body($this->envelope());

        self::assertSame('straight_sale', $body['merchant_defined_fields']['field_2']);
    }

    public function testPlanLineIsSentAsAPlanProductCodeAndFieldTwoIsCycle(): void
    {
        $line = $this->planLine('6c1a54e795801fcd85920c99');
        $body = $this->body($this->envelope([$line]));

        self::assertSame('cycle', $body['merchant_defined_fields']['field_2']);
        self::assertCount(1, $body['order_details']['line_items']);
        self::assertSame('plan:6c1a54e795801fcd85920c99', $body['order_details']['line_items'][0]['product_code']);
        self::assertSame(1, $body['order_details']['line_items'][0]['quantity']);
    }

    public function testMixedCartSendsBothAPlanLineAndAStraightSaleLineAndIsCycle(): void
    {
        $planLine = $this->planLine('6c1a54e795801fcd85920c99');
        $straightLine = new OrderLine(
            'tirzepatide-5mg',
            'Tirzepatide (5mg/mL)',
            '337',
            '3414',
            12000,
            1,
            emrProductId: '6a8a54e795801fcd85920c37',
            emrVariantId: '6a8a54e795801fcd85920c38',
        );

        $body = $this->body($this->envelope([$planLine, $straightLine]));

        self::assertSame('cycle', $body['merchant_defined_fields']['field_2']);
        self::assertCount(2, $body['order_details']['line_items']);
        self::assertSame('plan:6c1a54e795801fcd85920c99', $body['order_details']['line_items'][0]['product_code']);
        self::assertSame('6a8a54e795801fcd85920c37:6a8a54e795801fcd85920c38', $body['order_details']['line_items'][1]['product_code']);
    }

    public function testAPlanLineWithAnInvalidPlanIdDeclinesTheWholeOrder(): void
    {
        $line = $this->planLine('not-an-object-id');

        self::assertNull(NmiPayload::lineItemsFor($this->envelope([$line])));
    }

    public function testFieldFiveIsNeverSentEvenForAPlanLine(): void
    {
        $body = $this->body($this->envelope([$this->planLine()]));

        self::assertArrayNotHasKey('field_5', $body['merchant_defined_fields']);
    }

    public function testSettlementCapturesAnAllPlanCartWithNoPrescriptionUnderAnAuthorizeDeployment(): void
    {
        $order = $this->envelope([$this->planLine()], settlement: SettlementMode::Authorize);

        self::assertSame(SettlementMode::Capture, NmiPayload::settlementFor($order));
    }

    public function testSettlementHoldsAPlanCartThatAlsoHasAPrescriptionLineUnderAnAuthorizeDeployment(): void
    {
        $prescriptionLine = new OrderLine(
            'prescription-item',
            'Prescription Item',
            '338',
            '3415',
            5000,
            1,
            kind: 'rx',
            emrProductId: '6a8a54e795801fcd85920c40',
            emrVariantId: '6a8a54e795801fcd85920c41',
        );
        $order = $this->envelope([$this->planLine(), $prescriptionLine], settlement: SettlementMode::Authorize);

        self::assertSame(SettlementMode::Authorize, NmiPayload::settlementFor($order));
    }
}
