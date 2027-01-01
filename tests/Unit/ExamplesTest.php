<?php

declare(strict_types=1);

namespace GoSuccess\VatId\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class ExamplesTest extends TestCase
{
    #[DataProvider('evatrAnswers')]
    public function testEvatrExampleNamesTheOutcome(string $code, int $httpStatus, string $expected): void
    {
        $root = \dirname(__DIR__, 2);
        $process = proc_open(
            // 5xx answers are retried after 1 and 2 seconds; the last one counts.
            [\PHP_BINARY, '-d', "auto_prepend_file={$root}/tests/Support/example-transport.php", "{$root}/examples/evatr.php", 'ATU12345678'],
            [1 => ['pipe', 'w']],
            $pipes,
            env_vars: ['VAT_ID_REQUESTER' => 'DE999888777', 'EXAMPLE_HTTP_STATUS' => (string) $httpStatus, 'EXAMPLE_BODY' => '{"status":"' . $code . '"}'],
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame(0, proc_close($process), $output);
        self::assertStringStartsWith($expected . "\n", $output);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function evatrAnswers(): iterable
    {
        yield 'valid' => ['evatr-0000', 200, 'evatr-0000 (Ergebnis): valid'];
        yield 'valid with a peculiarity' => ['evatr-2008', 200, 'evatr-2008 (Hinweis): valid'];
        yield 'not allocated' => ['evatr-2001', 404, 'evatr-2001 (Hinweis): not valid'];
        yield 'not valid yet' => ['evatr-2002', 200, 'evatr-2002 (Hinweis): not valid'];
        yield 'no longer valid' => ['evatr-2006', 200, 'evatr-2006 (Hinweis): not valid'];
        yield 'malformed' => ['evatr-0005', 400, 'evatr-0005 (Fehler): not valid'];
        yield 'not in the scheme of the member state' => ['evatr-0012', 400, 'evatr-0012 (Fehler): not valid'];
        yield 'unknown country' => ['evatr-2003', 400, 'evatr-2003 (Fehler): not valid'];
        yield 'outage' => ['evatr-0011', 503, 'evatr-0011 (Fehler): could not be checked'];
        yield 'requester not valid' => ['evatr-2005', 404, 'evatr-2005 (Fehler): could not be checked'];
        yield 'requester not authorized' => ['evatr-0006', 403, 'evatr-0006 (Hinweis): could not be checked'];
        yield 'unknown code' => ['evatr-9999', 200, 'evatr-9999 (unknown): could not be checked'];
    }
}
