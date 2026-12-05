<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EeaStationMetadataSeeder extends Seeder
{
    public function run(): void
    {
        $sourceId = DB::table('air_quality_sources')->where('code', 'eea')->value('id');

        if ($sourceId === null) {
            return;
        }

        $stations = [
            ['eoi' => 'BG0020A', 'city' => 'veliko-tarnovo', 'national' => 'VT1', 'area' => 'suburban', 'altitude' => 214, 'has_metadata' => true],
            ['eoi' => 'BG0039A', 'city' => 'stara-zagora', 'national' => 'StZag1', 'area' => 'urban', 'altitude' => 223, 'has_metadata' => true],
            ['eoi' => 'BG0045A', 'city' => 'ruse', 'national' => 'Ru2', 'area' => 'urban', 'altitude' => 41, 'has_metadata' => true],
            ['eoi' => 'BG0046A', 'city' => 'pernik', 'national' => 'Pe1', 'area' => 'suburban', 'altitude' => 770, 'has_metadata' => true],
            ['eoi' => 'BG0050A', 'city' => 'sofia', 'national' => 'Sf7', 'area' => 'urban', 'altitude' => 581, 'has_metadata' => true],
            ['eoi' => 'BG0051A', 'city' => 'plovdiv', 'national' => 'Pld2', 'area' => 'urban', 'altitude' => 166, 'has_metadata' => true],
            ['eoi' => 'BG0070A', 'city' => 'sofia', 'national' => 'Ko1', 'area' => 'rural-nearcity', 'altitude' => 1321, 'has_metadata' => true],
            ['eoi' => 'BG0075A', 'city' => 'varna', 'national' => null, 'area' => null, 'altitude' => null, 'has_metadata' => false],
        ];

        foreach ($stations as $station) {
            $cityId = DB::table('cities')->where('country_code', 'BG')->where('slug', $station['city'])->value('id');
            DB::table('air_quality_stations')->upsert(
                [[
                    'source_id' => $sourceId,
                    'city_id' => $cityId,
                    'external_id' => $station['eoi'],
                    'eoi_code' => $station['eoi'],
                    'national_code' => $station['national'],
                    'station_type' => $station['has_metadata'] ? 'background' : null,
                    'station_area' => $station['area'],
                    'altitude_m' => $station['altitude'],
                    'source_timezone' => $station['has_metadata'] ? 'UTC+01' : null,
                    'metadata_source' => $station['has_metadata'] ? 'EEA metadata.csv discovery snapshot' : null,
                    'metadata_retrieved_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]],
                ['source_id', 'external_id'],
                [
                    'city_id',
                    'eoi_code',
                    'national_code',
                    'station_type',
                    'station_area',
                    'altitude_m',
                    'source_timezone',
                    'metadata_source',
                    'metadata_retrieved_at',
                    'updated_at',
                ],
            );

            $stationId = DB::table('air_quality_stations')
                ->where('source_id', $sourceId)
                ->where('external_id', $station['eoi'])
                ->value('id');
            $samplingPointId = DB::table('sampling_points')
                ->where('source_id', $sourceId)
                ->where('external_id', 'SPO-'.$station['eoi'])
                ->value('id');

            if ($samplingPointId !== null) {
                DB::table('sampling_points')->where('id', $samplingPointId)->update([
                    'station_id' => $stationId,
                    'city_id' => $cityId,
                    'updated_at' => now(),
                ]);
            }
        }
    }
}
