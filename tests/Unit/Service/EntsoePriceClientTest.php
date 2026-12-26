<?php

declare(strict_types=1);

namespace Tests\Unit\Service;

use App\Service\EntsoePriceClient;
use App\Service\EntsoePriceParser;
use App\Service\EntsoeTemporaryFailure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EntsoePriceClientTest extends TestCase
{
    private const PUBLICATION = <<<'XML'
        <Publication_MarketDocument>
          <TimeSeries>
            <Period>
              <timeInterval><start>2026-12-11T00:00Z</start><end>2026-12-11T00:15Z</end></timeInterval>
              <resolution>PT15M</resolution>
              <Point><position>1</position><price.amount>50</price.amount></Point>
            </Period>
          </TimeSeries>
        </Publication_MarketDocument>
        XML;

    private const UPSTREAM_TIMEOUT = 'An unexpected error occurred: Response was not reached because connect timeout error occurred.';

    /** @var list<array{string, int}> */
    private array $requests = [];

    /** @var list<array{int, int, int, int}> */
    private array $retries = [];

    public function testRetriesBothReportedFailuresAndReturnsPricesForTheSameRequest(): void
    {
        $prices = $this->fetch([
            self::response(599),
            self::response(400, self::acknowledgement(self::UPSTREAM_TIMEOUT)),
            self::response(200, self::PUBLICATION),
        ]);

        self::assertCount(1, $prices);
        self::assertSame(0.05, $prices[0]['price_eur_kwh']);
        self::assertSame(15, $prices[0]['resolution_min']);
        self::assertSame([[2, 5, 599, 0], [3, 15, 400, 0]], $this->retries);

        $request = [
            'https://example.test/api?securityToken=test&documentType=A44&contract_MarketAgreement.type=A01'
            . '&in_Domain=10YBE----------2&out_Domain=10YBE----------2&periodStart=202612110000&periodEnd=202612130000',
            12,
        ];
        self::assertSame([$request, $request, $request], $this->requests);
    }

    public function testSuccessOnFirstAttemptDoesNotWait(): void
    {
        self::assertCount(1, $this->fetch([self::response(200, self::PUBLICATION)]));
        self::assertCount(1, $this->requests);
        self::assertSame([], $this->retries);
    }

    #[DataProvider('temporaryFailures')]
    public function testRetriesTemporaryFailures(int $status, int $errno): void
    {
        self::assertCount(1, $this->fetch([
            self::response($status, errno: $errno),
            self::response(200, self::PUBLICATION),
        ]));
        self::assertCount(2, $this->requests);
        self::assertSame([[2, 5, $status, $errno]], $this->retries);
    }

    /** @return iterable<string, array{int, int}> */
    public static function temporaryFailures(): iterable
    {
        foreach ([408, 500, 502, 503, 504] as $status) {
            yield "HTTP {$status}" => [$status, 0];
        }

        yield 'cURL timeout' => [0, CURLE_OPERATION_TIMEDOUT];
        yield 'cURL connection failure' => [0, CURLE_COULDNT_CONNECT];
        yield 'cURL interrupted successful response' => [200, CURLE_RECV_ERROR];
        yield 'cURL truncated successful response' => [200, CURLE_PARTIAL_FILE];
    }

    #[DataProvider('exhaustedFailures')]
    public function testStopsAfterThreeAttemptsAndReportsTheLastError(int $status, string $body, int $errno, string $message): void
    {
        $this->assertFetchFails([
            self::response(599),
            self::response(599),
            self::response($status, $body, $errno),
        ], $message, EntsoeTemporaryFailure::class);

        self::assertCount(3, $this->requests);
        self::assertSame([[2, 5, 599, 0], [3, 15, 599, 0]], $this->retries);
    }

    /** @return iterable<string, array{int, string, int, string}> */
    public static function exhaustedFailures(): iterable
    {
        yield 'HTTP 599' => [599, '', 0, 'Erreur API ENTSO-E (HTTP 599): réponse non-2xx'];
        yield 'upstream timeout' => [
            400, self::acknowledgement(self::UPSTREAM_TIMEOUT), 0, 'Erreur API ENTSO-E (HTTP 400): ' . self::UPSTREAM_TIMEOUT,
        ];
        yield 'cURL timeout' => [0, '', CURLE_OPERATION_TIMEDOUT, 'Erreur API ENTSO-E (HTTP 0): cURL error'];
    }

    public function testPermanentFailureAfterARetryRemainsPermanent(): void
    {
        $this->assertFetchFails([
            self::response(599),
            self::response(401),
        ], 'Erreur API ENTSO-E (HTTP 401): réponse non-2xx');

        self::assertSame([[2, 5, 599, 0]], $this->retries);
    }

    #[DataProvider('permanentFailures')]
    public function testFailsImmediatelyOnOtherErrors(int $status, string $body, int $errno, string $message): void
    {
        $this->assertFetchFails([self::response($status, $body, $errno)], $message);

        self::assertCount(1, $this->requests);
        self::assertSame([], $this->retries);
    }

    /** @return iterable<string, array{int, string, int, string}> */
    public static function permanentFailures(): iterable
    {
        yield 'other HTTP 400' => [
            400, self::acknowledgement('Invalid period'), 0, 'Erreur API ENTSO-E (HTTP 400): Invalid period',
        ];
        foreach ([401, 403, 429, 501] as $status) {
            yield "HTTP {$status}" => [$status, '', 0, "Erreur API ENTSO-E (HTTP {$status}): réponse non-2xx"];
        }

        yield 'invalid URL' => [0, '', CURLE_URL_MALFORMAT, 'Erreur API ENTSO-E (HTTP 0): cURL error'];
        yield 'invalid XML' => [200, 'not XML', 0, 'ENTSO-E: XML invalide.'];
        yield 'no data' => [200, self::acknowledgement('No matching data'), 0, 'ENTSO-E: No matching data'];
    }

    /**
     * @param list<array{ok: bool, status: int, body: string, curl_errno: int, error: string}> $responses
     * @return list<array{period_start: DateTimeImmutable, resolution_min: int, price_eur_kwh: float}>
     */
    private function fetch(array $responses): array
    {
        $client = new EntsoePriceClient(
            get: function (string $url, int $timeout) use (&$responses): array {
                $this->requests[] = [$url, $timeout];

                return array_shift($responses) ?? self::fail('Unexpected HTTP request');
            },
            parser: new EntsoePriceParser(),
            apiUrl: 'https://example.test/api',
            securityToken: 'test',
            biddingZone: '10YBE----------2',
            waitBeforeRetry: function (int $attempt, int $delay, int $status, int $errno): void {
                $this->retries[] = [$attempt, $delay, $status, $errno];
            },
            timeout: 12,
        );

        return array_values($client->fetchDayAheadPrices(
            new DateTimeImmutable('2026-12-11T01:00:00+01:00'),
            new DateTimeImmutable('2026-12-13T01:00:00+01:00'),
        ));
    }

    /** @param list<array{ok: bool, status: int, body: string, curl_errno: int, error: string}> $responses */
    private function assertFetchFails(array $responses, string $expected, string $exceptionClass = RuntimeException::class): void
    {
        try {
            $this->fetch($responses);
            self::fail('Expected the import to fail');
        } catch (RuntimeException $exception) {
            self::assertSame($exceptionClass, $exception::class);
            self::assertSame($expected, $exception->getMessage());
        }
    }

    /** @return array{ok: bool, status: int, body: string, curl_errno: int, error: string} */
    private static function response(int $status, string $body = '', int $errno = 0): array
    {
        return [
            'ok' => $status >= 200 && $status < 300 && $errno === 0,
            'status' => $status,
            'body' => $body,
            'curl_errno' => $errno,
            'error' => $errno === 0 ? '' : 'cURL error',
        ];
    }

    private static function acknowledgement(string $text): string
    {
        return '<Acknowledgement_MarketDocument><Reason><text>' . $text . '</text></Reason></Acknowledgement_MarketDocument>';
    }
}
