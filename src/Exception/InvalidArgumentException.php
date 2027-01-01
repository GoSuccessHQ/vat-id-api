<?php

declare(strict_types=1);

namespace GoSuccess\VatId\Exception;

/**
 * An argument the library refuses before any request, e.g. a malformed VAT ID.
 */
final class InvalidArgumentException extends \InvalidArgumentException implements VatIdException {}
