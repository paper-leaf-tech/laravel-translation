<?php

namespace PaperleafTech\LaravelTranslation\Tests\Unit;

use Closure;
use Google\Service\Exception as GoogleServiceException;
use Google\Service\Sheets;
use Google\Service\Sheets\Resource\Spreadsheets;
use Google\Service\Sheets\Resource\SpreadsheetsValues;
use Google\Service\Sheets\Spreadsheet;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PaperleafTech\LaravelTranslation\Services\GoogleSheetsService;
use PaperleafTech\LaravelTranslation\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Throwable;

/**
 * The real GoogleSheetsService is the error boundary between the Google
 * client and the commands, which only catch RuntimeException. These tests
 * run the real service (the command tests replace it with a fake).
 */
class GoogleApiErrorsTest extends TestCase
{
    private const EMAIL = 'test@test-project.iam.gserviceaccount.com';

    private GoogleSheetsService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new GoogleSheetsService;
    }

    /**
     * Every public method that calls the API, each hitting the API first.
     *
     * @return array<string, array{Closure(GoogleSheetsService): mixed}>
     */
    public static function apiMethods(): array
    {
        return [
            'getSheetId' => [fn (GoogleSheetsService $s) => $s->getSheetId('Translations')],
            'getSheet' => [fn (GoogleSheetsService $s) => $s->getSheet('Translations')],
            'getSheetValues' => [fn (GoogleSheetsService $s) => $s->getSheetValues('Translations')],
            'updateSheetData' => [fn (GoogleSheetsService $s) => $s->updateSheetData('Translations', 'A1:B1', [['a', 'b']])],
            'clearSheetData' => [fn (GoogleSheetsService $s) => $s->clearSheetData('Translations', 'A1:Z')],
            'batchUpdate' => [fn (GoogleSheetsService $s) => $s->batchUpdate([['autoResizeDimensions' => []]])],
            'createSheetIfMissing' => [fn (GoogleSheetsService $s) => $s->createSheetIfMissing('Translations')],
            'getSpreadsheetUrl' => [fn (GoogleSheetsService $s) => $s->getSpreadsheetUrl('Translations')],
        ];
    }

    /**
     * Each failure the Google client can raise, and the start of the message it becomes.
     *
     * @return array<string, array{Closure(): Throwable, list<string>}>
     */
    public static function failures(): array
    {
        return [
            '403 forbidden' => [
                fn () => new GoogleServiceException('{"error":{"code":403,"message":"The caller does not have permission","status":"PERMISSION_DENIED"}}', 403),
                ['Permission denied accessing Google Sheet', 'share the spreadsheet with the service account '.self::EMAIL],
            ],
            '404 not found' => [
                fn () => new GoogleServiceException('{"error":{"code":404,"message":"Requested entity was not found.","status":"NOT_FOUND"}}', 404),
                ['Google Sheet not found', 'Current ID: test-spreadsheet-id'],
            ],
            '500 server error' => [
                fn () => new GoogleServiceException('{"error":{"code":500,"message":"Internal error encountered."}}', 500),
                ['Google Sheets API error', 'Internal error encountered.'],
            ],
            'transport failure' => [
                fn () => new ConnectException('cURL error 6: Could not resolve host: sheets.googleapis.com', new Request('GET', 'https://sheets.googleapis.com/v4/spreadsheets/test-spreadsheet-id')),
                ['Could not reach the Google Sheets API', 'Could not resolve host'],
            ],
            'revoked key (token request rejected)' => [
                fn () => new GoogleServiceException('{"error":"invalid_grant","error_description":"Invalid JWT Signature."}', 400),
                ['Could not authenticate with the service account '.self::EMAIL, 'revoked'],
            ],
            'unusable private key' => [
                fn () => new \DomainException('OpenSSL unable to validate key'),
                ['Could not authenticate with the service account '.self::EMAIL, 'private key'],
            ],
        ];
    }

    /**
     * @return iterable<string, array{Closure(GoogleSheetsService): mixed, Closure(): Throwable, list<string>}>
     */
    public static function methodFailures(): iterable
    {
        foreach (self::apiMethods() as $method => [$call]) {
            foreach (self::failures() as $failure => [$exception, $expected]) {
                yield "{$method}: {$failure}" => [$call, $exception, $expected];
            }
        }
    }

    /**
     * Give the service an API client whose every request throws $exception.
     */
    private function failingApi(Throwable $exception): void
    {
        $values = $this->createStub(SpreadsheetsValues::class);
        $spreadsheets = $this->createStub(Spreadsheets::class);

        foreach (['get', 'update', 'clear'] as $method) {
            $values->method($method)->willThrowException($exception);
        }
        foreach (['get', 'batchUpdate'] as $method) {
            $spreadsheets->method($method)->willThrowException($exception);
        }

        $this->withApi($values, $spreadsheets);
    }

    private function withApi(SpreadsheetsValues $values, Spreadsheets $spreadsheets): void
    {
        $api = $this->createStub(Sheets::class);
        $api->spreadsheets_values = $values;
        $api->spreadsheets = $spreadsheets;

        $set = fn (string $property, mixed $value) => (fn () => $this->{$property} = $value)->call($this->service);
        $set('service', $api);
        $set('spreadsheetId', 'test-spreadsheet-id');
        $set('initialized', true);
    }

    /**
     * Run $call and return the RuntimeException it throws.
     */
    private function runtimeFailure(Closure $call): RuntimeException
    {
        try {
            $call($this->service);
        } catch (RuntimeException $e) {
            return $e;
        }

        $this->fail('Expected a RuntimeException.');
    }

    /**
     * @param  Closure(GoogleSheetsService): mixed  $call
     * @param  Closure(): Throwable  $exception
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('methodFailures')]
    public function it_surfaces_every_api_failure_as_a_runtime_exception(Closure $call, Closure $exception, array $expected): void
    {
        $original = $exception();
        $this->failingApi($original);

        $e = $this->runtimeFailure($call);

        $this->assertStringStartsWith($expected[0], $e->getMessage());
        $this->assertStringContainsString($expected[1], $e->getMessage());
        $this->assertSame($original, $e->getPrevious());
    }

    #[Test]
    public function it_surfaces_a_failure_to_add_a_missing_tab(): void
    {
        $original = new GoogleServiceException('{"error":{"code":403,"message":"The caller does not have permission"}}', 403);
        $spreadsheets = $this->createStub(Spreadsheets::class);
        $spreadsheets->method('get')->willReturn(new Spreadsheet(['sheets' => []]));
        $spreadsheets->method('batchUpdate')->willThrowException($original);
        $this->withApi($this->createStub(SpreadsheetsValues::class), $spreadsheets);

        $e = $this->runtimeFailure(fn (GoogleSheetsService $s) => $s->createSheetIfMissing('Translations'));

        $this->assertStringStartsWith('Permission denied accessing Google Sheet', $e->getMessage());
        $this->assertSame($original, $e->getPrevious());
    }

    #[Test]
    public function it_falls_back_to_generic_sharing_advice_without_a_service_account_email(): void
    {
        $this->failingApi(new GoogleServiceException('{"error":{"code":403}}', 403));
        config()->set('laravel-translation.credentials_path', '/non/existent/path.json');

        $e = $this->runtimeFailure(fn (GoogleSheetsService $s) => $s->getSheetId('Translations'));

        $this->assertStringStartsWith('Permission denied accessing Google Sheet', $e->getMessage());
        $this->assertStringContainsString('You can find the service account email in your credentials JSON file', $e->getMessage());
    }

    #[Test]
    public function it_says_when_the_sheets_api_is_disabled_for_the_project(): void
    {
        $this->failingApi(new GoogleServiceException('{"error":{"code":403,"message":"Google Sheets API has not been used in project 1 before or it is disabled.","status":"PERMISSION_DENIED","details":[{"reason":"SERVICE_DISABLED"}]}}', 403));

        $e = $this->runtimeFailure(fn (GoogleSheetsService $s) => $s->getSheetId('Translations'));

        $this->assertStringStartsWith('Permission denied accessing Google Sheet', $e->getMessage());
        $this->assertStringContainsString('Google Sheets API is not enabled', $e->getMessage());
    }

    #[Test]
    public function it_does_not_swallow_programming_errors(): void
    {
        $this->failingApi(new \TypeError('a bug'));

        $this->expectException(\TypeError::class);

        $this->service->getSheetId('Translations');
    }

    #[Test]
    public function it_caches_tab_lookups_with_a_fields_mask(): void
    {
        $spreadsheets = $this->createMock(Spreadsheets::class);
        $spreadsheets->expects($this->once())->method('get')
            ->with('test-spreadsheet-id', ['fields' => 'sheets.properties(sheetId,title)'])
            ->willReturn(new Spreadsheet(['sheets' => [['properties' => ['sheetId' => 7, 'title' => 'Translations']]]]));
        $this->withApi($this->createStub(SpreadsheetsValues::class), $spreadsheets);

        $this->assertSame(7, $this->service->getSheetId('Translations'));
        $this->assertNull($this->service->getSheetId('Other'));
    }

    #[Test]
    public function refreshing_the_cache_sees_a_tab_added_or_deleted_elsewhere(): void
    {
        $spreadsheets = $this->createMock(Spreadsheets::class);
        $spreadsheets->expects($this->exactly(3))->method('get')->willReturnOnConsecutiveCalls(
            new Spreadsheet(['sheets' => []]),
            new Spreadsheet(['sheets' => [['properties' => ['sheetId' => 7, 'title' => 'Translations']]]]),
            new Spreadsheet(['sheets' => []]),
        );
        $this->withApi($this->createStub(SpreadsheetsValues::class), $spreadsheets);

        $this->assertNull($this->service->getSheetId('Translations'));
        $this->assertNull($this->service->getSheetId('Translations'), 'Served from the cache.');

        $this->service->refreshSpreadsheetCache();
        $this->assertSame(7, $this->service->getSheetId('Translations'));

        $this->service->refreshSpreadsheetCache();
        $this->assertNull($this->service->getSheetId('Translations'));
    }

    #[Test]
    public function it_fetches_a_tab_fresh_every_time(): void
    {
        $spreadsheets = $this->createMock(Spreadsheets::class);
        $spreadsheets->expects($this->exactly(2))->method('get')
            ->willReturn(new Spreadsheet(['sheets' => [['properties' => ['sheetId' => 7, 'title' => 'Translations']]]]));
        $this->withApi($this->createStub(SpreadsheetsValues::class), $spreadsheets);

        $this->service->getSheet('Translations');
        $this->service->getSheet('Translations');
    }

    /**
     * The real Google client, with only its HTTP transport mocked, so these
     * pin down what the vendor libraries actually throw.
     *
     * @param  list<Response|Closure>  $responses
     */
    private function withHttp(array $responses, bool $validKey = true): void
    {
        if ($validKey) {
            $credentials = json_decode((string) file_get_contents(__DIR__.'/../fixtures/credentials.json'), true);
            openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $credentials['private_key']);
            $path = $this->temporaryDirectory('credentials').'/credentials.json';
            file_put_contents($path, json_encode($credentials));
            config()->set('laravel-translation.credentials_path', $path);
        }

        $this->service->getClient()->setHttpClient(new GuzzleClient([
            'handler' => HandlerStack::create(new MockHandler($responses)),
            'http_errors' => false,
        ]));
    }

    private static function token(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"token","expires_in":3600,"token_type":"Bearer"}');
    }

    #[Test]
    public function the_real_client_surfaces_a_403_response_with_sharing_advice(): void
    {
        $this->withHttp([self::token(), new Response(403, ['Content-Type' => 'application/json'], '{"error":{"code":403,"message":"The caller does not have permission","status":"PERMISSION_DENIED"}}')]);

        $e = $this->runtimeFailure(fn (GoogleSheetsService $s) => $s->getSheetId('Translations'));

        $this->assertStringStartsWith('Permission denied accessing Google Sheet', $e->getMessage());
        $this->assertStringContainsString(self::EMAIL, $e->getMessage());
        $this->assertInstanceOf(GoogleServiceException::class, $e->getPrevious());
    }

    #[Test]
    public function the_real_client_surfaces_a_rejected_token_request_as_an_authentication_failure(): void
    {
        $this->withHttp([new Response(400, ['Content-Type' => 'application/json'], '{"error":"invalid_grant","error_description":"Invalid JWT Signature."}')]);

        $e = $this->runtimeFailure(fn (GoogleSheetsService $s) => $s->getSheetValues('Translations'));

        $this->assertStringStartsWith('Could not authenticate with the service account '.self::EMAIL, $e->getMessage());
        $this->assertInstanceOf(GoogleServiceException::class, $e->getPrevious());
    }

    #[Test]
    public function the_real_client_surfaces_a_network_failure(): void
    {
        $this->withHttp([fn ($request) => throw new ConnectException('cURL error 6: Could not resolve host: oauth2.googleapis.com', $request)]);

        $e = $this->runtimeFailure(fn (GoogleSheetsService $s) => $s->getSheetId('Translations'));

        $this->assertStringStartsWith('Could not reach the Google Sheets API', $e->getMessage());
        $this->assertInstanceOf(ConnectException::class, $e->getPrevious());
    }

    #[Test]
    public function the_real_client_surfaces_an_unusable_private_key(): void
    {
        // The fixture's private key is not a real key, so signing the token request fails.
        $this->withHttp([], validKey: false);

        $e = $this->runtimeFailure(fn (GoogleSheetsService $s) => $s->getSheetId('Translations'));

        $this->assertStringStartsWith('Could not authenticate with the service account '.self::EMAIL, $e->getMessage());
        $this->assertStringNotContainsString('PRIVATE KEY', $e->getMessage());
        // firebase/php-jwt 7 throws a DomainException; php-jwt 6 lets
        // openssl_sign() warn, which Laravel raises as an ErrorException.
        $this->assertThat($e->getPrevious(), $this->logicalOr(
            $this->isInstanceOf(\DomainException::class),
            $this->isInstanceOf(\ErrorException::class),
        ));
    }

    #[Test]
    public function it_surfaces_any_other_client_exception_as_a_runtime_exception(): void
    {
        // google/auth throws a plain \Exception when the token endpoint
        // answers 200 with a body that is not JSON (e.g. a captive portal).
        $original = new \Exception('Invalid JSON response');
        $this->failingApi($original);

        $e = $this->runtimeFailure(fn (GoogleSheetsService $s) => $s->getSheetId('Translations'));

        $this->assertSame("Google Sheets request failed.\nOriginal error: Invalid JSON response", $e->getMessage());
        $this->assertSame($original, $e->getPrevious());
    }

    #[Test]
    public function it_passes_a_runtime_exception_from_the_client_through_unchanged(): void
    {
        $original = new RuntimeException('Already friendly.');
        $this->failingApi($original);

        $this->assertSame($original, $this->runtimeFailure(fn (GoogleSheetsService $s) => $s->getSheetId('Translations')));
    }

    #[Test]
    public function it_does_not_translate_unrelated_php_warnings(): void
    {
        $this->failingApi(new \ErrorException('Undefined array key "x"'));

        $this->expectException(\ErrorException::class);
        $this->expectExceptionMessage('Undefined array key "x"');

        $this->service->getSheetId('Translations');
    }
}
