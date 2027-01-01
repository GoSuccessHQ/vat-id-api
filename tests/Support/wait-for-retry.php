<?php

declare(strict_types=1);

/**
 * Sends a request that is answered with 503 and then 200, and prints a line per
 * attempt. Usage: php wait-for-retry.php <delay in seconds>
 */

use GoSuccess\VatId\ClientOptions;
use GoSuccess\VatId\Http\Connection;
use GoSuccess\VatId\Http\HttpClient;
use GoSuccess\VatId\Http\Request;
use GoSuccess\VatId\Http\Response;

require __DIR__ . '/../../vendor/autoload.php';

$delay = (float) ($argv[1] ?? 0);
$transport = new class implements HttpClient {
    private int $attempts = 0;

    public function send(#[SensitiveParameter] Request $request): Response
    {
        echo 'attempt ', ++$this->attempts, "\n";

        return new Response($this->attempts === 1 ? 503 : 200, '{}');
    }
};

new Connection('https://example.test', new ClientOptions(maxRetries: 1, retryBaseDelay: $delay, maxRetryDelay: $delay), $transport)->get('/status');
