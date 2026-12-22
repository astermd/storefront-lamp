<?php

declare(strict_types=1);

/* Core file — part of the AsterMD storefront core. Local edits are lost when core is updated. */

namespace AsterMD\Storefront\Payment\Nmi;

/**
 * The default {@see NmiHttpClient}: a plain cURL POST/GET.
 *
 * NMI's v5 API takes a raw JSON body and answers with one, so nothing beyond
 * a bare HTTP call is needed — unlike the vendored Vrio and CheckoutChamp
 * clients, there is no request-signing or query-string-authentication step to
 * reproduce. Never installed under the test environment; see
 * {@see NmiRefusingTransport} for that fence.
 */
final class NmiCurlClient implements NmiHttpClient
{
    public function send(NmiRequest $request): NmiResponse
    {
        $handle = curl_init($request->url);

        if ($handle === false) {
            return new NmiResponse(null, null, 'curl_init failed');
        }

        $headerLines = [];
        foreach ($request->headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        if ($request->body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $request->body);
        }

        $body = curl_exec($handle);

        if ($body === false) {
            $error = curl_error($handle);

            return new NmiResponse(null, null, $error !== '' ? $error : 'Unknown transport failure.');
        }

        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);

        return new NmiResponse($status, is_string($body) ? $body : null);
    }
}
