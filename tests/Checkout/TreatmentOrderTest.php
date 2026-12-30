<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Checkout;

use AsterMD\Storefront\Checkout\TreatmentOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** One recorded order as the treatment sync's `order_ids` names it. */
final class TreatmentOrderTest extends TestCase
{
    private const string PLAN = '6b10aa20c4d5e6f708192a3b';

    private const string PRODUCT = '6a1c28f05f315cee0e41c360';

    private const string VARIANT = '6a1c28f05f315cee0e41c361';

    /** @return iterable<string, array{string}> */
    public static function describedProviders(): iterable
    {
        yield 'Vrio' => ['vrio'];
        yield 'CheckoutChamp' => ['checkout_champ'];
    }

    #[DataProvider('describedProviders')]
    public function testAPlanLineIsNamedByItsPlanAloneAndMakesTheOrderACycle(string $provider): void
    {
        $entry = TreatmentOrder::entry('34788', $this->order($provider, [$this->line(['plan_id' => self::PLAN])]));

        self::assertSame([
            'order_id' => '34788',
            'order_type' => 'cycle',
            'items' => [['plan_id' => self::PLAN, 'quantity' => 1, 'unit_amount' => 12900, 'name' => 'Product A']],
        ], $entry);
    }

    #[DataProvider('describedProviders')]
    public function testAOneTimeLineIsNamedByProductAndVariant(string $provider): void
    {
        $entry = TreatmentOrder::entry('34789', $this->order($provider, [
            $this->line(['quantity' => 2, 'unit_price_cents' => 4500]),
        ]));

        self::assertSame([
            'order_id' => '34789',
            'order_type' => 'straight_sale',
            'items' => [[
                'product_id' => self::PRODUCT,
                'variant_id' => self::VARIANT,
                'quantity' => 2,
                'unit_amount' => 4500,
                'name' => 'Product A',
            ]],
        ], $entry);
    }

    public function testAProductWithoutVariantsSendsNoVariantId(): void
    {
        // The catalog's synthetic variant carries the product's own id.
        $entry = TreatmentOrder::entry('34790', $this->order('vrio', [$this->line(['emr_variant_id' => self::PRODUCT])]));

        self::assertIsArray($entry);
        self::assertSame(self::PRODUCT, $entry['items'][0]['product_id'] ?? null);
        self::assertArrayNotHasKey('variant_id', $entry['items'][0]);
    }

    public function testAnOrderMixingAPlanAndAOneTimeLineIsACycleNamingBoth(): void
    {
        $entry = TreatmentOrder::entry('34791', $this->order('vrio', [$this->line(), $this->line(['plan_id' => self::PLAN])]));

        self::assertIsArray($entry);
        self::assertSame('cycle', $entry['order_type']);
        self::assertSame(self::PRODUCT, $entry['items'][0]['product_id'] ?? null);
        self::assertSame(self::PLAN, $entry['items'][1]['plan_id'] ?? null);
    }

    public function testACouponIsNamedByItsCodeBesideThePriceBeforeTheDiscount(): void
    {
        // The EMR derives the discount as items less the charge, so the unit
        // amount must not already have it taken off.
        $entry = TreatmentOrder::entry('34792', $this->order('vrio', [$this->line()], [
            'promotion_code' => 'FLAT20',
            'discount_cents' => 2000,
            'amount_cents' => 10900,
        ]));

        self::assertIsArray($entry);
        self::assertSame('FLAT20', $entry['coupon'] ?? null);
        self::assertArrayNotHasKey('coupon_id', $entry);
        self::assertSame(12900, $entry['items'][0]['unit_amount']);
    }

    public function testAnUpsellSaysSo(): void
    {
        $entry = TreatmentOrder::entry('34793', $this->order('vrio', [$this->line()], ['is_upsell' => true]));

        self::assertIsArray($entry);
        self::assertTrue($entry['upsell'] ?? null);
    }

    public function testALineTheProviderWasNeverToldAboutIsLeftOut(): void
    {
        $entry = TreatmentOrder::entry('34794', $this->order('vrio', [
            $this->line(),
            $this->line(['name' => 'Free shaker', 'unit_price_cents' => 0, 'sent_to_provider' => false]),
        ]));

        self::assertIsArray($entry);
        self::assertSame(['Product A'], array_column($entry['items'], 'name'));
    }

    public function testStripeAndNmiOrdersStayPlainReferences(): void
    {
        foreach (['stripe', 'nmi'] as $provider) {
            self::assertSame('pi_1', TreatmentOrder::entry('pi_1', $this->order($provider, [$this->line()])));
        }
    }

    public function testAnOrderWithNoLocalRowIsSentByItsReference(): void
    {
        self::assertSame('34795', TreatmentOrder::entry('34795', null));
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed>       $overrides
     * @return array<string, mixed>
     */
    private function order(string $provider, array $lines, array $overrides = []): array
    {
        return $overrides + ['provider_category' => $provider, 'promotion_code' => null, 'is_upsell' => false, 'lines' => $lines];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function line(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Product A',
            'unit_price_cents' => 12900,
            'quantity' => 1,
            'sent_to_provider' => true,
            'emr_product_id' => self::PRODUCT,
            'emr_variant_id' => self::VARIANT,
            'plan_id' => null,
        ];
    }
}
