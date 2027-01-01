<?php

declare(strict_types=1);

namespace GoSuccess\VatId\Tests\Unit\Exception;

use Closure;
use GoSuccess\VatId\Bzst\Company;
use GoSuccess\VatId\Bzst\Evatr;
use GoSuccess\VatId\ClientOptions;
use GoSuccess\VatId\Exception\InvalidArgumentException;
use GoSuccess\VatId\Exception\VatIdException;
use GoSuccess\VatId\Tests\Support\MockHttpClient;
use GoSuccess\VatId\VatId;
use GoSuccess\VatId\Vies\Trader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(InvalidArgumentException::class)]
final class InvalidArgumentExceptionTest extends TestCase
{
    /**
     * @param Closure(): object $action
     */
    #[DataProvider('invalidArguments')]
    public function testIsCaughtAsVatIdExceptionAndAsTheNativeClass(Closure $action): void
    {
        try {
            $action();
            self::fail('No exception.');
        } catch (VatIdException $exception) {
            self::assertInstanceOf(\InvalidArgumentException::class, $exception);
        }
    }

    /**
     * @return iterable<string, array{Closure(): object}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'unknown country' => [static fn(): object => VatId::parse('US123456789')];
        yield 'malformed number' => [static fn(): object => VatId::parse('DE1')];
        yield 'invalid UTF-8' => [static fn(): object => VatId::parse("DE\xFF123456789")];
        yield 'no German requester' => [static fn(): object => new Evatr(httpClient: new MockHttpClient())->confirm(VatId::parse('ATU12345678'))];
        yield 'blank company detail' => [static fn(): object => new Company(' ', 'Wien')];
        yield 'blank trader detail' => [static fn(): object => new Trader(name: '')];
        yield 'negative timeout' => [static fn(): object => new ClientOptions(timeout: -1.0)];
        yield 'negative retries' => [static fn(): object => new ClientOptions(maxRetries: -1)];
        yield 'blank user agent' => [static fn(): object => new ClientOptions(userAgent: ' ')];
        yield 'control character in the user agent' => [static fn(): object => new ClientOptions(userAgent: "a\nb")];
    }
}
