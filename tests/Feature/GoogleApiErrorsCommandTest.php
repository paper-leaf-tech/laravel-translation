<?php

namespace PaperleafTech\LaravelTranslation\Tests\Feature;

use Google\Service\Exception as GoogleServiceException;
use Google\Service\Sheets;
use Google\Service\Sheets\Resource\Spreadsheets;
use Google\Service\Sheets\Resource\SpreadsheetsValues;
use PaperleafTech\LaravelTranslation\Services\GoogleSheetsService;
use PaperleafTech\LaravelTranslation\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The commands with the real GoogleSheetsService bound (not the fake), whose
 * first API call is refused because the sheet is not shared.
 */
class GoogleApiErrorsCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->useTemporaryLangPath();
        $this->writeLangFiles([
            'en/auth.php' => ['failed' => 'These credentials do not match our records.'],
            'fr/auth.php' => ['failed' => 'Identifiants invalides.'],
        ]);

        $forbidden = new GoogleServiceException('{"error":{"code":403,"message":"The caller does not have permission","status":"PERMISSION_DENIED"}}', 403);

        $spreadsheets = $this->createMock(Spreadsheets::class);
        $spreadsheets->expects($this->once())->method('get')->willThrowException($forbidden);
        $spreadsheets->expects($this->never())->method('batchUpdate');
        $values = $this->createMock(SpreadsheetsValues::class);
        $values->expects($this->never())->method($this->anything());

        $api = $this->createStub(Sheets::class);
        $api->spreadsheets = $spreadsheets;
        $api->spreadsheets_values = $values;

        $service = new GoogleSheetsService;
        $set = fn (string $property, mixed $value) => (fn () => $this->{$property} = $value)->call($service);
        $set('service', $api);
        $set('spreadsheetId', 'test-spreadsheet-id');
        $set('initialized', true);

        $this->app->instance(GoogleSheetsService::class, $service);
    }

    #[Test]
    public function push_fails_with_the_sharing_advice_when_the_sheet_is_not_shared(): void
    {
        $this->artisan('translations:push')
            // One assertion: before Laravel 13 each substring must match a
            // different write, and the whole message is written at once.
            ->expectsOutputToContain("Permission denied accessing Google Sheet.\nPlease share the spreadsheet with the service account test@test-project.iam.gserviceaccount.com")
            ->assertFailed();
    }

    #[Test]
    public function pull_fails_with_the_sharing_advice_when_the_sheet_is_not_shared(): void
    {
        $this->artisan('translations:pull')
            // One assertion: before Laravel 13 each substring must match a
            // different write, and the whole message is written at once.
            ->expectsOutputToContain("Permission denied accessing Google Sheet.\nPlease share the spreadsheet with the service account test@test-project.iam.gserviceaccount.com")
            ->assertFailed();
    }
}
