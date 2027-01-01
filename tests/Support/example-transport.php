<?php

declare(strict_types=1);

/**
 * Prepended to an example (auto_prepend_file): answers its requests with
 * EXAMPLE_HTTP_STATUS and EXAMPLE_BODY instead of calling the service.
 */

use GoSuccess\VatId\Http\CurlHttpClient;
use GoSuccess\VatId\Http\HttpClient;
use GoSuccess\VatId\Http\Request;
use GoSuccess\VatId\Http\Response;

require __DIR__ . '/../../vendor/autoload.php';

$transport = new class implements HttpClient {
    public function send(#[SensitiveParameter] Request $request): Response
    {
        return new Response((int) getenv('EXAMPLE_HTTP_STATUS'), (string) getenv('EXAMPLE_BODY'));
    }
};

class_alias($transport::class, CurlHttpClient::class);
