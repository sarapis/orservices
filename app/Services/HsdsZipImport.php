<?php

namespace App\Services;

use App\Imports\AccessibilityImport;
use App\Imports\AddressImport;
use App\Imports\ContactImport;
use App\Imports\LanguageImport;
use App\Imports\LocationAddressImport;
use App\Imports\LocationImport;
use App\Imports\LocationPhoneImport;
use App\Imports\OrganizationImport;
use App\Imports\OrganizationTagImport;
use App\Imports\PhoneImport;
use App\Imports\ScheduleImport;
use App\Imports\ServiceLocationImport;
use App\Imports\ServicePhoneImport;
use App\Imports\Services;
use App\Imports\ServiceTagImport;
use App\Imports\ServiceTaxonomyImport;
use App\Imports\TaxonomyImport;
use App\Imports\TaxonomyTermImport;
use App\Imports\TaxonomyTypeImport;
use App\Model\Accessibility;
use App\Model\Address;
use App\Model\Contact;
use App\Model\CSV_Source;
use App\Model\Language;
use App\Model\Location;
use App\Model\Organization;
use App\Model\Phone;
use App\Model\Schedule;
use App\Model\Service;
use App\Model\ServiceLocation;
use App\Model\ServiceTaxonomy;
use App\Model\Taxonomy;
use App\Model\TaxonomyTerm;
use App\Model\TaxonomyType;
use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;

/**
 * The HSDS v2 zip that the import data sources (ImportDataSource, "zipfile" and "zipfile_api")
 * load. Use it in three steps, so a bad zip is refused before anything is deleted:
 *
 *   $dir = HsdsZipImport::extract($zip);   // into a fresh folder under storage/
 *   HsdsZipImport::check($dir);            // every file present, every required column present
 *   HsdsZipImport::import($dir);           // only now touch the database
 */
class HsdsZipImport
{
    /**
     * In import order: file => [import class, c_s_v__sources row to update, model it counts].
     */
    public const FILES = [
        'services.csv' => [Services::class, 'Services', Service::class],
        'locations.csv' => [LocationImport::class, 'Locations', Location::class],
        'organizations.csv' => [OrganizationImport::class, 'Organizations', Organization::class],
        'contacts.csv' => [ContactImport::class, 'Contacts', Contact::class],
        'phones.csv' => [PhoneImport::class, 'Phones', Phone::class],
        'physical_addresses.csv' => [AddressImport::class, 'Address', Address::class],
        'languages.csv' => [LanguageImport::class, 'Languages', Language::class],
        'taxonomy_terms.csv' => [TaxonomyImport::class, 'Taxonomy', Taxonomy::class],
        'taxonomy_types.csv' => [TaxonomyTypeImport::class, 'Taxonomy_types', TaxonomyType::class],
        'taxonomy_terms_types.csv' => [TaxonomyTermImport::class, 'Taxonomy_terms', TaxonomyTerm::class],
        'service_attributes.csv' => [ServiceTaxonomyImport::class, 'Services_taxonomy', ServiceTaxonomy::class],
        'services_at_location.csv' => [ServiceLocationImport::class, 'Services_location', ServiceLocation::class],
        'accessibility_for_disabilities.csv' => [AccessibilityImport::class, 'Accessibility_for_disabilites', Accessibility::class],
        'schedules.csv' => [ScheduleImport::class, 'Regular_schedules', Schedule::class],
        'service_tags.csv' => [ServiceTagImport::class, null, null],
        'organization_tags.csv' => [OrganizationTagImport::class, null, null],
        'location_addresses.csv' => [LocationAddressImport::class, null, null],
        'location_phones.csv' => [LocationPhoneImport::class, null, null],
        'service_phones.csv' => [ServicePhoneImport::class, null, null],
    ];

    /** Files kept in public/csv after a successful import, as the importer always did. */
    public const KEPT = [
        'services.csv', 'locations.csv', 'organizations.csv', 'contacts.csv', 'phones.csv',
        'physical_addresses.csv', 'languages.csv', 'taxonomy_terms.csv', 'service_attributes.csv',
        'services_at_location.csv', 'accessibility_for_disabilities.csv', 'schedules.csv',
    ];

    /**
     * Extract $zipPath into a new folder under storage/app/hsds-import and return the folder
     * holding the CSVs (the zip's root, or its data/ folder). The caller deletes it with
     * cleanUp() when done.
     */
    public static function extract(string $zipPath): string
    {
        if (! is_file($zipPath)) {
            throw new RuntimeException('The data source zip file is missing (' . basename($zipPath) . ').');
        }
        $root = storage_path('app/hsds-import/' . Str::uuid());
        File::ensureDirectoryExists($root);
        try {
            SafeUpload::extractZip($zipPath, $root);
        } catch (\Throwable $e) {
            File::deleteDirectory($root);
            throw $e;
        }

        return ! is_file("$root/services.csv") && is_file("$root/data/services.csv") ? "$root/data" : $root;
    }

    /**
     * Throw, naming every problem at once, unless each file in FILES exists and has every
     * column its import class requires. Touches nothing in the database.
     *
     * @throws RuntimeException
     */
    public static function check(string $dir): void
    {
        $problems = [];
        foreach (self::FILES as $file => [$importClass]) {
            $path = "$dir/$file";
            if (! is_file($path)) {
                $problems[] = "$file is missing";

                continue;
            }
            $missing = CsvImport::missingColumns(new $importClass, $path);
            if ($missing) {
                $problems[] = "$file is missing column(s): " . implode(', ', $missing);
            }
        }
        if ($problems) {
            throw new RuntimeException('The HSDS zip was not imported: ' . implode('; ', $problems) . '. Nothing was imported or deleted.');
        }
    }

    /** Import every file in FILES from $dir, in order. Run check() first. */
    public static function import(string $dir): void
    {
        foreach (self::FILES as $file => [$importClass, $sourceName, $model]) {
            Excel::import(new $importClass, "$dir/$file");
            if ($sourceName && ($source = CSV_Source::where('name', $sourceName)->first())) {
                $source->records = $model::count();
                $source->syncdate = Carbon::now();
                $source->save();
            }
        }
    }

    /**
     * Move the KEPT files to public/csv (config hsds_import.kept_dir overrides it, for tests),
     * replacing the previous copies.
     */
    public static function keep(string $dir): void
    {
        $target = config('hsds_import.kept_dir') ?? public_path('csv');
        File::ensureDirectoryExists($target);
        foreach (self::KEPT as $file) {
            if (is_file("$dir/$file")) {
                File::move("$dir/$file", "$target/$file");
            }
        }
    }

    /** Delete the folder extract() created for $dir. */
    public static function cleanUp(string $dir): void
    {
        $root = basename($dir) === 'data' ? dirname($dir) : $dir;
        if (str_starts_with($root, storage_path('app/hsds-import/'))) {
            File::deleteDirectory($root);
        }
    }
}
