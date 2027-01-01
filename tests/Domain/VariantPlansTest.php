<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Domain;

use AsterMD\Storefront\Domain\VariantPlans;
use PHPUnit\Framework\TestCase;

final class VariantPlansTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function plan(string $id, int $firstPaymentCents): array
    {
        return ['id' => $id, 'name' => 'Plan ' . $id, 'first_payment_cents' => $firstPaymentCents, 'settlement' => 'capture'];
    }

    /** @return array<string, mixed> a variant as `theme:sync` writes one sold on two plans */
    private static function variant(): array
    {
        return [
            'id' => 'v-1mg',
            'price_cents' => 10000,
            'plan' => self::plan('monthly', 10000),
            'plans' => [self::plan('monthly', 10000), self::plan('quarterly', 27000)],
        ];
    }

    public function testAVariantSoldOnPlansOffersEveryOneDefaultFirst(): void
    {
        self::assertSame(['monthly', 'quarterly'], array_column(VariantPlans::of(self::variant()), 'id'));
    }

    public function testAVariantSoldOneOffOffersNone(): void
    {
        self::assertSame([], VariantPlans::of(['id' => 'v-1mg', 'price_cents' => 10000]));
        self::assertSame([], VariantPlans::of(null));
    }

    public function testAnOverrideThatSellsTheVariantOneOffIsObeyedThoughThePlansRemain(): void
    {
        $variant = ['plan' => null] + self::variant();

        self::assertNotSame([], $variant['plans'], 'precondition: the generated plans are still there');
        self::assertSame([], VariantPlans::of($variant));
        self::assertNull(VariantPlans::chosen($variant, 'quarterly'));
    }

    public function testACatalogSyncedBeforePlansWereListedIsOnItsOnePlan(): void
    {
        $variant = self::variant();
        unset($variant['plans']);

        self::assertSame(['monthly'], array_column(VariantPlans::of($variant), 'id'));
    }

    public function testAnOverrideThatNamesAnotherDefaultPutsItFirst(): void
    {
        $variant = ['plan' => self::plan('quarterly', 27000)] + self::variant();

        self::assertSame(['quarterly', 'monthly'], array_column(VariantPlans::of($variant), 'id'));
    }

    public function testTheChosenPlanIsTheOneNamedElseTheDefault(): void
    {
        self::assertSame('quarterly', VariantPlans::chosen(self::variant(), 'quarterly')['id'] ?? null);
        self::assertSame('monthly', VariantPlans::chosen(self::variant(), null)['id'] ?? null);
        self::assertSame('monthly', VariantPlans::chosen(self::variant(), 'retired-in-a-resync')['id'] ?? null);
    }

    public function testOnlyAPlanTheVariantIsSoldOnIsOffered(): void
    {
        self::assertTrue(VariantPlans::offers(self::variant(), 'quarterly'));
        self::assertFalse(VariantPlans::offers(self::variant(), 'another-variants-plan'));
    }

    public function testALinesVariantIsTheOneChosenElseTheFirst(): void
    {
        $product = ['variants' => [['id' => 'v-1mg'], ['id' => 'v-2mg']]];

        self::assertSame('v-2mg', VariantPlans::variant($product, 'v-2mg')['id'] ?? null);
        self::assertSame('v-1mg', VariantPlans::variant($product, null)['id'] ?? null);
        self::assertSame('v-1mg', VariantPlans::variant($product, 'gone')['id'] ?? null);
        self::assertNull(VariantPlans::variant(['variants' => []], 'v-1mg'));
        self::assertNull(VariantPlans::variant(null, 'v-1mg'));
    }

    /** @return array<string, mixed> a variant the channel sells both once, at 6000, and on its two plans */
    private static function soldBothWays(): array
    {
        return ['one_time' => ['price_cents' => 6000]] + self::variant();
    }

    public function testTheOneTimeNodeSaysWhatBuyingOnceCosts(): void
    {
        self::assertSame(['price_cents' => 6000], VariantPlans::oneTime(self::soldBothWays()));
        self::assertTrue(VariantPlans::offersOneTime(self::soldBothWays()));
        self::assertSame(6000, VariantPlans::oneTimePriceCents(self::soldBothWays()));
    }

    public function testWithoutTheNodeAVariantIsSoldOnceExactlyWhenItIsOnNoPlan(): void
    {
        $oneOff = ['id' => 'v-1mg', 'price_cents' => 4500];

        self::assertSame(['price_cents' => 4500], VariantPlans::oneTime($oneOff));
        self::assertNull(VariantPlans::oneTime(self::variant()), 'a catalog synced before the node: plans only, as before');
        self::assertNull(VariantPlans::oneTime(null));
    }

    public function testANullOrMalformedNodeIsAnOverrideSayingNotOnce(): void
    {
        foreach ([null, 'yes', ['price_cents' => '6000'], ['price_cents' => -1], []] as $node) {
            $variant = ['one_time' => $node, 'id' => 'v-1mg', 'price_cents' => 4500];

            self::assertNull(VariantPlans::oneTime($variant), var_export($node, true));
        }
    }

    public function testAVariantNotSoldOnceIsPricedAtItsOwnPriceWhenAskedAnyway(): void
    {
        self::assertSame(10000, VariantPlans::oneTimePriceCents(self::variant()));
    }

    public function testAVariantIsSellableOnceOrOnAPlanButNotSwitchedOffBothWays(): void
    {
        self::assertTrue(VariantPlans::sellable(self::soldBothWays()));
        self::assertTrue(VariantPlans::sellable(self::variant()));
        self::assertTrue(VariantPlans::sellable(['id' => 'v-1mg', 'price_cents' => 4500]));
        self::assertFalse(VariantPlans::sellable(['one_time' => null, 'plan' => null] + self::variant()));
    }

    public function testBuyingOnceIsChosenOnlyWhereItIsOfferedBesideThePlans(): void
    {
        self::assertNull(VariantPlans::chosen(self::soldBothWays(), VariantPlans::ONE_TIME));
        self::assertSame(VariantPlans::ONE_TIME, VariantPlans::choice(self::soldBothWays(), VariantPlans::ONE_TIME));
        self::assertTrue(VariantPlans::offers(self::soldBothWays(), VariantPlans::ONE_TIME));

        // Sold only on plans: buying once is not on offer, so it falls back to
        // the default plan as a retired plan id does.
        self::assertSame('monthly', VariantPlans::chosen(self::variant(), VariantPlans::ONE_TIME)['id'] ?? null);
        self::assertSame('monthly', VariantPlans::choice(self::variant(), VariantPlans::ONE_TIME));
        self::assertFalse(VariantPlans::offers(self::variant(), VariantPlans::ONE_TIME));

        // Sold only once: nothing to choose, but a choice made on another dose
        // is kept, so switching back to that dose does not undo it; ordered,
        // it is on no plan either way.
        $oneOff = ['id' => 'v-3mg', 'price_cents' => 4500, 'one_time' => ['price_cents' => 4500]];
        self::assertFalse(VariantPlans::offers($oneOff, VariantPlans::ONE_TIME));
        self::assertSame(VariantPlans::ONE_TIME, VariantPlans::choice($oneOff, VariantPlans::ONE_TIME));
        self::assertNull(VariantPlans::chosen($oneOff, VariantPlans::ONE_TIME));
        self::assertNull(VariantPlans::choice($oneOff, null));
    }

    public function testTheSubscriptionStaysTheDefaultWhereTheVariantIsAlsoSoldOnce(): void
    {
        self::assertSame('monthly', VariantPlans::chosen(self::soldBothWays(), null)['id'] ?? null);
        self::assertSame('monthly', VariantPlans::choice(self::soldBothWays(), null));
        self::assertSame('quarterly', VariantPlans::choice(self::soldBothWays(), 'quarterly'));
    }

    public function testAStoredChoiceStandsWhileTheVariantStillSellsItThatWay(): void
    {
        $plansOnly = self::variant();
        $onceOnly = ['one_time' => ['price_cents' => 6000], 'plan' => null] + self::variant();

        self::assertTrue(VariantPlans::stillOffered($plansOnly, null));
        self::assertTrue(VariantPlans::stillOffered($plansOnly, 'quarterly'));
        self::assertFalse(VariantPlans::stillOffered($plansOnly, 'retired-in-a-resync'));

        self::assertTrue(VariantPlans::stillOffered(self::soldBothWays(), VariantPlans::ONE_TIME));
        self::assertFalse(VariantPlans::stillOffered($plansOnly, VariantPlans::ONE_TIME), 'the channel stopped selling it once');
        self::assertTrue(VariantPlans::stillOffered($onceOnly, VariantPlans::ONE_TIME), 'still bought once, at the same price');
        self::assertFalse(VariantPlans::stillOffered($onceOnly, 'monthly'), 'the plan is gone, so the buyer must be told');
    }
}
