<?php

namespace Tests\Smoke;

use App\Imports\ScheduleImport;
use App\Model\ImportDataSource;
use App\Model\ImportHistory;
use App\Model\Schedule;
use App\Model\Service;
use App\Model\ServicePhone;
use App\Services\DataSourceSync;
use App\Services\HsdsZipImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Smoke\Concerns\SetsUpSite;
use Tests\TestCase;
use ZipArchive;

/**
 * Import data sources (the admin "Import" button and AutoSync), on in-memory SQLite: nothing is
 * deleted until the source has been fully checked, and a zip import that fails partway rolls
 * back to the old data.
 */
class DataSourceSyncTest extends TestCase
{
    use RefreshDatabase, SetsUpSite;

    private string $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSite();
        $this->work = storage_path('framework/testing/sync-' . uniqid());
        File::ensureDirectoryExists($this->work);
        // Keep the files a successful import keeps out of the tracked public/csv.
        config(['hsds_import.kept_dir' => $this->work . '/kept-csv']);
        // The directory as it was before the import: one existing service.
        $this->insertRow('services', ['service_recordid' => 1, 'service_name' => 'Existing service']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->work);
        File::deleteDirectory(public_path('import_source_file/test-sync'));
        parent::tearDown();
    }

    /** An HSDS zip holding every file HsdsZipImport::FILES needs, each with one row. */
    private function zip(array $drop = [], array $dropColumns = []): string
    {
        $path = $this->work . '/hsds-' . uniqid() . '.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        foreach (HsdsZipImport::FILES as $file => [$importClass]) {
            if (in_array($file, $drop, true)) {
                continue;
            }
            $columns = array_values(array_diff($importClass::REQUIRED_COLUMNS, $dropColumns[$file] ?? []));
            $values = array_map(function ($col) {
                if (preg_match('/(^id$|_id$|recordid|^order$|^priority$)/', $col)) {
                    return '2000';
                }
                if (preg_match('/date|valid_|dtstart|until/', $col)) {
                    return '2024-01-01';
                }

                return match ($col) {
                    'opens' => '09:00',
                    'closes' => '17:00',
                    default => "$col value",
                };
            }, $columns);
            $zip->addFromString($file, implode(',', $columns) . "\n" . implode(',', array_map(fn ($v) => "\"$v\"", $values)) . "\n");
        }
        $zip->close();

        return $path;
    }

    /** A replace-mode zip source whose stored zip is $zip. */
    private function zipSource(string $zip, array $attributes = []): ImportDataSource
    {
        $relative = '/import_source_file/test-sync/' . basename($zip);
        File::ensureDirectoryExists(public_path('import_source_file/test-sync'));
        File::copy($zip, public_path($relative));

        return ImportDataSource::create($attributes + [
            'name' => 'Test', 'mode' => 'replace', 'auto_sync' => '0', 'import_type' => 'zipfile', 'source_file' => $relative,
        ]);
    }

    private function assertDirectoryUntouched(): void
    {
        $this->assertSame(['Existing service'], Service::pluck('service_name')->all());
    }

    public function test_a_good_zip_replaces_the_directory()
    {
        app(DataSourceSync::class)->run($this->zipSource($this->zip()));

        $this->assertSame(['2000'], Service::pluck('service_recordid')->map(fn ($v) => (string) $v)->all());
        // service_phones.csv used to fail on its first row (no heading row).
        $this->assertSame(1, ServicePhone::count());
        $this->assertSame('Completed', ImportHistory::latest('id')->first()->status);
    }

    public function test_a_zip_with_a_missing_column_in_a_late_file_changes_nothing()
    {
        $source = $this->zipSource($this->zip([], ['schedules.csv' => ['closes'], 'service_phones.csv' => ['phone_recordid']]));

        try {
            app(DataSourceSync::class)->run($source);
            $this->fail('expected the import to be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('schedules.csv is missing column(s): closes', $e->getMessage());
            $this->assertStringContainsString('service_phones.csv is missing column(s): phone_recordid', $e->getMessage());
        }
        $this->assertDirectoryUntouched();
        $this->assertNull($source->fresh()->last_imports);
    }

    public function test_a_zip_with_a_missing_file_changes_nothing()
    {
        $this->expectExceptionMessage('location_phones.csv is missing');
        try {
            app(DataSourceSync::class)->run($this->zipSource($this->zip(['location_phones.csv'])));
        } finally {
            $this->assertDirectoryUntouched();
        }
    }

    public function test_a_zip_import_that_fails_partway_rolls_back()
    {
        // service_phones.csv is the last file imported, after every other table is replaced.
        ServicePhone::creating(fn () => throw new RuntimeException('boom'));

        try {
            app(DataSourceSync::class)->run($this->zipSource($this->zip()));
            $this->fail('expected the import to fail');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertDirectoryUntouched();
        $this->assertSame(0, Schedule::count());
    }

    public function test_a_rejected_airtable_token_changes_nothing()
    {
        Http::fake(['api.airtable.com/*' => Http::response(['error' => 'AUTHENTICATION_REQUIRED'], 401)]);
        $this->insertRow('airtablekeyinfos', ['id' => 7, 'access_token' => 'expired', 'base_url' => 'appX']);
        foreach (['airtable_v3', 'airtable'] as $type) {
            $source = ImportDataSource::create(['name' => 'At', 'mode' => 'replace', 'auto_sync' => '0', 'import_type' => $type, 'airtable_api_key' => 7]);
            try {
                app(DataSourceSync::class)->run($source);
                $this->fail("expected $type to be refused");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Airtable key or base id is invalid', $e->getMessage());
            }
            $this->assertDirectoryUntouched();
        }
    }

    public function test_an_unknown_import_type_changes_nothing()
    {
        $this->expectExceptionMessage('Unknown import type');
        try {
            app(DataSourceSync::class)->run(ImportDataSource::create(['name' => 'X', 'mode' => 'replace', 'auto_sync' => '0', 'import_type' => 'nope']));
        } finally {
            $this->assertDirectoryUntouched();
        }
    }

    public function test_a_zip_api_sync_imports_the_fresh_feed_into_the_stored_file()
    {
        // Created with the key "nyc.feed": the stored file is the sanitized name.
        $stale = $this->zip(['services.csv']);
        $source = $this->zipSource($stale, ['import_type' => 'zipfile_api', 'key' => 'nyc.feed']);
        $source->update(['source_file' => '/import_source_file/test-sync/nycfeed.zip']);
        File::move(public_path('import_source_file/test-sync/' . basename($stale)), public_path($source->source_file));
        $fresh = $this->zip();
        $source->update(['endpoint' => 'file://' . $fresh]);

        app(DataSourceSync::class)->run($source);

        $this->assertSame(['2000'], Service::pluck('service_recordid')->map(fn ($v) => (string) $v)->all());
        $this->assertFileEquals($fresh, public_path($source->source_file));
        $this->assertFileDoesNotExist(public_path('import_source_file/nyc.feed.zip'));
    }

    public function test_a_zip_api_that_answers_failed_changes_nothing()
    {
        $stored = $this->zip();
        $source = $this->zipSource($stored, ['import_type' => 'zipfile_api', 'key' => 'feed']);
        file_put_contents($this->work . '/failed.json', '"Failed"');
        $source->update(['endpoint' => 'file://' . $this->work . '/failed.json']);

        try {
            app(DataSourceSync::class)->run($source);
            $this->fail('expected the import to be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('api response error', $e->getMessage());
        }
        $this->assertDirectoryUntouched();
        $this->assertFileEquals($stored, public_path($source->source_file));
    }

    public function test_the_import_button_reports_a_refused_source_and_keeps_the_data()
    {
        $source = $this->zipSource($this->zip([], ['schedules.csv' => ['closes']]));

        $this->actingAs($this->userWith(['import.importData']))
            ->get("/importData/{$source->id}")
            ->assertRedirect('import')
            ->assertSessionHas('status', 'error');

        $this->assertDirectoryUntouched();
        $this->assertSame('Error', ImportHistory::latest('id')->first()->status);
    }

    public function test_autosync_keeps_the_data_when_the_source_is_refused()
    {
        $this->zipSource($this->zip([], ['schedules.csv' => ['closes']]), ['auto_sync' => '1', 'sync_hours' => 1]);

        $this->artisan('AutoSync:data')->assertExitCode(0);

        $this->assertDirectoryUntouched();
        $history = ImportHistory::latest('id')->first();
        $this->assertSame(['Error', '1'], [$history->status, (string) $history->auto_sync]);
    }

    public function test_schedule_merge_stays_within_the_service_and_keeps_closes()
    {
        $row = array_fill_keys(ScheduleImport::REQUIRED_COLUMNS, null);
        Schedule::create(['schedule_recordid' => 1, 'services' => 'A', 'weekday' => 'monday', 'opens' => '09:00', 'closes' => '17:00']);
        Schedule::create(['schedule_recordid' => 2, 'services' => 'B', 'weekday' => 'tuesday', 'opens' => '09:00', 'closes' => '17:00']);

        // Service C, Monday: matches nothing of C's, so it must not merge into A's Monday.
        $new = (new ScheduleImport)->model(['name' => '', 'service_id' => 'C', 'opens' => '10:00', 'closes' => '12:00', 'weekday' => 'monday', 'id' => 3] + $row);
        $this->assertInstanceOf(Schedule::class, $new);
        $this->assertSame('A', Schedule::where('schedule_recordid', 1)->value('services'));

        // Service B, Tuesday, new hours: merges into B's schedule with both new times.
        $this->assertNull((new ScheduleImport)->model(['name' => '', 'service_id' => 'B', 'opens' => '08:00', 'closes' => '18:00', 'weekday' => 'tuesday'] + $row));
        $b = Schedule::where('schedule_recordid', 2)->first();
        $this->assertSame(['08:00', '18:00'], [$b->opens, $b->closes]);
    }
}
