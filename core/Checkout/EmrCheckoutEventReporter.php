<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Checkout;

use AsterMD\Sdk\AsterMDClient;
use AsterMD\Sdk\Enum\CheckoutEvent;
use AsterMD\Sdk\Exception\ApiException;
use AsterMD\Storefront\Emr\ClientFactory;
use AsterMD\Storefront\Emr\VerificationGateway;
use AsterMD\Storefront\Payment\PaymentCredential;
use AsterMD\Storefront\Payment\PaymentDescriptor;
use AsterMD\Storefront\Repository\EventRepository;
use AsterMD\Storefront\Repository\OrderRepository;
use AsterMD\Storefront\Support\CardScrubber;
use AsterMD\Storefront\Support\OperatorLog;
use Psr\Http\Client\ClientInterface;

/**
 * {@see CheckoutEventReporter} over the EMR's checkout-event funnel and the
 * local `events` table.
 *
 * **This is a swallow-and-log boundary**, the pattern
 * {@see \AsterMD\Storefront\Forms\LeadWriter} established: tracking, analytics
 * and reporting must never break the storefront (`[20.1]`, `[10.26]`), while
 * payment and eligibility must stop the buyer. An order that was charged is
 * not un-charged because the EMR did not hear about it, so every method here
 * catches everything, returns nothing, and leaves the checkout path unable to
 * branch on the result.
 *
 * **Two destinations, and they are not redundant.** Every `update()` overwrites
 * `event` on the session's first checkout-event record — the one the visit's
 * `create()` opened — so a decline followed by a success leaves only the
 * success. The detail events' creates add records of their own and never move
 * it. That is fine for
 * the EMR's own funnel reporting and useless as an audit trail, which is why
 * `[18.1]`'s trail is the local `events` table — append-only, and the only
 * place a decline that was later retried successfully can still be read.
 *
 * **The local row is written whatever the analytics flag says, and whether or
 * not there is a session to file it under.** `[18.1]`'s trail is the
 * storefront's own record rather than analytics, and an analytics-off
 * deployment has no session uuid at all — so a guard that skipped the local
 * write along with the EMR call meant no `checkout.*` row was ever written on
 * exactly the deployment this class is bound un-flagged to serve. What such a
 * row is filed under is {@see self::NO_SESSION}, which is the absence recorded
 * literally rather than an identifier invented to fill a column (`[20.8]`).
 *
 * **The visit event has to come first.** `update()` throws `NotFoundException`
 * when no `create()` preceded it, so the funnel is opened on the checkout
 * render rather than on submit. A journey that somehow reaches an order event
 * without one loses that event; it is logged and nothing else happens.
 *
 * **Dollars are converted here and nowhere else.** The EMR documents floats
 * and accepts an integer cents value verbatim — a recorded `order_value: 12000`
 * was stored as `12000` — so a skipped conversion silently multiplies every
 * reported order by a hundred and nothing downstream complains.
 * {@see Totals::dollars()} is the one-way exit, applied at this boundary only
 * and pinned by its own test.
 *
 * **A failure never logs the provider's message.** The SDK builds it from the
 * EMR's own `message` field, and this payload carries an order's totals and
 * references; the exception class and status code answer the questions an
 * outage actually raises and cannot carry provider-supplied free text
 * (`[20.6]`).
 */
final class EmrCheckoutEventReporter implements CheckoutEventReporter
{
    /**
     * What the local trail files a checkout under when there is no analytics
     * session to file it under.
     *
     * Empty rather than a placeholder word, because `events.session_uuid` is
     * NOT NULL and an invented value would be indistinguishable from a real
     * identifier to anyone reading the table later. Nothing is ever reported
     * to the EMR under it -- the EMR half is skipped entirely when there is no
     * session -- so it cannot become the synthetic identifier `[20.8]` forbids.
     */
    private const string NO_SESSION = '';

    /**
     * What an import with no browser behind it is attributed to.
     *
     * A product token rather than a browser string, because that is what it
     * is: a server telling the EMR that this order reached it from a sweep
     * rather than from a buyer's device. The endpoint requires the header and
     * the SDK refuses an empty one, so there has to be an answer, and naming a
     * browser nobody used would be the wrong one.
     */
    private const string STOREFRONT_AGENT = 'AsterMD-Storefront';

    private ?AsterMDClient $client = null;

    /** @var \Closure(): ?string the visitor's own user agent, for the treatment sync's attribution */
    private readonly \Closure $userAgent;

    /** @var \Closure(): ?string the buyer's email, resolved lazily so this class never holds journey state */
    private readonly \Closure $buyerEmail;

    /** @var \Closure(): ?string the buyer's delivery address as one line, resolved the same way */
    private readonly \Closure $buyerAddress;

    /**
     * @param \Closure(): ?string $utmSource the journey's first-touch source, resolved lazily so this class never holds journey state
     * @param string $currency sent on the create; the EMR merges rather than replaces, so it survives every later update
     * @param bool $reportToEmr whether the EMR half runs at all; the local trail is written either way
     * @param (\Closure(): ?string)|null $userAgent injected so a test does not read the ambient request
     * @param ?VerificationGateway $verification asked what it already established, not asked to establish anything
     * @param (\Closure(): ?string)|null $buyerEmail the journey's buyer, resolved on use because the journey is request-scoped
     * @param (\Closure(): ?string)|null $buyerAddress the journey's delivery address, for the same reason
     */
    public function __construct(
        private readonly ClientFactory $clients,
        private readonly EventRepository $events,
        private readonly OrderRepository $orders,
        private readonly OperatorLog $log,
        private readonly \Closure $utmSource,
        private readonly string $currency = 'USD',
        private readonly bool $reportToEmr = true,
        private readonly ?ClientInterface $httpClient = null,
        ?\Closure $userAgent = null,
        private readonly ?VerificationGateway $verification = null,
        ?\Closure $buyerEmail = null,
        ?\Closure $buyerAddress = null,
    ) {
        $this->buyerEmail = $buyerEmail ?? static fn (): ?string => null;
        $this->buyerAddress = $buyerAddress ?? static fn (): ?string => null;

        $this->userAgent = $userAgent ?? static function (): ?string {
            // The SDK forwards this verbatim so the import is attributed to the
            // buyer's device rather than to this server, and asks the consuming
            // application for it because it has no request of its own. This
            // runs inside the request that placed the order, so the ambient
            // value is that buyer's.
            $agent = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));

            return $agent === '' ? null : $agent;
        };
    }

    public function checkoutVisited(?string $sessionUuid, Totals $totals): void
    {
        $this->record($sessionUuid, 'checkout.visited', [
            'subtotal_cents' => $totals->subtotalCents,
            'total_cents' => $totals->totalCents,
        ]);

        if ($sessionUuid === null) {
            return;
        }

        $this->send($sessionUuid, 'checkout_visited', function (AsterMDClient $client) use ($sessionUuid, $totals): void {
            $client->checkoutEvents()->create($sessionUuid, self::money($totals) + ['currency' => $this->currency]);
        });
    }

    /**
     * Sent through the create endpoint, not the update one: the update answers
     * 404 for a session with no checkout record yet, and a checkout whose
     * `checkout_visited` never landed is exactly where that happens.
     */
    public function addedShippingInfo(?string $sessionUuid, Totals $totals, ?string $productId): void
    {
        $this->record($sessionUuid, 'checkout.shipping_added', ['total_cents' => $totals->totalCents]);

        if ($sessionUuid === null) {
            return;
        }

        $payload = $this->detailPayload($totals, $productId);

        $this->send($sessionUuid, CheckoutEvent::AddedShippingInfo->value, static function (AsterMDClient $client) use ($sessionUuid, $payload): void {
            $client->checkoutEvents()->create($sessionUuid, $payload, CheckoutEvent::AddedShippingInfo);
        });
    }

    /** Through the create endpoint for the reason {@see self::addedShippingInfo()} gives. */
    public function addedPaymentInfo(?string $sessionUuid, Totals $totals, ?string $productId, string $paymentMethod): void
    {
        $this->record($sessionUuid, 'checkout.payment_added', [
            'total_cents' => $totals->totalCents,
            'payment_method' => $paymentMethod,
        ]);

        if ($sessionUuid === null) {
            return;
        }

        $payload = $this->detailPayload($totals, $productId) + array_filter(
            ['payment_method' => self::emrPaymentMethod($paymentMethod)],
            static fn (?string $value): bool => $value !== null,
        );

        $this->send($sessionUuid, CheckoutEvent::AddedPaymentInfo->value, static function (AsterMDClient $client) use ($sessionUuid, $payload): void {
            $client->checkoutEvents()->create($sessionUuid, $payload, CheckoutEvent::AddedPaymentInfo);
        });
    }

    /**
     * What both detail events carry: the total the buyer is looking at, its
     * currency, and the product when a line names one — a blank `product_id`
     * would be a claim about a product that does not exist.
     *
     * Only a 24-hex object id is sent. The create endpoint answers anything
     * else with a 500 and records nothing, so a catalog line carrying a
     * placeholder id would cost the whole event rather than one field.
     *
     * @return array<string, float|string>
     */
    private function detailPayload(Totals $totals, ?string $productId): array
    {
        $payload = ['order_total' => Totals::dollars($totals->totalCents), 'currency' => $this->currency];

        if ($productId !== null && preg_match('/^[a-f\d]{24}$/i', $productId) === 1) {
            $payload['product_id'] = $productId;
        }

        return $payload;
    }

    /** @param list<string> $orderReferences */
    public function orderPlaced(?string $sessionUuid, Totals $totals, string $paymentMethod, array $orderReferences, ?PaymentDescriptor $payment = null): void
    {
        $this->record($sessionUuid, 'checkout.order_placed', [
            'references' => implode(',', $orderReferences),
            'total_cents' => $totals->totalCents,
            'payment_method' => $paymentMethod,
        ]);

        if ($sessionUuid === null) {
            return;
        }

        $this->send($sessionUuid, 'order_placed', function (AsterMDClient $client) use ($sessionUuid, $totals, $paymentMethod, $orderReferences, $payment): void {
            $client->checkoutEvents()->update($sessionUuid, CheckoutEvent::OrderPlaced, self::money($totals) + [
                'payment_method' => $paymentMethod,
                'currency' => $this->currency,
                'provider_order_id' => $orderReferences,
            ] + self::paymentBlock($payment));
        });

        $this->treatmentsSynced($sessionUuid, $orderReferences, $payment);
    }

    public function orderDeclined(
        ?string $sessionUuid,
        Totals $totals,
        string $paymentMethod,
        ?string $reference,
        string $reason,
        ?PaymentDescriptor $payment = null,
    ): void {
        // The reason is the provider's own buyer-safe text and is recorded
        // because a decline the buyer retried past is otherwise unanswerable
        // from either system: the EMR's single record has been overwritten by
        // the success, and no order row exists for a charge that never landed.
        //
        // It is scrubbed on the way in. `events.payload` is durable and
        // `reason` is not a key {@see OperatorLog::redact()} names, so a
        // gateway that put a card number inside its own sentence would
        // otherwise write one to a table (`[15.8]`).
        $this->record($sessionUuid, 'checkout.order_declined', [
            'reference' => $reference,
            'total_cents' => $totals->totalCents,
            'payment_method' => $paymentMethod,
            'reason' => CardScrubber::scrub($reason),
        ]);

        if ($sessionUuid === null) {
            return;
        }

        $this->send($sessionUuid, 'order_declined', function (AsterMDClient $client) use ($sessionUuid, $totals, $paymentMethod, $reference, $payment): void {
            $client->checkoutEvents()->update($sessionUuid, CheckoutEvent::OrderDeclined, self::money($totals) + [
                'payment_method' => $paymentMethod,
                'currency' => $this->currency,
                'provider_order_id' => $reference === null ? [] : [$reference],
            ] + self::paymentBlock($payment));
        });
    }

    /**
     * The `payment` key, or no key at all.
     *
     * An empty object would assert a payment method nothing observed, and this
     * field is optional on the EMR's side — the caller that has no card is the
     * caller that has nothing to say about one.
     *
     * @return array{payment?: array<string, mixed>}
     */
    private static function paymentBlock(?PaymentDescriptor $payment): array
    {
        return $payment === null ? [] : ['payment' => $payment->toArray()];
    }

    /**
     * One line on `[18.1]`'s local trail, written whether or not this journey
     * has an analytics session and whether or not the EMR half runs at all.
     *
     * {@see EventRepository::append()} swallows its own failures, so an
     * unwritable audit line cannot reach the buyer from here either.
     *
     * @param array<string, mixed> $payload
     */
    private function record(?string $sessionUuid, string $name, array $payload): void
    {
        $this->events->append($sessionUuid ?? self::NO_SESSION, $name, $payload);
    }

    /**
     * Tells the EMR about orders the aggregator has already charged, and stamps
     * what it returns onto the local rows.
     *
     * This is the order path the architecture settled: the storefront charges
     * at the aggregator, then the EMR learns of the order. It sits inside the
     * same swallow as everything else here, which is exactly why the stamp
     * matters — an order the provider charged but the EMR never learned of is
     * the set of rows whose `treatment_reference` is still null, and a later
     * reconciliation sweep has nothing else to find them by (`[18.1]`).
     *
     * **The answer is read, not discarded.** It carries the EMR's own
     * treatment id, which `[19.2]` and `[19.9]` say the order record holds;
     * see {@see self::treatmentIdentifierIn()} for the shape and
     * {@see self::stampTreatmentReference()} for what happens when it cannot
     * be read.
     *
     * **Called from two places, deliberately.** `[17.2]` batches the whole
     * journey's orders at the receipt, and that call is the one `[18.1]`'s
     * taxonomy names. The checkout also calls it with the single order it just
     * placed, which `[17.3]` warns against on the grounds that doing both
     * duplicates records — and that grounds does not hold against this EMR.
     * Measured: four calls from an empty channel, including a repeat of one
     * order id and then a two-id batch, left **one** treatment record, with the
     * references accumulating in place. The session is the key.
     *
     * So doing both is free, and it buys something real: `[17.8]`'s
     * abandonment gap is that a buyer who closes the browser mid-upsell never
     * reaches the receipt and their treatment is never reported. Syncing at
     * checkout means the *prescription* order — the one a clinician has to see
     * — is reported the moment it is charged, and only the optional add-ons
     * wait for the receipt.
     *
     * An empty batch is not sent: the endpoint answers 400 for it ("No
     * suborders found in any of the provided orders"), which would be a warning
     * line about nothing.
     *
     * **The local trail row is the one row here that is conditional on the
     * call having happened.** Every other event on the trail records something
     * the *storefront* did and is written whatever the analytics flag says;
     * this one records something the *EMR* was told, and a row asserting that
     * on a deployment whose EMR half is switched off, or after a sync that
     * failed, would be false. The failure has its own line
     * (`checkout.treatment_sync_failed`) instead.
     *
     * **Each order is described from its own row** ({@see TreatmentOrder}): a
     * Vrio or CheckoutChamp order says what was bought, any other is its
     * reference alone.
     *
     * **A failure is an error, not a warning.** The buyer has paid and no
     * treatment exists. The EMR's own code goes with it -- a fixed identifier,
     * never the free-text message (`[20.6]`) -- because most refusals here are
     * about the order's details and no retry fixes those. The null left on the
     * row is what `emr:reconcile` retries from.
     *
     * @param list<string> $orderReferences
     */
    public function treatmentsSynced(?string $sessionUuid, array $orderReferences, ?PaymentDescriptor $payment = null): void
    {
        if ($sessionUuid === null || !$this->reportToEmr || $orderReferences === []) {
            return;
        }

        $rows = $this->orderRows($orderReferences);
        $orders = array_map(
            static fn (string $reference, ?array $row): string|array => TreatmentOrder::entry($reference, $row),
            $orderReferences,
            $rows,
        );
        $userAgent = $this->userAgentFor($rows);
        $utmSource = ($this->utmSource)();
        $paymentBlock = $payment?->toArray();
        $verification = $this->verificationBlock();

        // The body the SDK is about to POST, in the order it assembles it
        // (vendor/astermd/sdk Treatments::sync): the one place the request
        // itself can be read when the EMR's answer does not explain itself.
        $this->log->block('/treatments/sync', array_filter([
            'session_id' => $sessionUuid,
            'order_ids' => $orders,
            'utm_source' => $utmSource,
            'payment' => $paymentBlock,
            'verification' => $verification,
            'headers' => ['User-Agent' => $userAgent],
        ], static fn (mixed $v): bool => $v !== null));

        try {
            $response = $this->client()->treatments()->sync(
                $sessionUuid,
                $orders,
                $userAgent,
                $utmSource,
                $paymentBlock,
                $verification,
            );
        } catch (\Throwable $e) {
            $this->log->error('checkout.treatment_sync_failed', [
                'session' => $sessionUuid,
                'references' => $orderReferences,
                'orders' => count($orderReferences),
                'exception' => $e::class,
                'status' => $e->getCode(),
                'code' => self::errorCodeIn($e),
            ]);

            return;
        }

        $this->record($sessionUuid, 'checkout.treatments_synced', [
            'references' => implode(',', $orderReferences),
            'orders' => count($orderReferences),
        ]);

        $treatment = self::treatmentIdentifierIn($response);

        foreach ($orderReferences as $reference) {
            $this->stampTreatmentReference($reference, $treatment ?? $reference);
        }
    }

    /**
     * The local row behind each reference, null where there is none.
     *
     * A read that fails is logged and answered as null rather than thrown:
     * this runs after the charge, and the reference can still be sent.
     *
     * @param list<string> $orderReferences
     * @return list<array<string, mixed>|null>
     */
    private function orderRows(array $orderReferences): array
    {
        return array_map(function (string $reference): ?array {
            try {
                return $this->orders->findByReference($reference);
            } catch (\Throwable $e) {
                $this->log->error('checkout.treatment_order_unreadable', [
                    'reference' => $reference,
                    'exception' => $e::class,
                    'status' => $e->getCode(),
                ]);

                return null;
            }
        }, $orderReferences);
    }

    /**
     * The EMR's fixed error code, such as `treatments.purchase.missing`, or
     * null when the answer carries none.
     *
     * Matched by shape: the same field holds free text on other answers, and
     * that never reaches the log.
     */
    private static function errorCodeIn(\Throwable $error): ?string
    {
        if (!$error instanceof ApiException) {
            return null;
        }

        $errors = $error->envelope()['error'] ?? null;
        $first = is_array($errors) ? ($errors[0] ?? null) : null;
        $code = is_array($first) ? ($first['message'] ?? null) : null;

        return is_string($code) && preg_match('/^[a-z_]+(\.[a-z_]+)+$/', $code) === 1 ? $code : null;
    }

    /**
     * The `User-Agent` this import is attributed to.
     *
     * Required and non-empty: the SDK throws on an empty one, and that throw
     * would be caught by the swallow around the call above and reported as a
     * warning line -- the sync would stop happening and nothing would say why.
     *
     * Three answers, in order of how close each is to the buyer. The ambient
     * request is the buyer's own device and is right whenever there is a
     * request. The order row holds the same value, kept from the request that
     * placed it, and is what the receipt batch and the reconciliation sweep
     * read -- neither has a request of its own. The storefront's own token is
     * the honest last answer: it says this import came from the server, which
     * by then it did.
     *
     * @param list<array<string, mixed>|null> $rows
     */
    private function userAgentFor(array $rows): string
    {
        $ambient = trim((string) (($this->userAgent)() ?? ''));

        if ($ambient !== '') {
            return $ambient;
        }

        foreach ($rows as $row) {
            $stored = trim((string) ($row['user_agent'] ?? ''));

            if ($stored !== '') {
                return $stored;
            }
        }

        return self::STOREFRONT_AGENT;
    }

    /**
     * What this storefront has actually verified about the buyer, one key
     * per check.
     *
     * **A key is sent only for a check that ran.** `address` is the
     * provider's verdict either way -- true when it resolved the address,
     * false when it did not -- and is left out when the check could not run,
     * because false would assert a failure nobody observed. A journey with
     * nothing to report sends no `verification` key at all.
     *
     * **`email` is sent only when true.** A false email verdict refuses the
     * order at checkout ({@see BuyerValidator}), so one reaching here would
     * mean the verdict changed between two reads, and that is not a fact
     * about the buyer. `emailIsDeliverable()` answers null when the check
     * could not run, which on a credential without the verification grant is
     * the common case rather than the rare one. The gateway memoises both
     * checks, so this second read costs no round trip in the checkout
     * request.
     *
     * @return array{email?: bool, address?: bool}|null
     */
    private function verificationBlock(): ?array
    {
        if ($this->verification === null || !$this->verification->isEnabled()) {
            return null;
        }

        $block = [];

        $email = trim((string) (($this->buyerEmail)() ?? ''));
        if ($email !== '' && $this->verification->emailIsDeliverable($email) === true) {
            $block['email'] = true;
        }

        $address = trim((string) (($this->buyerAddress)() ?? ''));
        if ($address !== '') {
            $verdict = $this->verification->addressIsDeliverable($address);
            if ($verdict !== null) {
                $block['address'] = $verdict;
            }
        }

        return $block === [] ? null : $block;
    }

    public function upsellOffered(?string $sessionUuid, string $slug, string $name, ?string $productId = null): void
    {
        $this->upsellEvent($sessionUuid, 'offered', CheckoutEvent::UpsellOffered, $slug, $name, $productId);
    }

    public function upsellAccepted(?string $sessionUuid, string $slug, string $name, ?string $productId = null): void
    {
        $this->upsellEvent($sessionUuid, 'accepted', CheckoutEvent::UpsellAccepted, $slug, $name, $productId);
    }

    public function upsellDeclined(?string $sessionUuid, string $slug, string $name, ?string $productId = null): void
    {
        $this->upsellEvent($sessionUuid, 'declined', CheckoutEvent::UpsellDeclined, $slug, $name, $productId);
    }

    /**
     * `[27.13]`, on the local trail alone.
     *
     * Two event names rather than one with a boolean in the payload, because
     * `[18.1]`'s trail is read by name: "which bumps did buyers withdraw" is a
     * question about a `checkout.*` name, and a flag inside a JSON column is not
     * something the trail can be grouped by.
     *
     * The slug reaches the durable row as the opaque reference
     * {@see EventRepository::productReferences()} substitutes for it — a real
     * one is the drug and its strength, and a bump is a product like any other.
     * Grouping by product survives that; the drug name does not appear.
     */
    public function orderBump(?string $sessionUuid, string $slug, bool $accepted): void
    {
        $this->record($sessionUuid, $accepted ? 'checkout.bump_accepted' : 'checkout.bump_withdrawn', [
            'slug' => $slug,
        ]);
    }

    /**
     * `[17.5]`'s final funnel event.
     *
     * The EMR keeps one checkout-event record per session and every `update()`
     * overwrites it, so this is the state that record is left in — which is why
     * the figures here, not the ones the placement reported, are the ones the
     * EMR ends up holding. The placement reports the total it quoted, because
     * that is all it knows at the moment it reports; a discrepancy is only
     * measurable afterwards, and by the time this fires the order rows carry
     * the debit.
     *
     * `payment_method` and `opportunity_id` are omitted rather than sent empty
     * when there is nothing to send. The EMR accepts a fixed set of payment
     * methods and an absent key is a fact it can read; `''` is a value it
     * cannot, and `[20.8]`'s prohibition on inventing an identifier applies to
     * the CRM link for the same reason it applies to the session.
     *
     * @param list<string> $orderReferences
     */
    public function journeyCompleted(
        ?string $sessionUuid,
        bool $anyOrderPlaced,
        int $orderValueCents,
        int $paidTotalCents,
        ?string $paymentMethod,
        array $orderReferences,
        ?string $opportunityId,
    ): void {
        $event = $anyOrderPlaced ? CheckoutEvent::OrderPlaced : CheckoutEvent::OrderDeclined;

        $this->record($sessionUuid, 'checkout.completed', [
            'event' => $event->value,
            'references' => implode(',', $orderReferences),
            'order_value_cents' => $orderValueCents,
            'paid_total_cents' => $paidTotalCents,
            'payment_method' => $paymentMethod,
            'opportunity_id' => $opportunityId,
        ]);

        if ($sessionUuid === null) {
            return;
        }

        $payload = [
            'order_value' => Totals::dollars($orderValueCents),
            'order_total' => Totals::dollars($paidTotalCents),
            'currency' => $this->currency,
            'provider_order_id' => $orderReferences,
        ];

        $emrPaymentMethod = self::emrPaymentMethod($paymentMethod);
        if ($emrPaymentMethod !== null) {
            $payload['payment_method'] = $emrPaymentMethod;
        }

        if ($opportunityId !== null) {
            $payload['opportunity_id'] = $opportunityId;
        }

        $this->send($sessionUuid, $event->value, static function (AsterMDClient $client) use ($sessionUuid, $event, $payload): void {
            $client->checkoutEvents()->update($sessionUuid, $event, $payload);
        });
    }

    /**
     * One offer's fate, on both destinations (`[16.7]`).
     *
     * The local row is unconditional for the reason {@see self::record()}
     * gives — `[18.1]`'s trail is the storefront's own record, and the
     * deployment this class is bound un-flagged to serve has no session uuid at
     * all — while the EMR half needs the session it keys the funnel on.
     *
     * **The two destinations are told different amounts, deliberately.** The
     * EMR is the clinical system and `[16.7]` gives it the identifier and the
     * name. The durable local row gets neither verbatim: an offer names the
     * product it was made for, a real slug is the drug and its strength, and
     * `[20.14]` keeps that off a table keyed by `session_uuid` that outlives
     * the request. The name is not passed at all, and the slug arrives as the
     * opaque reference {@see EventRepository::productReferences()} substitutes
     * for it, which is still enough to ask which offers were declined.
     *
     * **The EMR's `product_id` is its own product id, never the slug.** The
     * EMR reads the field as an object id and refuses the whole update for
     * anything else, so a slug there costs the event outright -- and with it
     * the record the EMR uses to tell an upsell's order apart from another
     * product mapped to the same provider offer. Only a 24-hex id is sent, for
     * {@see self::detailPayload()}'s reason; without one the event still goes,
     * carrying the name alone.
     */
    private function upsellEvent(?string $sessionUuid, string $outcome, CheckoutEvent $event, string $slug, string $name, ?string $productId): void
    {
        $this->record($sessionUuid, 'checkout.upsell_' . $outcome, [
            'slug' => $slug,
        ]);

        if ($sessionUuid === null) {
            return;
        }

        $payload = ['product_name' => $name];

        if ($productId !== null && preg_match('/^[a-f\d]{24}$/i', $productId) === 1) {
            $payload['product_id'] = $productId;
        }

        $this->send($sessionUuid, $event->value, static function (AsterMDClient $client) use ($sessionUuid, $event, $payload): void {
            $client->checkoutEvents()->update($sessionUuid, $event, $payload);
        });
    }

    /**
     * Records the EMR's own treatment identifier against one local order,
     * falling back to the provider's reference when it cannot be read.
     *
     * `[19.2]` says the order record carries the EMR treatment reference and
     * `[19.9]` says it is written back when the sync succeeds, and the id is
     * in the answer the EMR has already given: `data()[0]['_id']`, on a
     * response this class used to discard. Reading it is what makes the column
     * hold what its name says.
     *
     * **The fallback is the part that must not be lost.** Whatever is written,
     * the invariant the whole reconciliation predicate rests on is that null
     * means "the EMR was never told" — never "told, and the answer was a shape
     * we did not expect". A sync the EMR accepted is a sync that happened, so
     * an unreadable body still clears the signal, using the identifier both
     * systems already share. `[21.8]`'s sweep is therefore unchanged by this.
     *
     * **The value is not unique per order, by design.** Recorded: one session's
     * orders accumulate into a single treatment record, with every provider
     * reference listed under `external_refs.vrio`, so a batch of two orders
     * stamps the same treatment id on both rows. That is the truth about the
     * EMR's model rather than a collision, and nothing queries this column by
     * value.
     */
    private function stampTreatmentReference(string $orderReference, string $treatmentReference): void
    {
        try {
            $row = $this->orders->findByReference($orderReference);
            if ($row !== null) {
                $this->orders->markTreatmentSynced($row['id'], $treatmentReference);
            }
        } catch (\Throwable $e) {
            $this->log->warning('checkout.treatment_stamp_failed', [
                'reference' => $orderReference,
                'exception' => $e::class,
                'status' => $e->getCode(),
            ]);
        }
    }

    /**
     * The EMR treatment id out of a sync response, or null when the body does
     * not carry a usable one.
     *
     * **`data()` is a list, not an object**, and that is recorded rather than
     * inferred: the sync envelope's `data` holds one element per treatment
     * record and the id lives at `data()[0]['_id']`. An earlier written summary
     * of the same recording flattened the record's fields to top-level paths;
     * reading them that way returns null on every order and does it silently,
     * with no error anywhere. Hence the index, and hence the test that pins the
     * flattened shape as one this must refuse.
     *
     * Anything that is not a non-empty string is refused rather than cast. An
     * `_id` arriving as a number or an object is not an identifier, and writing
     * a cast of one would record a value no later lookup could use while
     * reporting success.
     */
    private static function treatmentIdentifierIn(\AsterMD\Sdk\Response $response): ?string
    {
        $first = $response->data()[0] ?? null;

        if (!is_array($first)) {
            return null;
        }

        $id = $first['_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * One EMR call, with the boundary's whole contract applied to it.
     *
     * @param \Closure(AsterMDClient): void $call
     */
    private function send(string $sessionUuid, string $event, \Closure $call): void
    {
        if (!$this->reportToEmr) {
            return;
        }

        try {
            $call($this->client());
        } catch (\Throwable $e) {
            $this->log->warning('checkout.event_report_failed', [
                'session' => $sessionUuid,
                'event' => $event,
                'exception' => $e::class,
                'status' => $e->getCode(),
            ]);
        }
    }

    /**
     * The EMR's `payment_method` for what the order row recorded.
     *
     * The order row holds the credential's kind (`card|token|stored_instrument|
     * order_reference`), which is how the charge was authorised, not how the
     * buyer paid; the EMR accepts only `apple_pay|google_pay|card|paypal` and
     * answers 400 for anything else. Every kind this storefront produces is a
     * card (`[15.4c]`). A value that is already in the EMR's vocabulary passes
     * through, and anything unrecognised is omitted rather than sent invalid.
     */
    private static function emrPaymentMethod(?string $recorded): ?string
    {
        return match ($recorded) {
            'apple_pay', 'google_pay', 'paypal' => $recorded,
            PaymentCredential::KIND_CARD,
            PaymentCredential::KIND_TOKEN,
            PaymentCredential::KIND_STORED_INSTRUMENT,
            PaymentCredential::KIND_ORDER_REFERENCE => 'card',
            default => null,
        };
    }

    /**
     * The two money fields, in the decimal dollars the EMR documents.
     *
     * `order_value` is the order before the discount and `order_total` is what
     * the buyer paid, which is the EMR's own before/after-adjustment split.
     * This theme prices all-inclusive (`[13.35]`), so there is no tax or
     * shipping line between them — the only difference is the promotion.
     *
     * @return array{order_value: float, order_total: float}
     */
    private static function money(Totals $totals): array
    {
        return [
            'order_value' => Totals::dollars($totals->subtotalCents),
            'order_total' => Totals::dollars($totals->totalCents),
        ];
    }

    private function client(): AsterMDClient
    {
        return $this->client ??= $this->clients->create($this->httpClient);
    }
}
