<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Emr;

use AsterMD\Sdk\AsterMDClient;
use AsterMD\Storefront\Support\OperatorLog;
use Psr\Http\Client\ClientInterface;

/**
 * {@see VerificationGateway} over the SDK's `verification()` resource.
 *
 * Bound when `features.emr_verify_email` or `features.emr_verify_address` is
 * on, and each check runs only under its own switch; the other answers "could
 * not determine". Every failure here is an **info** line rather than a
 * warning, because an organisation without the grant answers 403 "You do not
 * have permission to perform this action" to every call, and an alert an
 * operator is told to expect is an alert they learn to ignore (`[20.10]`). It is also why every `\Throwable` is caught: a
 * verification outage must degrade the form, never the order (`[20.1]`).
 *
 * Nothing about the buyer reaches the log. The email being checked is the
 * argument, and an API error message can quote its own input, so the log line
 * carries the exception class and the status code and not the message —
 * the same shape {@see \AsterMD\Storefront\Forms\EmrLeadGateway} uses for
 * exactly this reason.
 *
 * The client is built on first use rather than in the constructor, so a
 * deployment with the flag on and credentials missing still renders checkout.
 */
final class EmrVerificationGateway implements VerificationGateway
{
    /**
     * One answer per address, for the life of this request.
     *
     * The verdict is read twice — once to validate the checkout form, and once
     * to say what was verified on the order that follows it — and without this
     * the buyer waits for two round trips to learn the same thing. Keyed on the
     * address and keeping the null verdict as well, because "the check could
     * not run" is an answer and asking again inside one request will not
     * produce a better one.
     *
     * @var array<string, ?bool>
     */
    private array $emailVerdicts = [];

    /**
     * The same, for addresses: read when the treatment sync reports what was
     * verified, and kept for the request for the same reason.
     *
     * @var array<string, ?bool>
     */
    private array $addressVerdicts = [];

    /** The provider's verdict for a deliverable address. */
    private const string EMAIL_VALID = 'valid';

    /** The provider's verdict for an undeliverable one; anything else — `unknown` included — is inconclusive. */
    private const string EMAIL_INVALID = 'invalid';

    private ?AsterMDClient $client = null;

    public function __construct(
        private readonly ClientFactory $clients,
        private readonly OperatorLog $log,
        private readonly ?ClientInterface $httpClient = null,
        private readonly bool $checksEmail = true,
        private readonly bool $checksAddress = true,
    ) {
    }

    /**
     * Whether the provider believes mail sent here would arrive.
     *
     * The SDK documents three verdicts and is explicit that `unknown` also
     * covers the provider being rate-limited, so it is mapped to null — "could
     * not determine" — rather than to false. A buyer whose provider was busy
     * must not be told their email address is wrong.
     */
    public function emailIsDeliverable(string $email): ?bool
    {
        if (!$this->checksEmail) {
            return null;
        }

        if (array_key_exists($email, $this->emailVerdicts)) {
            return $this->emailVerdicts[$email];
        }

        try {
            $result = $this->client()->verification()->verifyEmail($email)->data()['result'] ?? null;
        } catch (\Throwable $e) {
            $this->unavailable('email', $e);

            return $this->emailVerdicts[$email] = null;
        }

        return $this->emailVerdicts[$email] = match (is_string($result) ? strtolower(trim($result)) : '') {
            self::EMAIL_VALID => true,
            self::EMAIL_INVALID => false,
            default => null,
        };
    }

    /**
     * The provider's `valid` flag for an address, as it answers it.
     *
     * Anything but a literal boolean is null -- "could not determine" --
     * because a missing flag is not a verdict, and reporting false for it
     * would record a check that failed when none ran.
     */
    public function addressIsDeliverable(string $address): ?bool
    {
        if (!$this->checksAddress) {
            return null;
        }

        if (array_key_exists($address, $this->addressVerdicts)) {
            return $this->addressVerdicts[$address];
        }

        try {
            $valid = $this->client()->verification()->verifyAddress($address)->data()['valid'] ?? null;
        } catch (\Throwable $e) {
            $this->unavailable('address', $e);

            return $this->addressVerdicts[$address] = null;
        }

        return $this->addressVerdicts[$address] = is_bool($valid) ? $valid : null;
    }

    /**
     * The provider's normalised form of an address, for offering back to the
     * buyer as a correction.
     *
     * An address the provider rejects returns null alongside one it could not
     * look at, because the return shape has no third state to say them apart
     * and neither may block an order. What this method is for is the case it
     * can express: a real address, spelled the way the carrier spells it.
     *
     * @return array<string, string>|null
     */
    public function normaliseAddress(string $address): ?array
    {
        if (!$this->checksAddress) {
            return null;
        }

        try {
            $data = $this->client()->verification()->verifyAddress($address)->data();
        } catch (\Throwable $e) {
            $this->unavailable('address', $e);

            return null;
        }

        $formatted = $data['formatted_address'] ?? null;

        if (($data['valid'] ?? null) !== true || !is_string($formatted) || trim($formatted) === '') {
            return null;
        }

        return ['formatted_address' => trim($formatted)];
    }

    public function isEnabled(): bool
    {
        return $this->checksEmail || $this->checksAddress;
    }

    /** Records a check that could not be run, naming which one and why, and never what was checked. */
    private function unavailable(string $check, \Throwable $e): void
    {
        $this->log->info('verification.unavailable', [
            'check' => $check,
            'exception' => $e::class,
            'status' => $e->getCode(),
        ]);
    }

    private function client(): AsterMDClient
    {
        return $this->client ??= $this->clients->create($this->httpClient);
    }
}
