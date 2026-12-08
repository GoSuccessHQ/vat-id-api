<?php

declare(strict_types=1);

/**
 * Refreshes the snapshots in resources/specs from the services: the VIES
 * specification, the eVATR specification and eVATR's status messages, which
 * EvatrStatus ships. The weekly spec-drift workflow runs it and fails when a
 * snapshot changed, so a change at the BZSt or the Commission is noticed.
 */

use GoSuccess\VatId\Exception\TransportException;
use GoSuccess\VatId\Http\CurlHttpClient;
use GoSuccess\VatId\Http\Method;
use GoSuccess\VatId\Http\Request;
use GoSuccess\VatId\Http\Response;

require __DIR__ . '/../vendor/autoload.php';

$sources = [
    'vies.yaml' => 'https://ec.europa.eu/assets/taxud/vow-information/swagger_publicVAT.yaml',
    'evatr.json' => 'https://api.evatr.vies.bzst.de/api-docs',
    'evatr-statusmeldungen.json' => 'https://api.evatr.vies.bzst.de/v1/info/statusmeldungen',
];

/**
 * Objects with their keys sorted, lists in their order: eVATR serves the keys
 * of its specification in an order that changes from request to request
 * (observed 2026-11-02), which is no change of the specification.
 */
function canonical(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }

    $value = array_map(canonical(...), $value);

    if (!array_is_list($value)) {
        ksort($value, SORT_STRING);
    }

    return $value;
}

/**
 * The answer of a source, asked up to three times: a connection that times out
 * or a 5xx answer is the service's bad moment (eVATR did not answer the runner
 * within 10 seconds on 2026-12-07), not a change of the specification.
 *
 * @param non-empty-string $url
 */
function fetch(CurlHttpClient $http, string $url): Response
{
    $attempts = 3;

    for ($attempt = 1; ; $attempt++) {
        try {
            $response = $http->send(new Request(Method::Get, $url, ['Accept' => 'application/json, application/yaml, */*']));

            if ($response->statusCode < 500 || $attempt === $attempts) {
                return $response;
            }

            $reason = "HTTP {$response->statusCode}";
        } catch (TransportException $exception) {
            if ($attempt === $attempts) {
                throw $exception;
            }

            $reason = $exception->getMessage();
        }

        fwrite(STDERR, "{$url}: {$reason}; attempt {$attempt} of {$attempts}, retrying\n");
        sleep(15 * $attempt);
    }
}

$http = new CurlHttpClient(timeout: 60.0, connectTimeout: 30.0);

foreach ($sources as $file => $url) {
    $response = fetch($http, $url);

    if (!$response->isSuccessful) {
        fwrite(STDERR, "{$url}: HTTP {$response->statusCode}\n");

        exit(1);
    }

    // Line endings as committed (.gitattributes: eol=lf); VIES serves CRLF.
    $body = str_replace("\r\n", "\n", $response->body);

    if (str_ends_with($file, '.json')) {
        // Pretty and stable, so a diff shows what changed; the build stamp of eVATR's version is dropped.
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        if (is_array($decoded) && is_array($decoded['info'] ?? null)) {
            unset($decoded['info']['version']);
        }

        $body = json_encode(canonical($decoded), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    file_put_contents(__DIR__ . "/../resources/specs/{$file}", $body);
    echo "{$file}\n";
}
