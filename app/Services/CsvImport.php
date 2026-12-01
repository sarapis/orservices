<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\HeadingRowImport;
use RuntimeException;

/**
 * Checks shared by every CSV importer, run before an import touches the database.
 *
 * Several importers truncate their tables and then import; a file missing a column used to
 * fail on the first row with the tables already empty. assertColumns() rejects such a file
 * up front, using each import class's REQUIRED_COLUMNS (the columns its model() reads
 * without a fallback).
 */
class CsvImport
{
    /**
     * The uploaded file in $field, checked against SafeUpload's CSV allowlist.
     *
     * @throws ValidationException
     */
    public static function upload(Request $request, string $field = 'csv_file'): UploadedFile
    {
        $file = $request->file($field);
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages([$field => 'Choose a CSV file to import.']);
        }
        SafeUpload::extension($file, SafeUpload::CSV, $field);

        return $file;
    }

    /**
     * The columns $import requires that the heading row of $file lacks. Headings are slugged
     * exactly as WithHeadingRow slugs them ("Location ID" -> location_id).
     */
    public static function missingColumns(object $import, UploadedFile|string $file): array
    {
        $required = defined($import::class . '::REQUIRED_COLUMNS') ? $import::REQUIRED_COLUMNS : [];
        $headings = Excel::toArray(new HeadingRowImport, $file)[0][0] ?? [];

        return array_values(array_diff($required, $headings));
    }

    /**
     * Throw unless the heading row of $file has every column $import requires.
     *
     * @throws RuntimeException
     */
    public static function assertColumns(object $import, UploadedFile|string $file): void
    {
        $missing = self::missingColumns($import, $file);
        if ($missing) {
            $name = $file instanceof UploadedFile ? $file->getClientOriginalName() : basename($file);
            throw new RuntimeException("$name is missing column(s): " . implode(', ', $missing) . '. Nothing was imported or deleted.');
        }
    }

    /**
     * Empty the tables of $models and import $file in one transaction, so a failure partway
     * through (a bad row, a timeout, a DB error) rolls back to the old data instead of leaving
     * the tables empty or half-filled. Rows are removed with DELETE, not TRUNCATE: MySQL
     * commits a TRUNCATE immediately, so it cannot be rolled back.
     *
     * @param  array<class-string<\Illuminate\Database\Eloquent\Model>>  $models
     */
    public static function replace(array $models, object $import, UploadedFile|string $file): void
    {
        DB::transaction(function () use ($models, $import, $file) {
            self::deleteAll($models);
            Excel::import($import, $file);
        });
    }

    /**
     * Delete every row of each model's table, bypassing soft deletes and model events.
     *
     * @param  array<class-string<\Illuminate\Database\Eloquent\Model>>  $models
     */
    public static function deleteAll(array $models): void
    {
        foreach ($models as $model) {
            $instance = new $model;
            DB::connection($instance->getConnectionName())->table($instance->getTable())->delete();
        }
    }
}
