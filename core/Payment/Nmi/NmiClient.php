<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment\Nmi;

/**
 * The thin REST client this adapter talks through — NMI's v5 counterpart to
 * {@see \AsterMD\VrioClient\API} and {@see \AsterMD\CheckoutChampClient\API},
 * written here rather than vendored because no published NMI client package
 * exists for this storefront to depend on.
 *
 * Authentication is the private key as the raw `Authorization` header value,
 * with no `Bearer` prefix — NMI's own documented scheme, confirmed against
 * the sandbox by the team's NMI playground session, and different from every
 * other provider wired into this storefront.
 */
final class NmiClient
{
    public function __construct(
        private readonly NmiCredentials $credentials,
        private readonly NmiHttpClient $transport,
    ) {
    }

    /** `POST /payments/sale` — charge now. */
    public function sale(array $body): NmiResponse
    {
        return $this->post('/payments/sale', $body);
    }

    /** `POST /payments/auth` — reserve, settled later by `sales`. */
    public function auth(array $body): NmiResponse
    {
        return $this->post('/payments/auth', $body);
    }

    /**
     * `GET /payments/{id}` — read back a transaction already placed.
     *
     * Used for the duplicate-safety check the NMI playground recorded
     * ("don't retry blindly after a timeout; GET the payment first") and as
     * the credentials-reachability read behind {@see \AsterMD\Storefront\Payment\Nmi\NmiAdapter::ping()}.
     * Not yet exercised against the live sandbox from this session — see
     * that method's docblock.
     */
    public function get(string $transactionId): NmiResponse
    {
        return $this->send('GET', '/payments/' . rawurlencode($transactionId), null);
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): NmiResponse
    {
        return $this->send('POST', $path, (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function send(string $method, string $path, ?string $body): NmiResponse
    {
        $request = new NmiRequest($method, $this->credentials->apiBase . $path, [
            'Authorization' => $this->credentials->secretKey(),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], $body);

        return $this->transport->send($request);
    }
}
