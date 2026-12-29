<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment\Nmi;

/**
 * The channel's NMI credentials, as `theme:sync` copied them from the EMR's
 * `payment_processor.config` (provider name `nmi`).
 *
 * Shaped after {@see \AsterMD\Storefront\Payment\Stripe\StripeCredentials}:
 * the private key authenticates every server-side call and must never leave
 * this process, while the public key exists to be put on the page for NMI's
 * own tokenization component. `$sandbox` is informational only — the host to
 * call is always `$apiBase`, never derived from the flag — and
 * `$webhookSigningKey` is deliberately not read here: webhooks are the sales
 * service's concern, not the storefront's.
 *
 * `$apiBase` is stored already normalised to `{...}/api/v5`, by the same rule
 * the sales service applies to the same config value, so every caller in this
 * adapter gets one answer regardless of which of the shapes an operator typed
 * into the EMR (`https://sandbox.nmi.com`, `.../api`, `.../api/v5`, a trailing
 * slash or not).
 */
final class NmiCredentials implements \JsonSerializable
{
    public function __construct(
        private readonly string $privateApiKey,
        public readonly string $publicKey,
        public readonly string $apiBase,
        public readonly ?string $processorId = null,
    ) {
    }

    /** @param array<string, mixed> $config the channel's `payment_processor.config` */
    public static function fromChannelConfig(array $config): self
    {
        $secret = trim((string) ($config['private_api_key'] ?? ''));
        if ($secret === '') {
            throw new \InvalidArgumentException('The payment processor configuration carries no private_api_key.');
        }

        $public = trim((string) ($config['public_key'] ?? ''));
        if ($public === '') {
            throw new \InvalidArgumentException('The payment processor configuration carries no public_key.');
        }

        $endpoint = trim((string) ($config['api_endpoint'] ?? ''));
        if ($endpoint === '') {
            throw new \InvalidArgumentException('The payment processor configuration carries no usable api_endpoint.');
        }

        $processorId = trim((string) ($config['processor_id'] ?? ''));

        return new self($secret, $public, self::normalizeBase($endpoint), $processorId === '' ? null : $processorId);
    }

    /**
     * `{endpoint}/api/v5`, however the endpoint was typed.
     *
     * The same normalisation the sales service applies to this same
     * configuration value, so both sides resolve one NMI host from one
     * stored string: strip a trailing slash, strip a trailing `/v5`, strip
     * the slash that leaves again, append `/api` unless it is already there,
     * then append `/v5`. `https://sandbox.nmi.com` with no `/api` must still
     * resolve, which is why the `/api` check is conditional rather than
     * assumed absent.
     */
    private static function normalizeBase(string $endpoint): string
    {
        $base = rtrim($endpoint, '/');

        if (str_ends_with($base, '/v5')) {
            $base = rtrim(substr($base, 0, -3), '/');
        }

        if (!str_ends_with($base, '/api')) {
            $base .= '/api';
        }

        return $base . '/v5';
    }

    /**
     * The private key, for the one caller that builds the client.
     *
     * A method rather than a public property so it does not appear in an
     * object dump the way a promoted public readonly would — the same
     * treatment {@see \AsterMD\Storefront\Payment\Stripe\StripeCredentials::secretKey()}
     * gives Stripe's secret key.
     */
    public function secretKey(): string
    {
        return $this->privateApiKey;
    }

    /** @return array<string, ?string> */
    public function __debugInfo(): array
    {
        return [
            'publicKey' => $this->publicKey,
            'apiBase' => $this->apiBase,
            'processorId' => $this->processorId,
            'privateApiKey' => '[REDACTED]',
        ];
    }

    /** @return array<string, ?string> */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /** @return array<string, ?string> */
    public function __serialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * Refuses to rebuild credentials from a serialised copy, on the same
     * terms as {@see \AsterMD\Storefront\Payment\Stripe\StripeCredentials::__unserialize()}:
     * the copy has no key in it, and an object that looks complete and
     * authenticates with nothing fails at the first payment instead of here.
     *
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('NmiCredentials cannot be restored from a serialised copy: the private key is deliberately not in it.');
    }
}
