<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * This VMS instance serves the cities in CITY_CODES (Cebu City, Mandaue City) and the barangays inside them. It runs
 * after the reference seeders and removes every other province, city and barangay.
 *
 * Anything still referenced by real data (a user, vehicle, hub, file, import, log or number sequence) is left alone, so
 * running it on a live database can never delete a barangay somebody is using.
 */
class MunicipalityScopeSeeder extends Seeder
{
    public const CITY_CODE = '072217000'; // Cebu City (PSGC) — home of the demo data

    /** Every city this instance serves. Each city's Super Admin (users.city_id) manages only that city's barangays. */
    public const CITY_CODES = [self::CITY_CODE, '072230000' /* Mandaue City */];

    public function run(): void
    {
        $servedIds = DB::table('cities')->whereIn('code', self::CITY_CODES)->pluck('id');
        if ($servedIds->isEmpty()) {
            $this->command?->warn('None of the served cities are in the cities table; nothing was removed.');
            return;
        }

        $inUse = collect(['users', 'vehicles', 'vehicle_hubs', 'managed_files', 'vehicle_imports', 'activity_logs', 'barangay_number_sequences'])
            ->filter(fn ($table) => DB::getSchemaBuilder()->hasColumn($table, 'barangay_id'))
            ->flatMap(fn ($table) => DB::table($table)->whereNotNull('barangay_id')->distinct()->pluck('barangay_id'))
            ->unique()->values()->all();

        $removedBarangays = DB::table('barangays')->whereNotIn('city_id', $servedIds)->whereNotIn('id', $inUse)->delete();
        $usedCities = DB::table('barangays')->distinct()->pluck('city_id')->merge($servedIds)
            ->merge(DB::table('users')->whereNotNull('city_id')->pluck('city_id'))->unique()->all();
        $removedCities = DB::table('cities')->whereNotIn('id', $usedCities)->delete();
        $usedProvinces = DB::table('cities')->distinct()->pluck('province_id')->all();
        $removedProvinces = DB::table('provinces')->whereNotIn('id', $usedProvinces)->delete();

        $this->command?->info("Municipality scope: removed {$removedBarangays} barangays, {$removedCities} cities, {$removedProvinces} provinces.");
    }
}
