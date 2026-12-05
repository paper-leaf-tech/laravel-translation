<?php

namespace PaperleafTech\LaravelTranslation\Services;

use Google\Client;
use Google\Service\Exception as GoogleServiceException;
use Google\Service\Sheets;
use Google\Service\Sheets\BatchUpdateSpreadsheetRequest;
use Google\Service\Sheets\ClearValuesRequest;
use Google\Service\Sheets\Request;
use Google\Service\Sheets\Sheet;
use Google\Service\Sheets\Spreadsheet;
use Google\Service\Sheets\ValueRange;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The package's Google Sheets client, also offered to TranslationsPushed
 * listeners. Its public methods are public API and stay compatible within a
 * major version; getClient() and getService() return google/apiclient v2
 * types. Protected members are internal and may change in any release.
 */
class GoogleSheetsService
{
    /** @internal */
    protected ?Client $client = null;

    /** @internal */
    protected ?Sheets $service = null;

    /** @internal */
    protected ?string $spreadsheetId = null;

    /** @internal */
    protected ?Spreadsheet $spreadsheetCache = null;

    /** @internal */
    protected bool $initialized = false;

    /**
     * Ensure the service is initialized before use
     *
     * @internal
     */
    protected function ensureInitialized(): void
    {
        if ($this->initialized) {
            return;
        }

        $this->validateConfiguration();
        $this->initializeClient();
        $this->spreadsheetId = config('laravel-translation.spreadsheet_id');
        $this->initialized = true;
    }

    /**
     * Validate that required configuration is present
     *
     * @internal
     */
    protected function validateConfiguration(): void
    {
        $credentialsPath = config('laravel-translation.credentials_path');

        if (empty($credentialsPath)) {
            throw new RuntimeException(
                'Google Sheets credentials path is not configured. '.
                'Please set TRANSLATION_CREDENTIALS_PATH in your .env file.'
            );
        }

        if (! File::exists($credentialsPath)) {
            throw new RuntimeException(
                "Google Sheets credentials file not found at: {$credentialsPath}\n".
                'Please ensure you have downloaded your service account JSON file and placed it in the correct location.'
            );
        }

        if (empty(config('laravel-translation.spreadsheet_id'))) {
            throw new RuntimeException(
                'Google Sheets spreadsheet ID is not configured. '.
                'Please set TRANSLATION_SPREADSHEET_ID in your .env file.'
            );
        }

        // Validate JSON format
        $credentials = File::get($credentialsPath);
        $decoded = json_decode($credentials, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException(
                'Google Sheets credentials file contains invalid JSON: '.json_last_error_msg()
            );
        }

        if (! isset($decoded['type']) || $decoded['type'] !== 'service_account') {
            throw new RuntimeException(
                'Google Sheets credentials file is not a valid service account JSON file. '.
                'Please ensure you downloaded the correct credentials from Google Cloud Console.'
            );
        }

        // Google\Client::setAuthConfig() reads these without checking them,
        // so a truncated file would otherwise fail with a PHP warning.
        $missing = array_values(array_filter(
            ['client_email', 'client_id', 'private_key'],
            fn (string $field): bool => ! isset($decoded[$field]) || ! is_string($decoded[$field]) || trim($decoded[$field]) === '',
        ));

        if ($missing !== []) {
            throw new RuntimeException(
                'Google Sheets credentials file is missing '.implode(', ', $missing).'. '.
                'Please download a new key for the service account from Google Cloud Console.'
            );
        }
    }

    /**
     * Initialize the Google Client with service account credentials
     *
     * @internal
     */
    protected function initializeClient(): void
    {
        $this->client = new Client;
        $this->client->setApplicationName('Laravel Translation Manager');
        $this->client->setScopes(config('laravel-translation.scopes'));

        try {
            // Throws InvalidArgumentException / LogicException (both
            // LogicException) for a file it cannot read or decode.
            $this->client->setAuthConfig(config('laravel-translation.credentials_path'));
        } catch (\LogicException $e) {
            throw new RuntimeException(
                'Google Sheets credentials file could not be loaded: '.$e->getMessage(),
                0,
                $e
            );
        }

        $this->service = new Sheets($this->client);
    }

    /**
     * Run a call into the Google client, surfacing every failure the client,
     * its HTTP transport or its token fetch can raise as a RuntimeException
     * (with the original as its previous exception). Programming errors such
     * as TypeError are deliberately not caught.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     *
     * @internal
     */
    protected function callApi(callable $call): mixed
    {
        $this->ensureInitialized();

        try {
            return $call();
        } catch (GoogleServiceException $e) {
            // Every error response, including a rejected token request
            // (revoked or deleted key), arrives as a Google service exception.
            $this->handleGoogleException($e);
        } catch (GuzzleException $e) {
            // DNS, connection and timeout failures, for the API or the token endpoint.
            throw new RuntimeException(
                "Could not reach the Google Sheets API.\n".
                "Please check your network connection and try again.\n".
                "Original error: {$e->getMessage()}",
                0,
                $e
            );
        } catch (\DomainException $e) {
            // firebase/php-jwt 7 cannot sign the token request with the key.
            $this->unusableKey($e);
        } catch (\ErrorException $e) {
            // firebase/php-jwt 6 calls openssl_sign() on the key unchecked, so
            // an unusable key raises a PHP warning, which Laravel turns into
            // an ErrorException. Any other warning is not ours to translate.
            if (! str_contains($e->getMessage(), 'openssl_')) {
                throw $e;
            }

            $this->unusableKey($e);
        } catch (RuntimeException $e) {
            throw $e;
        } catch (\Exception $e) {
            // Anything else the client or google/auth throws, e.g. a plain
            // \Exception('Invalid JSON response') when a proxy answers the
            // token request. Errors such as TypeError are not \Exceptions.
            throw new RuntimeException(
                "Google Sheets request failed.\n".
                "Original error: {$e->getMessage()}",
                0,
                $e
            );
        }
    }

    /** @internal */
    protected function unusableKey(\Exception $e): never
    {
        throw new RuntimeException(
            $this->authenticationFailure(
                'The private key in the credentials file could not be used; the file may be corrupted.',
                $e->getMessage()
            ),
            0,
            $e
        );
    }

    /**
     * Wrap a sheet name in single quotes for A1 notation, doubling any
     * embedded single quotes.
     *
     * @internal
     */
    protected static function quoteSheetName(string $sheetName): string
    {
        return "'".str_replace("'", "''", $sheetName)."'";
    }

    /**
     * Get the authenticated Google Client instance
     */
    public function getClient(): Client
    {
        $this->ensureInitialized();

        return $this->client;
    }

    /**
     * Get the Google Sheets service instance
     */
    public function getService(): Sheets
    {
        $this->ensureInitialized();

        return $this->service;
    }

    /**
     * Wrap a sheet name + range into A1 notation.
     * Sheet name is single-quoted; embedded single quotes are doubled.
     */
    public static function qualifyRange(string $sheetName, string $range): string
    {
        return self::quoteSheetName($sheetName)."!{$range}";
    }

    /**
     * Read every value in a sheet tab. The range is the bare tab name, which
     * the API reads as the tab's used area, so it never exceeds the grid.
     *
     * @param  string  $sheetName  Name of the sheet tab
     * @return list<list<mixed>> The values from the sheet
     */
    public function getSheetValues(string $sheetName): array
    {
        return $this->callApi(fn (): array => $this->service->spreadsheets_values->get(
            $this->spreadsheetId,
            self::quoteSheetName($sheetName)
        )->getValues() ?? []);
    }

    /**
     * Write data to a specific range in a sheet tab.
     *
     * @param  string  $sheetName  Name of the sheet tab
     * @param  string  $range  A1 notation range without sheet prefix
     * @param  list<list<mixed>>  $values  2D array of values to write
     */
    public function updateSheetData(string $sheetName, string $range, array $values): void
    {
        $this->callApi(fn () => $this->service->spreadsheets_values->update(
            $this->spreadsheetId,
            self::qualifyRange($sheetName, $range),
            new ValueRange(['values' => $values]),
            ['valueInputOption' => 'RAW']
        ));
    }

    /**
     * Clear data from a specific range in a sheet tab.
     */
    public function clearSheetData(string $sheetName, string $range): void
    {
        $this->callApi(fn () => $this->service->spreadsheets_values->clear(
            $this->spreadsheetId,
            self::qualifyRange($sheetName, $range),
            new ClearValuesRequest
        ));
    }

    /**
     * A tab's properties (including its grid size), conditional formats,
     * protected ranges and filter, which writing and formatting need. Null
     * when the tab is missing. Always fetched fresh (never from the cache),
     * because callers need the current grid size after the tab has grown.
     */
    public function getSheet(string $sheetName): ?Sheet
    {
        $spreadsheet = $this->callApi(fn (): Spreadsheet => $this->service->spreadsheets->get($this->spreadsheetId, [
            'fields' => 'sheets(properties(sheetId,title,gridProperties(rowCount,columnCount)),conditionalFormats,protectedRanges(protectedRangeId,description),basicFilter)',
        ]));

        foreach ($spreadsheet->getSheets() as $sheet) {
            if ($sheet->getProperties()->getTitle() === $sheetName) {
                return $sheet;
            }
        }

        return null;
    }

    /**
     * Apply Sheets API requests (formatting, protection, filters) in one call.
     *
     * @param  list<array<string, mixed>>  $requests
     */
    public function batchUpdate(array $requests): void
    {
        if ($requests === []) {
            return;
        }

        $this->callApi(fn () => $this->service->spreadsheets->batchUpdate(
            $this->spreadsheetId,
            new BatchUpdateSpreadsheetRequest(['requests' => $requests]),
        ));
    }

    /**
     * Rethrow a Google API exception as a RuntimeException with a helpful message.
     *
     * @internal
     */
    protected function handleGoogleException(GoogleServiceException $e): never
    {
        $errors = $e->getErrors();
        $message = $e->getMessage();
        $code = $e->getCode();

        // A token request the OAuth server rejected: the key was revoked or
        // deleted, or the service account itself is gone or disabled.
        if (in_array($code, [400, 401], true) && preg_match('/"error"\s*:\s*"(invalid_grant|invalid_client|unauthorized_client)"/', $message)) {
            throw new RuntimeException($this->authenticationFailure(
                'The key in the credentials file may have been revoked or deleted, or the service account disabled. '.
                'Create a new key in Google Cloud Console and replace the credentials file.',
                $message
            ), $code, $e);
        }

        if ($code === 401) {
            throw new RuntimeException($this->authenticationFailure(
                'Please check the credentials file.',
                $message
            ), $code, $e);
        }

        if ($code === 403) {
            if (str_contains($message, 'SERVICE_DISABLED') || str_contains($message, 'accessNotConfigured')) {
                $advice = "The Google Sheets API is not enabled for the service account's Google Cloud project.\n".
                    "Please enable it in Google Cloud Console (APIs & Services) and try again.\n";
            } elseif (($email = $this->getServiceAccountEmail()) !== null) {
                $advice = "Please share the spreadsheet with the service account {$email} (Editor access).\n";
            } else {
                $advice = "Please ensure you have shared the spreadsheet with the service account email address.\n".
                    "You can find the service account email in your credentials JSON file.\n";
            }

            throw new RuntimeException(
                "Permission denied accessing Google Sheet.\n".
                $advice.
                "Original error: {$message}",
                $code,
                $e
            );
        }

        if ($code === 404) {
            throw new RuntimeException(
                "Google Sheet not found.\n".
                "Please verify the spreadsheet ID in your configuration is correct.\n".
                "Current ID: {$this->spreadsheetId}\n".
                "Original error: {$message}",
                $code,
                $e
            );
        }

        if ($code === 400 && str_contains($message, 'Unable to parse range')) {
            throw new RuntimeException(
                "Invalid range format.\n".
                "Please use A1 notation (e.g., 'A1:B100').\n".
                "Original error: {$message}",
                $code,
                $e
            );
        }

        throw new RuntimeException(
            "Google Sheets API error: {$message}\n".
            'Error details: '.json_encode($errors, JSON_PRETTY_PRINT),
            $code,
            $e
        );
    }

    /**
     * The message for a failure to authenticate as the service account. Names
     * the account and the credentials path, never anything from the key.
     *
     * @internal
     */
    protected function authenticationFailure(string $advice, string $original): string
    {
        $email = $this->getServiceAccountEmail();
        $account = $email === null ? 'the service account' : "the service account {$email}";

        return "Could not authenticate with {$account}.\n".
            $advice."\n".
            'Credentials file: '.config('laravel-translation.credentials_path')."\n".
            "Original error: {$original}";
    }

    /**
     * Get the service account email from credentials
     */
    public function getServiceAccountEmail(): ?string
    {
        $credentialsPath = config('laravel-translation.credentials_path');

        if (empty($credentialsPath) || ! File::exists($credentialsPath)) {
            return null;
        }

        $credentials = json_decode(File::get($credentialsPath), true);

        return $credentials['client_email'] ?? null;
    }

    /**
     * Get the URL to the spreadsheet. When $sheetName is provided, the URL
     * deep-links to that locale's tab via #gid=.
     */
    public function getSpreadsheetUrl(?string $sheetName = null): string
    {
        $this->ensureInitialized();

        $url = "https://docs.google.com/spreadsheets/d/{$this->spreadsheetId}/edit";

        if ($sheetName === null) {
            return $url;
        }

        $gid = $this->getSheetId($sheetName);

        return $gid === null ? $url : $url."#gid={$gid}";
    }

    /**
     * Resolve the sheet ID (gid) for a sheet tab by name. Returns null if missing.
     */
    public function getSheetId(string $sheetName): ?int
    {
        $this->ensureInitialized();

        foreach ($this->spreadsheet()->getSheets() as $sheet) {
            $properties = $sheet->getProperties();
            if ($properties->getTitle() === $sheetName) {
                return $properties->getSheetId();
            }
        }

        return null;
    }

    /**
     * Create a sheet tab if it doesn't already exist. Returns true if it was created,
     * false if it already existed.
     */
    public function createSheetIfMissing(string $sheetName): bool
    {
        if ($this->getSheetId($sheetName) !== null) {
            return false;
        }

        $this->callApi(fn () => $this->service->spreadsheets->batchUpdate(
            $this->spreadsheetId,
            new BatchUpdateSpreadsheetRequest([
                'requests' => [new Request(['addSheet' => ['properties' => ['title' => $sheetName]]])],
            ])
        ));

        $this->refreshSpreadsheetCache();

        return true;
    }

    /**
     * Invalidate the cached spreadsheet metadata so the next lookup re-fetches.
     */
    public function refreshSpreadsheetCache(): void
    {
        $this->spreadsheetCache = null;
    }

    /**
     * Cached tab ids and titles, enough to resolve a tab by name. Anything
     * that needs current grid sizes uses getSheet() instead.
     *
     * @internal
     */
    protected function spreadsheet(): Spreadsheet
    {
        return $this->spreadsheetCache ??= $this->callApi(fn (): Spreadsheet => $this->service->spreadsheets->get(
            $this->spreadsheetId,
            ['fields' => 'sheets.properties(sheetId,title)']
        ));
    }
}
