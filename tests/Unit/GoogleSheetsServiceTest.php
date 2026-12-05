<?php

namespace PaperleafTech\LaravelTranslation\Tests\Unit;

use Google\Service\Sheets;
use Google\Service\Sheets\Resource\Spreadsheets;
use Google\Service\Sheets\Resource\SpreadsheetsValues;
use Google\Service\Sheets\Spreadsheet;
use Google\Service\Sheets\ValueRange;
use PaperleafTech\LaravelTranslation\Services\GoogleSheetsService;
use PaperleafTech\LaravelTranslation\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class GoogleSheetsServiceTest extends TestCase
{
    protected GoogleSheetsService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new GoogleSheetsService;
    }

    #[Test]
    public function it_can_get_service_account_email(): void
    {
        $email = $this->service->getServiceAccountEmail();

        $this->assertNotNull($email);
        $this->assertEquals('test@test-project.iam.gserviceaccount.com', $email);
    }

    #[Test]
    public function it_can_generate_spreadsheet_url(): void
    {
        $url = $this->service->getSpreadsheetUrl();

        $this->assertEquals('https://docs.google.com/spreadsheets/d/test-spreadsheet-id/edit', $url);
    }

    #[Test]
    public function it_validates_configuration_on_initialization(): void
    {
        config()->set('laravel-translation.spreadsheet_id', null);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('TRANSLATION_SPREADSHEET_ID');

        $this->service->getSpreadsheetUrl();
    }

    #[Test]
    public function it_validates_credentials_file_exists(): void
    {
        config()->set('laravel-translation.credentials_path', '/non/existent/path.json');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Google Sheets credentials file not found');

        $this->service->getSpreadsheetUrl();
    }

    #[Test]
    public function it_validates_credentials_json_format(): void
    {
        $invalidJsonPath = __DIR__.'/../fixtures/invalid.json';
        file_put_contents($invalidJsonPath, 'not valid json');
        config()->set('laravel-translation.credentials_path', $invalidJsonPath);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('contains invalid JSON');

        try {
            $this->service->getSpreadsheetUrl();
        } finally {
            unlink($invalidJsonPath);
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function incompleteCredentials(): iterable
    {
        $complete = ['type' => 'service_account', 'client_email' => 'a@b.iam.gserviceaccount.com', 'client_id' => '1', 'private_key' => 'key'];

        yield 'no private_key' => [array_diff_key($complete, ['private_key' => 1]), 'missing private_key.'];
        yield 'empty client_email' => [['client_email' => ' '] + $complete, 'missing client_email.'];
        yield 'non-string client_id' => [['client_id' => 1] + $complete, 'missing client_id.'];
        yield 'only the type' => [['type' => 'service_account'], 'missing client_email, client_id, private_key.'];
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    #[Test]
    #[DataProvider('incompleteCredentials')]
    public function it_names_the_fields_a_credentials_file_lacks(array $credentials, string $expected): void
    {
        $path = __DIR__.'/../fixtures/incomplete.json';
        file_put_contents($path, json_encode($credentials));
        config()->set('laravel-translation.credentials_path', $path);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Google Sheets credentials file is '.$expected);

        try {
            $this->service->getSpreadsheetUrl();
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function it_validates_service_account_type(): void
    {
        $wrongTypePath = __DIR__.'/../fixtures/wrong-type.json';
        file_put_contents($wrongTypePath, json_encode(['type' => 'not_service_account']));
        config()->set('laravel-translation.credentials_path', $wrongTypePath);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not a valid service account');

        try {
            $this->service->getSpreadsheetUrl();
        } finally {
            unlink($wrongTypePath);
        }
    }

    #[Test]
    public function it_qualifies_ranges_with_sheet_name(): void
    {
        $this->assertSame(
            "'Translations - en'!A1:C",
            GoogleSheetsService::qualifyRange('Translations - en', 'A1:C')
        );
    }

    #[Test]
    public function it_escapes_single_quotes_inside_sheet_names(): void
    {
        $this->assertSame(
            "'it''s'!A1:C",
            GoogleSheetsService::qualifyRange("it's", 'A1:C')
        );
    }

    /**
     * Swap the API client for one whose resources are the given mocks.
     */
    private function withApi(?SpreadsheetsValues $values = null, ?Spreadsheets $spreadsheets = null): void
    {
        $api = $this->createStub(Sheets::class);
        $api->spreadsheets_values = $values ?? $this->createStub(SpreadsheetsValues::class);
        $api->spreadsheets = $spreadsheets ?? $this->createStub(Spreadsheets::class);

        $set = fn (string $property, mixed $value) => (fn () => $this->{$property} = $value)->call($this->service);
        $set('service', $api);
        $set('spreadsheetId', 'test-spreadsheet-id');
        $set('initialized', true);
    }

    #[Test]
    public function it_reads_a_whole_tab_by_its_quoted_name(): void
    {
        $values = $this->createMock(SpreadsheetsValues::class);
        $values->expects($this->once())->method('get')
            ->with('test-spreadsheet-id', "'it''s'")
            ->willReturn(new ValueRange(['values' => [['key', 'group']]]));
        $this->withApi(values: $values);

        $this->assertSame([['key', 'group']], $this->service->getSheetValues("it's"));
    }

    #[Test]
    public function it_fetches_the_grid_size_with_a_tab(): void
    {
        $spreadsheets = $this->createMock(Spreadsheets::class);
        $spreadsheets->expects($this->once())->method('get')
            ->with('test-spreadsheet-id', $this->callback(fn (array $params): bool => str_contains($params['fields'], 'properties(sheetId,title,gridProperties(rowCount,columnCount))')))
            ->willReturn(new Spreadsheet(['sheets' => [['properties' => ['sheetId' => 3, 'title' => 'Translations', 'gridProperties' => ['rowCount' => 1000, 'columnCount' => 26]]]]]));
        $this->withApi(spreadsheets: $spreadsheets);

        $grid = $this->service->getSheet('Translations')->getProperties()->getGridProperties();

        $this->assertSame([1000, 26], [$grid->getRowCount(), $grid->getColumnCount()]);
    }
}
