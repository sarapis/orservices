<?php

namespace App\Console\Commands;

use App\Services\DataSourceSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use App\Model\ImportDataSource;
use App\Model\ImportHistory;
use App\Model\Location;
use App\Model\Map;
use Carbon\Carbon;
use Spatie\Geocoder\Geocoder;

class AutoSync extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'AutoSync:data';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Auto sync is init';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $importData = null;
        try {
            $importData = ImportDataSource::where('auto_sync', '1')->first();
            if (! $importData) {
                return;
            }
            if ($importData->last_imports) {
                $to = \Carbon\Carbon::createFromFormat('Y-m-d H:s:i', $importData->last_imports);
                $from = \Carbon\Carbon::createFromFormat('Y-m-d H:s:i', Carbon::now());
                if ((int) abs($to->diffInHours($from)) < intval($importData->sync_hours)) {
                    return;
                }
            }
            // Checks the token / download / every zip file before deleting anything, so a
            // failing source leaves the directory as it was and the next run simply retries.
            app(DataSourceSync::class)->run($importData, null, true);
            $importData->updated_at = Carbon::now();
            $importData->save();
            Log::info('AutoSync of ' . $importData->import_type . ' completed: ' . Carbon::now());
            $this->apply_geocode();
        } catch (\Throwable $th) {
            Log::error('Error from auto sync cronjob: ' . $th->getMessage());
            if ($importData) {
                $importHistory = new ImportHistory();
                $importHistory->source_name = $importData->format;
                $importHistory->import_type = $importData->import_type;
                $importHistory->auto_sync = '1';
                $importHistory->status = 'Error';
                $importHistory->error_message = $th->getMessage();
                $importHistory->save();
            }
        }
    }

    public function apply_geocode()
    {
        try {
            $ungeocoded_location_info_list = Location::whereNull('location_latitude')->get();
            $badgeocoded_location_info_list = Location::where('location_latitude', '=', '')->get();
            $client = new \GuzzleHttp\Client();
            $geocoder = new Geocoder($client);
            $map = Map::find(1);
            $geocode_api_key = $map && $map->geocode_map_key ? $map->geocode_map_key : null;
            $geocoder->setApiKey($geocode_api_key);

            if ($ungeocoded_location_info_list) {
                foreach ($ungeocoded_location_info_list as $key => $location_info) {

                    if ($location_info->location_name) {
                        $address_info = $location_info->location_name;
                        // $response = $geocoder->getCoordinatesForAddress('30-61 87th Street, Queens, NY, 11369');
                        $response = $geocoder->getCoordinatesForAddress($address_info);
                        // if (($response['lat'] > 40.5) && ($response['lat'] < 42.0)) {
                        //     $latitude = $response['lat'];
                        //     $longitude = $response['lng'];
                        // } else {
                        //     $latitude = '';
                        //     $longitude = '';
                        // }

                        $latitude = $response['lat'];
                        $longitude = $response['lng'];

                        $location_info->location_latitude = $latitude;
                        $location_info->location_longitude = $longitude;
                        $location_info->save();
                    }
                }
            }

            if ($badgeocoded_location_info_list) {
                foreach ($badgeocoded_location_info_list as $key => $location_info) {
                    if ($location_info->location_name) {
                        $address_info = $location_info->location_name;
                        // $response = $geocoder->getCoordinatesForAddress('30-61 87th Street, Queens, NY, 11369');
                        $response = $geocoder->getCoordinatesForAddress($address_info);
                        $latitude = $response['lat'];
                        $longitude = $response['lng'];
                        $location_info->location_latitude = $latitude;
                        $location_info->location_longitude = $longitude;
                        $location_info->save();
                    }
                }
            }

            return;
        } catch (\Throwable $th) {
            Log::error('Error in applying geocode in import : ' . $th);
        }
    }
}
