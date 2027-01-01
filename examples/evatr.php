<?php

declare(strict_types=1);

/**
 * Confirms a foreign VAT ID through eVATR; with name and city, qualified.
 *
 * Usage: php examples/evatr.php <vat-id> [<company name> <city>]
 */

use GoSuccess\VatId\Bzst\Company;
use GoSuccess\VatId\Bzst\Evatr;
use GoSuccess\VatId\Bzst\EvatrStatus;
use GoSuccess\VatId\VatId;

$requester = require __DIR__ . '/bootstrap.php';
assert($requester === null || $requester instanceof VatId);

if ($requester === null) {
    fwrite(STDERR, "Set VAT_ID_REQUESTER to your German VAT ID first.\n");

    exit(1);
}

$company = isset($argv[2], $argv[3]) ? new Company($argv[2], $argv[3]) : null;
$confirmation = new Evatr($requester)->confirm(VatId::parse($argv[1] ?? 'ATU12345678'), $company);

$status = $confirmation->status;
$outcome = match (true) {
    $confirmation->isValid() => 'valid',
    // Malformed, not allocated, not valid yet, no longer valid.
    in_array($status, [EvatrStatus::Code0005, EvatrStatus::Code0012, EvatrStatus::Code2003, EvatrStatus::Code2001, EvatrStatus::Code2002, EvatrStatus::Code2006], true) => 'not valid',
    // eVATR did not judge the VAT ID: an outage, a wrong request or a code this package does not know.
    default => 'could not be checked',
};
printf("%s (%s): %s\n", $status instanceof EvatrStatus ? $status->value : $status, $confirmation->category()->value, $outcome);

if ($status instanceof EvatrStatus) {
    echo $status->message(), "\n";
}

foreach (['name' => $confirmation->name, 'street' => $confirmation->street, 'postal code' => $confirmation->postalCode, 'city' => $confirmation->city] as $field => $comparison) {
    if ($comparison !== null) {
        printf("%s: %s\n", $field, $comparison->name);
    }
}
