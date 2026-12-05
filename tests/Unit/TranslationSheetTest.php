<?php

namespace PaperleafTech\LaravelTranslation\Tests\Unit;

use PaperleafTech\LaravelTranslation\Sheet\SheetRow;
use PaperleafTech\LaravelTranslation\Sheet\TranslationSheet;
use PaperleafTech\LaravelTranslation\Tests\Support\FakeGoogleSheetsService;
use PaperleafTech\LaravelTranslation\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class TranslationSheetTest extends TestCase
{
    private FakeGoogleSheetsService $sheets;

    private TranslationSheet $sheet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sheets = $this->fakeSheets();
        $this->sheet = $this->app->make(TranslationSheet::class);
    }

    #[Test]
    public function it_reads_null_when_the_tab_is_missing(): void
    {
        $this->assertNull($this->sheet->read('en', ['en', 'fr']));
    }

    #[Test]
    public function it_reads_an_empty_tab_as_no_rows(): void
    {
        $this->sheets->createSheetIfMissing('Translations');

        $contents = $this->sheet->read('en', ['en', 'fr']);

        $this->assertSame([], $contents->rows);
        $this->assertSame([], $contents->locales);
    }

    #[Test]
    public function it_reads_rows_by_header_name_whatever_the_column_order(): void
    {
        $this->sheets->seed('Translations', [
            ['notes', 'fr', 'key', 'en', 'group', 'default', 'de'],
            ['Shorter', 'Échec', 'failed', 'Failed!', 'auth', 'Failed', 'Fehler'],
            ['', '', 'throttle', 'Slow down', 'auth', 'Slow down'],
        ]);

        $contents = $this->sheet->read('en', ['en', 'fr']);

        $this->assertSame(['fr'], $contents->locales);
        $this->assertSame(['notes', 'de'], $contents->extras);
        $this->assertEquals([
            new SheetRow('auth', 'failed', 'Failed', ['en' => 'Failed!', 'fr' => 'Échec'], ['notes' => 'Shorter', 'de' => 'Fehler']),
            new SheetRow('auth', 'throttle', 'Slow down', ['en' => 'Slow down', 'fr' => ''], ['notes' => '', 'de' => '']),
        ], $contents->rows);
        $this->assertSame($this->sheets->rows('Translations'), $contents->grid);
    }

    #[Test]
    public function it_trims_only_key_and_group(): void
    {
        $this->sheets->seed('Translations', [
            ['key', 'group', 'default', 'en', 'fr'],
            [' failed ', " auth\n", 'Failed', 'Failed', "  Ligne un\nLigne deux\u{00A0}"],
        ]);

        $row = $this->sheet->read('en', ['en', 'fr'])->rows[0];

        $this->assertSame('failed', $row->key);
        $this->assertSame('auth', $row->group);
        $this->assertSame("  Ligne un\nLigne deux\u{00A0}", $row->value('fr'));
    }

    #[Test]
    public function it_skips_blank_rows(): void
    {
        $this->sheets->seed('Translations', [
            ['key', 'group', 'default', 'en'],
            ['failed', 'auth', 'Failed', 'Failed'],
            [],
            ['', '', '', ''],
            ['throttle', 'auth', 'Slow', 'Slow'],
        ]);

        $this->assertCount(2, $this->sheet->read('en', ['en'])->rows);
    }

    #[Test]
    public function it_keeps_the_first_of_duplicate_rows(): void
    {
        $this->sheets->seed('Translations', [
            ['key', 'group', 'default', 'en', 'fr'],
            ['failed', 'auth', 'Failed', 'Failed', 'Premier'],
            ['failed', 'auth', 'Failed', 'Failed', 'Second'],
        ]);

        $contents = $this->sheet->read('en', ['en', 'fr']);

        $this->assertCount(1, $contents->rows);
        $this->assertSame('Premier', $contents->rows[0]->value('fr'));
        $this->assertSame(['auth.failed'], $contents->duplicates);
    }

    #[Test]
    public function it_names_missing_required_columns(): void
    {
        $this->sheets->seed('Translations', [['key', 'group', 'fr']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing the column(s): default, en');

        $this->sheet->read('en', ['en', 'fr']);
    }

    #[Test]
    public function it_rejects_two_columns_with_the_same_header(): void
    {
        $this->sheets->seed('Translations', [['key', 'group', 'default', 'en', 'notes', 'notes']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('two "notes" columns');

        $this->sheet->read('en', ['en']);
    }

    #[Test]
    public function it_rejects_values_under_a_blank_header(): void
    {
        $this->sheets->seed('Translations', [
            ['key', 'group', '', 'default', 'en'],
            ['failed', 'auth', 'stray note', 'Failed', 'Failed'],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Column C has values but no header');

        $this->sheet->read('en', ['en']);
    }

    #[Test]
    public function it_ignores_an_empty_column_with_a_blank_header(): void
    {
        $this->sheets->seed('Translations', [
            ['key', 'group', '', 'default', 'en'],
            ['failed', 'auth', '', 'Failed', 'Failed'],
        ]);

        $this->assertCount(1, $this->sheet->read('en', ['en'])->rows);
    }

    #[Test]
    public function it_rejects_values_past_the_last_header(): void
    {
        $this->sheets->seed('Translations', [
            ['key', 'group', 'default', 'en'],
            ['failed', 'auth', 'Failed', 'Failed', 'stray note'],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Column E has values but no header');

        $this->sheet->read('en', ['en']);
    }

    #[Test]
    public function it_writes_the_header_and_rows_and_clears_what_was_left_over(): void
    {
        $this->sheets->seed('Translations', [
            ['key', 'group', 'default', 'en', 'fr', 'old', 'older'],
            ['a', 'g', 'A', 'A', 'x', 'y', 'z'],
            ['b', 'g', 'B', 'B', 'x', 'y', 'z'],
            ['c', 'g', 'C', 'C', 'x', 'y', 'z'],
        ]);

        $this->sheet->write(['key', 'group', 'default', 'en', 'notes'], [
            new SheetRow('auth', 'failed', 'Failed', ['en' => 'Failed!'], ['notes' => 'n']),
        ]);

        $this->assertSame([
            ['key', 'group', 'default', 'en', 'notes'],
            ['failed', 'auth', 'Failed', 'Failed!', 'n'],
        ], $this->sheets->rows('Translations'));
    }

    #[Test]
    public function it_creates_the_tab_when_writing_to_a_missing_one(): void
    {
        config()->set('laravel-translation.sheet', 'Strings');

        $this->sheet->write(['key', 'group', 'default', 'en'], []);

        $this->assertSame([['key', 'group', 'default', 'en']], $this->sheets->rows('Strings'));
    }

    #[Test]
    public function it_grows_a_small_grid_before_writing_and_reads_back_what_it_wrote(): void
    {
        $this->sheets->createSheetIfMissing('Translations');
        $this->sheets->grids['Translations'] = [3, 4];

        $rows = array_map(fn (int $n): SheetRow => new SheetRow('g', "k{$n}", "D{$n}", ['en' => "E{$n}", 'fr' => "F{$n}"], ['notes' => "n{$n}"]), range(1, 4));

        $this->sheet->write(['key', 'group', 'default', 'en', 'fr', 'notes'], $rows);

        $this->assertSame([5, 6], $this->sheets->grids['Translations']);
        $this->assertSame([['appendDimension' => ['sheetId' => 1000, 'dimension' => 'ROWS', 'length' => 2]],
            ['appendDimension' => ['sheetId' => 1000, 'dimension' => 'COLUMNS', 'length' => 2]]], $this->sheets->batches[0]);

        $contents = $this->sheet->read('en', ['en', 'fr']);
        $this->assertCount(4, $contents->rows);
        $this->assertSame(['fr'], $contents->locales);
        $this->assertSame(['notes'], $contents->extras);
        $this->assertSame('F4', $contents->rows[3]->value('fr'));
        $this->assertSame('n4', $contents->rows[3]->extras['notes']);
    }

    #[Test]
    public function it_clears_leftovers_inside_a_grid_that_fits_exactly(): void
    {
        $this->sheets->seed('Translations', [
            ['key', 'group', 'default', 'en', 'fr', 'old'],
            ['a', 'g', 'A', 'A', 'x', 'y'],
            ['b', 'g', 'B', 'B', 'x', 'y'],
        ]);
        $this->sheets->grids['Translations'] = [3, 6];

        $this->sheet->write(['key', 'group', 'default', 'en'], [new SheetRow('g', 'a', 'A', ['en' => 'A'])]);

        $this->assertSame([['key', 'group', 'default', 'en'], ['a', 'g', 'A', 'A']], $this->sheets->rows('Translations'));
        $this->assertSame([3, 6], $this->sheets->grids['Translations']);
        $this->assertSame([], $this->sheets->batches);
    }

    #[Test]
    public function it_clears_nothing_when_the_write_fills_the_grid(): void
    {
        $this->sheets->createSheetIfMissing('Translations');
        $this->sheets->grids['Translations'] = [2, 4];

        $this->sheet->write(['key', 'group', 'default', 'en'], [new SheetRow('g', 'a', 'A', ['en' => 'A'])]);

        $this->assertSame([['key', 'group', 'default', 'en'], ['a', 'g', 'A', 'A']], $this->sheets->rows('Translations'));
    }

    #[Test]
    #[DataProvider('columns')]
    public function it_converts_column_numbers_to_letters(int $number, string $letters): void
    {
        $this->assertSame($letters, TranslationSheet::column($number));
    }

    public static function columns(): array
    {
        return [[1, 'A'], [3, 'C'], [26, 'Z'], [27, 'AA'], [52, 'AZ'], [703, 'AAA']];
    }

    #[Test]
    public function it_reports_an_unchanged_tab(): void
    {
        $this->sheets->seed('Translations', [['key', 'group', 'default', 'en'], ['failed', 'auth', 'Failed', 'Failed', '']]);
        $contents = $this->sheet->read('en', ['en']);

        $this->assertTrue($this->sheet->unchangedSince($contents));
    }

    #[Test]
    public function it_reports_a_tab_edited_since_it_was_read(): void
    {
        $this->sheets->seed('Translations', [['key', 'group', 'default', 'en'], ['failed', 'auth', 'Failed', 'Failed']]);
        $contents = $this->sheet->read('en', ['en']);

        $this->sheets->updateSheetData('Translations', 'E2', [['a note']]);

        $this->assertFalse($this->sheet->unchangedSince($contents));
    }

    #[Test]
    public function it_reports_a_tab_deleted_since_it_was_read(): void
    {
        $this->sheets->seed('Translations', [['key', 'group', 'default', 'en']]);
        $contents = $this->sheet->read('en', ['en']);

        unset($this->sheets->tabs['Translations']);

        $this->assertFalse($this->sheet->unchangedSince($contents));
    }

    #[Test]
    public function a_missing_tab_is_unchanged_while_it_stays_missing_or_empty(): void
    {
        $this->assertTrue($this->sheet->unchangedSince(null));

        $this->sheets->createSheetIfMissing('Translations');
        $this->assertTrue($this->sheet->unchangedSince(null));

        $this->sheets->updateSheetData('Translations', 'A1', [['key']]);
        $this->assertFalse($this->sheet->unchangedSince(null));
    }
}
