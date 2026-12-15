<?php

declare(strict_types=1);

/**
 * Refreshes the snapshots in resources/specs from the services: the VIES
 * specification, the eVATR specification and eVATR's status messages, which
 * EvatrStatus ships. The weekly spec-drift workflow runs it and fails when a
 * snapshot changed, so a change at the BZSt or the Commission is noticed. It
 * exits with 2 when a service answered with different versions.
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

/**
 * A source's answer as committed: LF line endings (.gitattributes: eol=lf;
 * VIES serves CRLF) and, for JSON, pretty with sorted keys and without the
 * build stamp of eVATR's version, so a diff shows what changed.
 *
 * @param non-empty-string $url
 */
function snapshot(string $file, string $url): string
{
    // A client of its own for each request: a reused connection would reach
    // the same server behind the service's load balancer every time.
    $response = fetch(new CurlHttpClient(timeout: 60.0, connectTimeout: 30.0, persistentConnections: false), $url);

    if (!$response->isSuccessful) {
        fwrite(STDERR, "{$url}: HTTP {$response->statusCode}\n");

        exit(1);
    }

    $body = str_replace("\r\n", "\n", $response->body);

    if (!str_ends_with($file, '.json')) {
        return $body;
    }

    $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

    if (is_array($decoded) && is_array($decoded['info'] ?? null)) {
        unset($decoded['info']['version']);
    }

    return json_encode(canonical($decoded), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
}

/**
 * Each source is asked several times: eVATR served two versions of its status
 * messages side by side from different servers (observed 2026-12-15, a
 * quarter to half of the answers still the earlier one). Requests in quick
 * succession reached the same server, so the samples are a few seconds apart.
 * Such a source keeps its committed snapshot and the run fails with its own
 * message instead of reporting a change.
 */
$samples = 10;
$pause = 3;
$mixed = [];

foreach ($sources as $file => $url) {
    $versions = [];

    for ($sample = 1; $sample <= $samples; $sample++) {
        if ($sample > 1) {
            sleep($pause);
        }

        $body = snapshot($file, $url);
        $versions[$body] = ($versions[$body] ?? 0) + 1;
    }

    if (count($versions) > 1) {
        $mixed[] = $file;
        $committed = $versions[(string) file_get_contents(__DIR__ . "/../resources/specs/{$file}")] ?? 0;
        fwrite(STDERR, "{$url}: " . count($versions) . " different versions in {$samples} answers, {$committed} of them as committed; the service is not consistent, so {$file} is left unchanged\n");

        continue;
    }

    file_put_contents(__DIR__ . "/../resources/specs/{$file}", array_key_first($versions));
    echo "{$file}\n";
}

if ($mixed !== []) {
    exit(2);
}
