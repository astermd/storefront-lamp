<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment\Nmi;

/**
 * Writes every NMI request and response to a file, **verbatim**.
 *
 * The counterpart to {@see \AsterMD\Storefront\Payment\Stripe\StripeWireLog}
 * and the other two providers' own wire logs. Every request carries this
 * deployment's **private API key** in its `Authorization` header, and a
 * fresh-card request's body carries NMI's one-time payment token rather than
 * a raw PAN — not cardholder data, but still worth the same guard rails as
 * the other transcripts:
 *
 * - it is off by default, and only `app.debug.wire_log` turns it on;
 * - `bin/console config:validate` reports it as an error rather than a warning;
 * - it writes under `storage/`, which is gitignored.
 *
 * The decorator returns the inner response untouched, so behaviour with the
 * log on and off is identical.
 */
final class NmiWireLog implements NmiHttpClient
{
    public function __construct(
        private readonly NmiHttpClient $inner,
        private readonly string $logFile,
    ) {
    }

    public function send(NmiRequest $request): NmiResponse
    {
        $startedAt = microtime(true);
        $response = $this->inner->send($request);

        $this->write([
            'at' => gmdate('c'),
            'ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'request' => [
                'method' => $request->method,
                'url' => $request->url,
                'headers' => $request->headers,
                'body' => self::decodeIfJson($request->body),
            ],
            'response' => [
                'status' => $response->statusCode,
                'transport_error' => $response->transportError,
                'body' => self::decodeIfJson($response->body),
            ],
        ]);

        return $response;
    }

    private static function decodeIfJson(?string $body): mixed
    {
        if ($body === null || $body === '') {
            return null;
        }

        $decoded = json_decode($body, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $body;
    }

    /** @param array<string, mixed> $entry */
    private function write(array $entry): void
    {
        try {
            $directory = dirname($this->logFile);
            if (!is_dir($directory)) {
                @mkdir($directory, 0o775, true);
            }

            $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($line !== false) {
                @file_put_contents($this->logFile, $line . "\n", FILE_APPEND | LOCK_EX);
            }
        } catch (\Throwable) {
            // Intentionally ignored, on the same terms as every other wire log:
            // a debugging aid that could take a checkout down would be a worse
            // bug than whatever it was switched on to find.
        }
    }
}
