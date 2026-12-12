<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Observability;

use AsterMD\Storefront\Checkout\CheckoutEventReporter;
use AsterMD\Storefront\Checkout\Totals;
use AsterMD\Storefront\Payment\PaymentDescriptor;

/**
 * A checkout event port that records what it was handed and does nothing else.
 *
 * The decorator under test may not change what happens, so what a test of it
 * mostly needs is proof that every argument arrived untouched — including the
 * ones the log line deliberately drops. Recording the calls verbatim is what
 * makes "dropped from the line" and "dropped on the way through" tellable
 * apart, which is the whole distinction `[20.14]` turns on.
 *
 * Not `final`, so a test that needs one method to fail can override it.
 */
class RecordingCheckoutEventReporter implements CheckoutEventReporter
{
    /** @var list<array<int, mixed>> the method name followed by its arguments, in call order */
    public array $calls = [];

    public function checkoutVisited(?string $sessionUuid, Totals $totals): void
    {
        $this->calls[] = ['checkoutVisited', $sessionUuid, $totals];
    }

    public function addedShippingInfo(?string $sessionUuid, Totals $totals, ?string $productId): void
    {
        $this->calls[] = ['addedShippingInfo', $sessionUuid, $totals, $productId];
    }

    public function addedPaymentInfo(?string $sessionUuid, Totals $totals, ?string $productId, string $paymentMethod): void
    {
        $this->calls[] = ['addedPaymentInfo', $sessionUuid, $totals, $productId, $paymentMethod];
    }

    public function orderPlaced(?string $sessionUuid, Totals $totals, string $paymentMethod, array $orderReferences, ?PaymentDescriptor $payment = null): void
    {
        $this->calls[] = ['orderPlaced', $sessionUuid, $totals, $paymentMethod, $orderReferences, $payment];
    }

    public function orderDeclined(
        ?string $sessionUuid,
        Totals $totals,
        string $paymentMethod,
        ?string $reference,
        string $reason,
        ?PaymentDescriptor $payment = null,
    ): void {
        $this->calls[] = ['orderDeclined', $sessionUuid, $totals, $paymentMethod, $reference, $reason, $payment];
    }

    public function treatmentsSynced(?string $sessionUuid, array $orderReferences, ?PaymentDescriptor $payment = null): void
    {
        $this->calls[] = ['treatmentsSynced', $sessionUuid, $orderReferences, $payment];
    }

    public function upsellOffered(?string $sessionUuid, string $slug, string $name, ?string $productId = null): void
    {
        $this->calls[] = ['upsellOffered', $sessionUuid, $slug, $name];
    }

    public function upsellAccepted(?string $sessionUuid, string $slug, string $name, ?string $productId = null): void
    {
        $this->calls[] = ['upsellAccepted', $sessionUuid, $slug, $name];
    }

    public function upsellDeclined(?string $sessionUuid, string $slug, string $name, ?string $productId = null): void
    {
        $this->calls[] = ['upsellDeclined', $sessionUuid, $slug, $name];
    }

    public function orderBump(?string $sessionUuid, string $slug, bool $accepted): void
    {
        $this->calls[] = ['orderBump', $sessionUuid, $slug, $accepted];
    }

    public function journeyCompleted(
        ?string $sessionUuid,
        bool $anyOrderPlaced,
        int $orderValueCents,
        int $paidTotalCents,
        ?string $paymentMethod,
        array $orderReferences,
        ?string $opportunityId,
    ): void {
        $this->calls[] = [
            'journeyCompleted',
            $sessionUuid,
            $anyOrderPlaced,
            $orderValueCents,
            $paidTotalCents,
            $paymentMethod,
            $orderReferences,
            $opportunityId,
        ];
    }
}
