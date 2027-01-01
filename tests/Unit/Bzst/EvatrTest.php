<?php

declare(strict_types=1);

namespace GoSuccess\VatId\Tests\Unit\Bzst;

use GoSuccess\VatId\Bzst\Company;
use GoSuccess\VatId\Bzst\Comparison;
use GoSuccess\VatId\Bzst\Evatr;
use GoSuccess\VatId\Bzst\EvatrStatus;
use GoSuccess\VatId\Bzst\StatusCategory;
use GoSuccess\VatId\ClientOptions;
use GoSuccess\VatId\Exception\ForbiddenException;
use GoSuccess\VatId\Exception\SerializationException;
use GoSuccess\VatId\Exception\ServerException;
use GoSuccess\VatId\Exception\TransportException;
use GoSuccess\VatId\Http\Response;
use GoSuccess\VatId\Tests\Support\MockHttpClient;
use GoSuccess\VatId\VatId;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

#[CoversNamespace('GoSuccess\VatId\Bzst')]
final class EvatrTest extends TestCase
{
    private const string REQUESTER = 'DE999888777';

    public function testSimpleConfirmationSendsBothIds(): void
    {
        $http = new MockHttpClient(new Response(200, self::fixture('valid-qualified')));

        $this->client($http)->confirm(VatId::parse('ATU12345678'));

        self::assertSame('POST', $http->requests[0]->method->value);
        self::assertSame('https://api.evatr.vies.bzst.de/v1/abfrage', $http->requests[0]->uri);
        self::assertSame(['anfragendeUstid' => self::REQUESTER, 'angefragteUstid' => 'ATU12345678'], $http->jsonBody());
    }

    public function testQualifiedConfirmationSendsTheCompany(): void
    {
        $http = new MockHttpClient(new Response(200, self::fixture('valid-qualified')));

        $this->client($http)->confirm(VatId::parse('ATU12345678'), new Company('Musterhaus GmbH & Co KG', 'musterort', 'Musterstrasse 22', '12345'));

        self::assertSame(
            ['anfragendeUstid' => self::REQUESTER, 'angefragteUstid' => 'ATU12345678', 'firmenname' => 'Musterhaus GmbH & Co KG', 'ort' => 'musterort', 'strasse' => 'Musterstrasse 22', 'plz' => '12345'],
            $http->jsonBody(),
        );
    }

    public function testRequesterPerCallOverridesTheDefault(): void
    {
        $http = new MockHttpClient(new Response(200, self::fixture('valid-qualified')));

        $this->client($http)->confirm(VatId::parse('ATU12345678'), requester: VatId::parse('DE111222333'));

        self::assertSame('DE111222333', $http->jsonBody()['anfragendeUstid']);
    }

    public function testOnlyAGermanRequesterIsAccepted(): void
    {
        $http = new MockHttpClient();

        try {
            $this->client($http)->confirm(VatId::parse('ATU12345678'), requester: VatId::parse('FR12345678901'));
            self::fail('No exception.');
        } catch (InvalidArgumentException) {
            self::assertSame(0, $http->callCount());
        }
    }

    public function testARequesterIsRequired(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Evatr(options: new ClientOptions(retryBaseDelay: 0.0), httpClient: new MockHttpClient())->confirm(VatId::parse('ATU12345678'));
    }

    public function testReadsAValidQualifiedAnswer(): void
    {
        $confirmation = $this->client(new MockHttpClient(new Response(200, self::fixture('valid-qualified'))))->confirm(VatId::parse('ATU12345678'));

        self::assertSame(EvatrStatus::Code0000, $confirmation->status);
        self::assertTrue($confirmation->isValid());
        self::assertSame(StatusCategory::Result, $confirmation->category());
        self::assertSame(200, $confirmation->httpStatus);
        self::assertSame('9a1b2c3d4e5f6a7b', $confirmation->id);
        self::assertSame(Comparison::Matches, $confirmation->name);
        self::assertSame(Comparison::DoesNotMatch, $confirmation->street);
        self::assertSame(Comparison::NotRequested, $confirmation->postalCode);
        self::assertSame(Comparison::NotProvided, $confirmation->city);
    }

    public function testNotAllocatedIsAResultNotAnException(): void
    {
        $confirmation = $this->client(new MockHttpClient(new Response(404, self::fixture('not-allocated'))))->confirm(VatId::parse('ATU12345678'));

        self::assertSame(EvatrStatus::Code2001, $confirmation->status);
        self::assertFalse($confirmation->isValid());
        self::assertSame(404, $confirmation->httpStatus);
        self::assertNull($confirmation->name);
    }

    public function testInputErrorIsAResult(): void
    {
        $confirmation = $this->client(new MockHttpClient(new Response(400, self::fixture('input-error'))))->confirm(VatId::parse('ATU12345678'));

        self::assertSame(EvatrStatus::Code0004, $confirmation->status);
        self::assertSame(StatusCategory::Error, $confirmation->category());
    }

    public function testServiceUnavailableIsRetriedThenReturned(): void
    {
        $body = self::fixture('unavailable');
        $http = new MockHttpClient(new Response(503, $body), new Response(503, $body), new Response(503, $body));

        $confirmation = $this->client($http)->confirm(VatId::parse('ATU12345678'));

        self::assertSame(3, $http->callCount());
        self::assertSame(EvatrStatus::Code0011, $confirmation->status);
        self::assertSame(503, $confirmation->httpStatus);
    }

    public function testUnknownStatusIsKeptRaw(): void
    {
        $confirmation = $this->client(new MockHttpClient(new Response(200, self::fixture('unknown'))))->confirm(VatId::parse('ATU12345678'));

        self::assertSame('evatr-9999', $confirmation->status);
        self::assertSame(StatusCategory::Unknown, $confirmation->category());
        self::assertFalse($confirmation->isValid());
    }

    public function testHtmlIsASerializationError(): void
    {
        $this->expectException(SerializationException::class);

        $this->client(new MockHttpClient(new Response(200, '<html>maintenance</html>')))->confirm(VatId::parse('ATU12345678'));
    }

    public function testHtmlErrorPageIsAnApiException(): void
    {
        $http = new MockHttpClient(new Response(403, '<html>Forbidden</html>'));

        $this->expectExceptionCode(403);

        $this->client($http)->confirm(VatId::parse('ATU12345678'));
    }

    public function testNanosecondTimestampIsRead(): void
    {
        $confirmation = $this->client(new MockHttpClient(new Response(200, self::fixture('valid-qualified'))))->confirm(VatId::parse('ATU12345678'));

        self::assertSame('2026-10-18T17:19:05.064073+02:00', $confirmation->requestedAt?->format('Y-m-d\TH:i:s.uP'));
    }

    public function testValidFromAndUntil(): void
    {
        $confirmation = $this->client(new MockHttpClient(new Response(200, self::fixture('expired'))))->confirm(VatId::parse('ATU12345678'));

        self::assertSame(EvatrStatus::Code2006, $confirmation->status);
        self::assertSame('2020-01-01', $confirmation->validFrom?->format('Y-m-d'));
        self::assertSame('2024-12-31', $confirmation->validUntil?->format('Y-m-d'));
    }

    public function testRequesterIsNotInExceptionsOrDebugInfo(): void
    {
        $client = $this->client(new MockHttpClient(new Response(500, 'Internal error'), new Response(500, ''), new Response(500, '')));

        self::assertStringNotContainsString('999888777', print_r($client, true));

        try {
            $client->confirm(VatId::parse('ATU12345678'));
            self::fail('No exception.');
        } catch (Throwable $exception) {
            self::assertStringNotContainsString('999888777', $exception->getMessage());
            self::assertStringNotContainsString('999888777', $exception->getTraceAsString());
        }
    }

    public function testRequesterIsNotInTraceArguments(): void
    {
        // PHP's default (and php.ini-development) keeps call arguments in traces; error trackers collect them.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $http = new MockHttpClient();
        // Thrown during the call, so its trace holds the client's frames.
        $http->onSend = static function (): never {
            throw new TransportException('down');
        };
        $client = $this->client($http);

        try {
            $client->confirm(VatId::parse('ATU12345678'));
            self::fail('No exception.');
        } catch (TransportException $exception) {
            $ownFrames = array_filter($exception->getTrace(), static fn(array $frame): bool => str_starts_with($frame['class'] ?? '', 'GoSuccess\\VatId\\') && !str_contains($frame['class'] ?? '', '\\Tests\\'));
            $arguments = print_r(array_column($ownFrames, 'args'), true);
            self::assertStringContainsString('U12345678', $arguments);
            self::assertStringNotContainsString('999888777', $arguments);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }
    }

    public function testValidButIncompleteQualifiedRequestCountsAsValid(): void
    {
        $confirmation = $this->client(new MockHttpClient(new Response(400, '{"id":"5","anfrageZeitpunkt":"2026-10-18T17:19:05+02:00","status":"evatr-0003"}')))->confirm(VatId::parse('ATU12345678'));

        self::assertSame(EvatrStatus::Code0003, $confirmation->status);
        self::assertTrue($confirmation->isValid());
    }

    public function testBlankCompanyNameOrCityIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Company('', ' ');
    }

    public function testAnErrorStatusWithoutTimestampIsStillAResult(): void
    {
        $confirmation = $this->client(new MockHttpClient(new Response(403, '{"status":"evatr-0007"}')))->confirm(VatId::parse('ATU12345678'));

        self::assertSame(EvatrStatus::Code0007, $confirmation->status);
        self::assertNull($confirmation->requestedAt);
        self::assertSame(403, $confirmation->httpStatus);
    }

    public function testAStatusOfAnotherServiceIsNoEvatrAnswer(): void
    {
        $http = new MockHttpClient(new Response(502, '{"status":"error","message":"upstream"}'), new Response(502, '{"status":"error"}'), new Response(502, '{"status":"error"}'));

        $this->expectException(ServerException::class);

        $this->client($http)->confirm(VatId::parse('ATU12345678'));
    }

    public function testUnknownComparisonLetterIsNull(): void
    {
        $confirmation = $this->client(new MockHttpClient(new Response(200, '{"anfrageZeitpunkt":"2026-10-18T17:19:05+02:00","status":"evatr-0000","ergFirmenname":"","ergOrt":"E"}')))->confirm(VatId::parse('ATU12345678'));

        self::assertTrue($confirmation->isValid());
        self::assertNull($confirmation->name);
        self::assertNull($confirmation->city);
    }

    #[DataProvider('impossibleDates')]
    public function testImpossibleDatesAreRefusedInsteadOfShifted(string $date): void
    {
        $this->expectException(SerializationException::class);
        $this->expectExceptionMessage('Field gueltigBis must be a date.');

        $this->client(new MockHttpClient(new Response(200, '{"status":"evatr-2006","gueltigBis":"' . $date . '"}')))->confirm(VatId::parse('ATU12345678'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function impossibleDates(): iterable
    {
        yield 'day after the end of the month' => ['2026-02-30'];
        yield 'leap day in a common year' => ['2026-02-29'];
        yield 'zero date' => ['0000-00-00'];
        yield 'month 13' => ['2026-13-01'];
        yield 'with a time' => ['2026-02-30T10:00:00Z'];
    }

    public function testLeapDayIsRead(): void
    {
        $confirmation = $this->client(new MockHttpClient(new Response(200, '{"status":"evatr-2006","gueltigBis":"2028-02-29"}')))->confirm(VatId::parse('ATU12345678'));

        self::assertSame('2028-02-29', $confirmation->validUntil?->format('Y-m-d'));
    }

    public function testUnknownCategoryDoesNotHideTheOtherMessages(): void
    {
        $messages = $this->client(new MockHttpClient(new Response(200, '[{"status":"evatr-0000","kategorie":"Ergebnis","meldung":"a"},{"status":"evatr-9999","kategorie":"Warnung","meldung":"b"},{"status":"evatr-9998","meldung":"c"}]')))->statusMessages();

        self::assertSame([StatusCategory::Result, StatusCategory::Unknown, StatusCategory::Unknown], array_map(static fn($message): StatusCategory => $message->category, $messages));
        self::assertSame(['a', 'b', 'c'], array_map(static fn($message): string => $message->message, $messages));
    }

    public function testListErrorsNameTheEndpoint(): void
    {
        $this->expectException(SerializationException::class);
        $this->expectExceptionMessage('statusmeldungen[0].meldung');

        $this->client(new MockHttpClient(new Response(200, '[{"status":"evatr-0000","kategorie":"Ergebnis","httpcode":200}]')))->statusMessages();
    }

    public function testReadsStatusMessagesAndMemberStates(): void
    {
        $http = new MockHttpClient(
            new Response(200, (string) file_get_contents(\dirname(__DIR__, 3) . '/resources/specs/evatr-statusmeldungen.json')),
            new Response(200, '[{"alpha2":"AT","name":"Österreich","verfuegbar":true},{"alpha2":"DE","name":"Deutschland","verfuegbar":false}]'),
        );
        $client = $this->client($http);

        $messages = $client->statusMessages();
        $states = $client->memberStates();

        self::assertSame('https://api.evatr.vies.bzst.de/v1/info/statusmeldungen', $http->requests[0]->uri);
        self::assertSame('https://api.evatr.vies.bzst.de/v1/info/eu_mitgliedstaaten', $http->requests[1]->uri);
        self::assertCount(26, $messages);
        self::assertSame('evatr-0000', $messages[0]->status);
        self::assertSame(StatusCategory::Result, $messages[0]->category);
        self::assertSame(200, $messages[0]->httpStatus);
        self::assertNull($messages[0]->field);
        self::assertSame('firmenname,ort', $messages[3]->field);
        self::assertSame(['AT', 'DE'], array_map(static fn($state): string => $state->countryCode, $states));
        self::assertSame('Österreich', $states[0]->name);
        self::assertFalse($states[1]->available);
    }

    /**
     * eVATR changed these two entries on 2026-12-08 and withdrew the change later.
     *
     * @return iterable<string, array{string, ?int, string}>
     */
    public static function statusMessageVersions(): iterable
    {
        yield 'no HTTP status for evatr-0001' => [
            '[{"status":"evatr-0001","kategorie":"Hinweis","feld":"datenschutz","meldung":"Bitte bestätigen Sie den Datenschutzhinweis."},'
            . '{"status":"evatr-2008","kategorie":"Hinweis","httpcode":200,"meldung":"liegt einer Besonderheit vor"}]',
            null,
            'liegt einer Besonderheit vor',
        ];
        yield 'HTTP status 200 for evatr-0001' => [
            '[{"status":"evatr-0001","kategorie":"Hinweis","httpcode":200,"feld":"datenschutz","meldung":"Bitte bestätigen Sie den Datenschutzhinweis."},'
            . '{"status":"evatr-2008","kategorie":"Hinweis","httpcode":200,"meldung":"liegt eine Besonderheit vor"}]',
            200,
            'liegt eine Besonderheit vor',
        ];
    }

    #[DataProvider('statusMessageVersions')]
    public function testReadsBothVersionsOfTheStatusMessages(string $body, ?int $httpStatus, string $message): void
    {
        $messages = $this->client(new MockHttpClient(new Response(200, $body)))->statusMessages();

        self::assertCount(2, $messages);
        self::assertSame('evatr-0001', $messages[0]->status);
        self::assertSame($httpStatus, $messages[0]->httpStatus);
        self::assertSame('evatr-2008', $messages[1]->status);
        self::assertSame($message, $messages[1]->message);
    }

    public function testConfirmationIsReadByItsCodeAndTheActualHttpStatus(): void
    {
        $client = $this->client(new MockHttpClient(new Response(200, '{"status":"evatr-2008"}'), new Response(200, '{"status":"evatr-0001"}')));

        $peculiarity = $client->confirm(VatId::parse('ATU12345678'));
        $privacyNotice = $client->confirm(VatId::parse('ATU12345678'));

        self::assertSame(EvatrStatus::Code2008, $peculiarity->status);
        self::assertTrue($peculiarity->isValid());
        self::assertSame(EvatrStatus::Code0001, $privacyNotice->status);
        self::assertFalse($privacyNotice->isValid());
        self::assertSame(200, $privacyNotice->httpStatus);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function answers(): iterable
    {
        yield 'valid, qualified' => [200, self::fixture('valid-qualified')];
        yield 'not allocated' => [404, self::fixture('not-allocated')];
        yield 'input error' => [400, self::fixture('input-error')];
    }

    #[DataProvider('answers')]
    public function testConfirmationCarriesTheAnswerUnchanged(int $status, string $body): void
    {
        $response = new Response($status, $body, ['content-type' => 'application/json', 'date' => 'Thu, 29 Oct 2026 10:00:00 GMT']);

        $confirmation = $this->client(new MockHttpClient($response))->confirm(VatId::parse('ATU12345678'));

        self::assertSame($response, $confirmation->response);
        self::assertSame($body, $confirmation->response->body);
        self::assertSame($status, $confirmation->response->statusCode);
        self::assertSame('application/json', $confirmation->response->header('Content-Type'));
    }

    public function testRetriedConfirmationCarriesTheLastAnswer(): void
    {
        $last = new Response(503, self::fixture('unavailable'));
        $http = new MockHttpClient(new Response(503, self::fixture('unavailable')), new Response(503, self::fixture('unavailable')), $last);

        self::assertSame($last, $this->client($http)->confirm(VatId::parse('ATU12345678'))->response);
    }

    public function testUnreadableAnswerCarriesTheResponse(): void
    {
        $response = new Response(200, '<html>maintenance</html>');

        try {
            $this->client(new MockHttpClient($response))->confirm(VatId::parse('ATU12345678'));
            self::fail('No exception.');
        } catch (SerializationException $exception) {
            self::assertSame($response, $exception->response);
        }
    }

    public function testMalformedFieldOfAnAnswerCarriesTheResponse(): void
    {
        $response = new Response(200, '{"anfrageZeitpunkt":"yesterday","status":"evatr-0000"}');

        try {
            $this->client(new MockHttpClient($response))->confirm(VatId::parse('ATU12345678'));
            self::fail('No exception.');
        } catch (SerializationException $exception) {
            self::assertSame('Field anfrageZeitpunkt must be a date.', $exception->getMessage());
            self::assertSame($response, $exception->response);
        }
    }

    public function testErrorResponseCarriesTheResponse(): void
    {
        $response = new Response(403, '<html>Forbidden</html>', ['server' => 'proxy']);

        try {
            $this->client(new MockHttpClient($response))->confirm(VatId::parse('ATU12345678'));
            self::fail('No exception.');
        } catch (ForbiddenException $exception) {
            self::assertSame($response, $exception->response);
            self::assertSame('<html>Forbidden</html>', $exception->response->body);
        }
    }

    public function testUnencodableRequestCarriesNoResponse(): void
    {
        $http = new MockHttpClient();

        try {
            $this->client($http)->confirm(VatId::parse('ATU12345678'), new Company("Muster\xFF", 'Wien'));
            self::fail('No exception.');
        } catch (SerializationException $exception) {
            self::assertNull($exception->response);
            self::assertSame(0, $http->callCount());
        }
    }

    public function testMalformedListItemCarriesTheResponse(): void
    {
        $response = new Response(200, '[{"alpha2":"AT","name":"Österreich","verfuegbar":"yes"}]');

        try {
            $this->client(new MockHttpClient($response))->memberStates();
            self::fail('No exception.');
        } catch (SerializationException $exception) {
            self::assertSame($response, $exception->response);
        }
    }

    private function client(MockHttpClient $http): Evatr
    {
        return new Evatr(VatId::parse(self::REQUESTER), new ClientOptions(retryBaseDelay: 0.0), $http);
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2) . "/Fixtures/bzst/{$name}.json");
    }
}
