# Changelog

## Unreleased

### Fixed

- Every exception of the package can be caught as `VatIdException`, as
  documented: an invalid argument, such as a malformed VAT ID, now throws
  `Exception\InvalidArgumentException`. It extends PHP's own
  `InvalidArgumentException`, so code that catches that one keeps working.
- `Evatr::statusMessages()` reads a message with a category this package does
  not know as `StatusCategory::Unknown` instead of refusing the whole list.
- An answer with an impossible calendar date (e.g. `2026-02-30`) throws a
  `SerializationException` instead of returning a shifted date.
- The documentation of `timeout: 0.0` names the limit that remains: a request
  without any data for 60 seconds is aborted, also while waiting for the answer.
- A retry delay of more than about 4,295 seconds is waited in full instead of
  wrapping around to almost nothing.
- The eVATR example says "could not be checked" instead of "not valid" when
  eVATR did not judge the VAT ID, e.g. during an outage.
- `VatId::parse()` drops typographic dashes (e.g. the en dash) like the hyphen.

## 0.3.0

### Changed

- **Breaking:** `EvatrStatus::httpStatus()` returns `?int` again, as up to
  0.2.1: null where the BZSt names no HTTP status, currently `evatr-0001`. Code
  that relies on the `int` of 0.2.2 has to handle null. The return type stays
  nullable from now on, even if every code names an HTTP status again.
- `EvatrStatus` follows eVATR's status messages of 2026-12-28, which withdrew
  the change of 2026-12-08: `evatr-0001` has no HTTP status, and the German
  message of `evatr-2008` reads "liegt einer Besonderheit vor". Confirmations
  are not affected; they are read by their code alone.

### Fixed

- The weekly spec-drift check tells a service that answers with different
  versions side by side from a changed specification.

## 0.2.2

### Changed

- `EvatrStatus` follows eVATR's status messages of 2026-12-08: `evatr-0001`
  now has HTTP status 200, and the German message of `evatr-2008` reads
  "liegt eine Besonderheit vor".
- `EvatrStatus::httpStatus()` returns `int` instead of `?int`, since every
  code now names an HTTP status. Code that checks for null keeps working.

### Fixed

- The weekly spec-drift check retries a source that does not answer (a
  timeout or a 5xx answer) instead of failing on a passing outage.

## 0.2.1

### Fixed

- The weekly spec-drift check no longer fails when eVATR serves the keys of
  its specification in another order; the snapshots are written with sorted
  keys. Nothing changes for code that uses the package.

## 0.2.0

### Added

- `Confirmation::$response` and `ViesCheck::$response`: the answer of eVATR
  and VIES unchanged (`Http\Response` with status, headers and body), e.g. to
  archive the record that proves a qualified confirmation.
- `ApiException::$response` (and its subclasses) and
  `SerializationException::$response`: the answer behind a failure, when one
  arrived.

### Changed

- `Confirmation` and `ViesCheck` take the new `$response` as their last,
  required constructor argument. Code that only reads them is not affected.

## 0.1.0

- First release: VIES checks and status, eVATR simple and qualified
  confirmations, `VatId` value object.
