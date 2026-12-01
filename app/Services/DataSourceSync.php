<?php

namespace App\Services;

use App\Model\AdditionalTaxonomy;
use App\Model\Address;
use App\Model\Airtablekeyinfo;
use App\Model\CodeLedger;
use App\Model\Contact;
use App\Model\ContactPhone;
use App\Model\CostOption;
use App\Model\Detail;
use App\Model\Funding;
use App\Model\ImportDataSource;
use App\Model\ImportHistory;
use App\Model\Location;
use App\Model\LocationAddress;
use App\Model\LocationPhone;
use App\Model\LocationSchedule;
use App\Model\Organization;
use App\Model\OrganizationDetail;
use App\Model\OrganizationPhone;
use App\Model\OrganizationProgram;
use App\Model\OrganizationTag;
use App\Model\Phone;
use App\Model\Program;
use App\Model\Schedule;
use App\Model\Service;
use App\Model\ServiceAddress;
use App\Model\ServiceContact;
use App\Model\ServiceCost;
use App\Model\ServiceDetail;
use App\Model\ServiceFunding;
use App\Model\ServiceLocation;
use App\Model\ServiceOrganization;
use App\Model\ServicePhone;
use App\Model\ServiceProgram;
use App\Model\ServiceSchedule;
use App\Model\ServiceTag;
use App\Model\ServiceTaxonomy;
use App\Model\Taxonomy;
use App\Model\TaxonomyTerm;
use App\Model\TaxonomyType;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use OwenIt\Auditing\Models\Audit;
use RuntimeException;

/**
 * Runs one import data source (ImportDataSource), for both the admin "Import" button
 * (ImportController::importData) and the scheduled AutoSync command.
 *
 * Everything that can fail cheaply is checked before any data is deleted: the Airtable token,
 * the zip download, and for zips every file and column. In "replace" mode a zip source then
 * deletes and imports inside one transaction, so a failure partway rolls back to the old data.
 * Airtable sources cannot be transactional (their importers TRUNCATE their own tables, which
 * MySQL commits at once), so for them the up-front token check is the protection.
 *
 * run() throws on any failure; nothing it does before the delete changes the database.
 */
class DataSourceSync
{
    /** Every table a "replace" import empties before importing. */
    public const REPLACE_TABLES = [
        Program::class, ServiceProgram::class, OrganizationProgram::class, TaxonomyType::class,
        TaxonomyTerm::class, AdditionalTaxonomy::class, Address::class, Contact::class, Detail::class,
        Location::class, LocationAddress::class, LocationPhone::class, LocationSchedule::class,
        Organization::class, OrganizationDetail::class, Phone::class, OrganizationPhone::class,
        ContactPhone::class, ServicePhone::class, Schedule::class, Service::class,
        ServiceLocation::class, ServiceAddress::class, ServiceDetail::class, ServiceOrganization::class,
        ServiceContact::class, ServiceTaxonomy::class, ServiceSchedule::class, Taxonomy::class,
        Audit::class, CodeLedger::class, OrganizationTag::class, ServiceTag::class, CostOption::class,
        Funding::class, ServiceCost::class, ServiceFunding::class,
    ];

    public const AIRTABLE_V3 = [
        \App\Http\Controllers\frontEnd\ServiceController::class,
        \App\Http\Controllers\frontEnd\AddressController::class,
        \App\Http\Controllers\frontEnd\ContactController::class,
        \App\Http\Controllers\frontEnd\LocationController::class,
        \App\Http\Controllers\frontEnd\OrganizationController::class,
        \App\Http\Controllers\frontEnd\PhoneController::class,
        \App\Http\Controllers\frontEnd\ScheduleController::class,
        \App\Http\Controllers\frontEnd\TaxonomyController::class,
        \App\Http\Controllers\backend\ProgramController::class,
        \App\Http\Controllers\backend\TaxonomyTypeController::class,
        \App\Http\Controllers\backend\FundingController::class,
        \App\Http\Controllers\backend\CostOptionController::class,
        \App\Http\Controllers\backend\IdentifierController::class,
    ];

    public const AIRTABLE_V2 = [
        \App\Http\Controllers\frontEnd\ServiceController::class,
        \App\Http\Controllers\frontEnd\AddressController::class,
        \App\Http\Controllers\frontEnd\ContactController::class,
        \App\Http\Controllers\frontEnd\DetailController::class,
        \App\Http\Controllers\frontEnd\LocationController::class,
        \App\Http\Controllers\frontEnd\OrganizationController::class,
        \App\Http\Controllers\frontEnd\PhoneController::class,
        \App\Http\Controllers\frontEnd\ScheduleController::class,
        \App\Http\Controllers\frontEnd\TaxonomyController::class,
        \App\Http\Controllers\backend\ProgramController::class,
        \App\Http\Controllers\backend\TaxonomyTypeController::class,
    ];

    /**
     * Import $source, then record last_imports and a Completed ImportHistory row.
     *
     * @throws \Throwable when the source is invalid or the import fails
     */
    public function run(ImportDataSource $source, ?int $userId = null, bool $autoSync = false): void
    {
        $type = $source->import_type;
        $replace = $source->mode == 'replace';

        if (in_array($type, ['airtable_v3', 'airtable_v2', 'airtable'], true)) {
            // "airtable" is what the create/edit forms store for HSDS v2 Airtable.
            [$token, $base] = $this->airtableCredentials($source);
            $this->checkAirtable($token, $base);
            if ($replace) {
                CsvImport::deleteAll(self::REPLACE_TABLES);
            }
            foreach ($type === 'airtable_v3' ? self::AIRTABLE_V3 : self::AIRTABLE_V2 as $controller) {
                $method = $type === 'airtable_v3' ? 'airtable_v3' : 'airtable_v2';
                $controller === \App\Http\Controllers\frontEnd\OrganizationController::class
                    ? app($controller)->$method($token, $base, $source->organization_tags)
                    : app($controller)->$method($token, $base);
            }
        } elseif ($type === 'zipfile' || $type === 'zipfile_api') {
            $this->syncZip($source, $replace);
        } else {
            throw new RuntimeException("Unknown import type \"$type\". Nothing was imported or deleted.");
        }

        $source->last_imports = Carbon::now();
        $source->save();

        $history = new ImportHistory();
        $history->source_name = $source->format;
        $history->import_type = $source->import_type;
        $history->auto_sync = $autoSync ? '1' : $source->auto_sync;
        $history->status = 'Completed';
        $history->sync_by = $userId;
        $history->save();
    }

    private function syncZip(ImportDataSource $source, bool $replace): void
    {
        $stored = public_path(self::sourceFile($source));
        $downloaded = $source->import_type === 'zipfile_api' ? self::download((string) $source->endpoint) : null;
        $dir = null;
        try {
            $dir = HsdsZipImport::extract($downloaded ?? $stored);
            HsdsZipImport::check($dir);
            DB::transaction(function () use ($dir, $replace) {
                if ($replace) {
                    CsvImport::deleteAll(self::REPLACE_TABLES);
                }
                HsdsZipImport::import($dir);
            });
            HsdsZipImport::keep($dir);
            if ($downloaded) {
                // Only a feed that imported replaces the stored copy.
                File::ensureDirectoryExists(dirname($stored));
                File::move($downloaded, $stored);
                $downloaded = null;
            }
        } finally {
            if ($dir) {
                HsdsZipImport::cleanUp($dir);
            }
            if ($downloaded && is_file($downloaded)) {
                @unlink($downloaded);
            }
        }
    }

    /**
     * The zip's path under public/, as stored in source_file. A zip-API source saved before
     * source_file was recorded falls back to its sanitized key, the name creation used.
     */
    public static function sourceFile(ImportDataSource $source): string
    {
        if ($source->source_file) {
            return $source->source_file;
        }
        if ($source->import_type === 'zipfile_api' && $source->key) {
            $source->source_file = '/import_source_file/' . SafeUpload::name((string) $source->key, 'zip');
            $source->save();

            return $source->source_file;
        }

        throw new RuntimeException('This data source has no zip file. Nothing was imported or deleted.');
    }

    /**
     * Download the zip at $endpoint to a temporary file and return its path. Throws, leaving
     * nothing behind, when the request fails or the API answers "Failed".
     */
    public static function download(string $endpoint): string
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_URL, $endpoint);
        curl_setopt($ch, CURLOPT_REFERER, $endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $result = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($result === false || $result === '' || $status >= 400 || json_decode($result) == 'Failed') {
            throw new RuntimeException('Error! : api response error please check api endpoint! Nothing was imported or deleted.');
        }
        File::ensureDirectoryExists(storage_path('app/hsds-import'));
        $path = tempnam(storage_path('app/hsds-import'), 'download_');
        file_put_contents($path, $result);

        return $path;
    }

    /** @return array{0: string, 1: string} access token and base id */
    private function airtableCredentials(ImportDataSource $source): array
    {
        $info = Airtablekeyinfo::whereId($source->airtable_api_key)->first();
        // Older rows hold a legacy api_key; Airtable accepts neither form without a token now,
        // but the check below says so instead of failing on a null.
        $token = $info ? ($info->access_token ?: $info->api_key) : null;
        if (! $token || ! $info->base_url) {
            throw new RuntimeException('This data source has no Airtable access token or base id. Nothing was imported or deleted.');
        }

        return [$token, $info->base_url];
    }

    private function checkAirtable(string $token, string $base): void
    {
        $response = Http::withHeaders(['Authorization' => 'Bearer ' . $token])
            ->get('https://api.airtable.com/v0/' . $base . '/organizations');
        if ($response->status() != 200) {
            throw new RuntimeException('Airtable key or base id is invalid. Please enter valid information and try again. Nothing was imported or deleted.');
        }
    }
}
