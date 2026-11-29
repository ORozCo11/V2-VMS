<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Barangay;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * Fixed, publicly-known demo credentials (including a Super Admin, the
     * one account that can see across every barangay) — local/testing
     * convenience only, same guard as
     * 2026_08_31_000001_create_super_admin_account.php. Unlike that
     * migration, this seeder isn't guaranteed to only run in those
     * environments: it's called unconditionally from DatabaseSeeder, and
     * `php artisan db:seed` / `migrate:fresh --seed` are ordinary things to
     * run when first standing up a new environment. Provision a real Super
     * Admin in production with `php artisan superadmin:create` instead.
     */
    public function run(): void
    {
        if (!app()->environment(['local', 'testing'])) {
            $this->command?->warn('UserSeeder skipped — demo accounts (including Super Admin) only seed in local/testing.');
            return;
        }

        // Same convention as FleetReferenceSeeder::seedDefaultHubs() — these
        // demo accounts represent real Pahina Central staff, so they're stamped with
        // Pahina Central's own barangay_id. Without it, BelongsToBarangay's global
        // scope (`Auth::check() && Auth::user()->barangay_id`) never applies
        // for them, so they'd see/act across every barangay's data — and
        // Vehicle's creating-time auto-stamp never fires here anyway since
        // there's no authenticated user while seeding.
        $paknaanId = Barangay::where('name', 'Pahina Central (Pob.)')->whereHas('city', fn ($q) => $q->where('name', 'Cebu City'))->value('id');

        $users = [
            [
                'name' => 'Super Admin',
                'email' => 'superadmin@barangay.gov',
                'password' => 'superadmin123',
                'role' => 'Super Admin',
                // Intentionally left without a barangay_id — see
                // 2026_08_31_000001_create_super_admin_account.php and
                // BelongsToBarangay's docblock: a null barangay_id is what
                // lets the Super Admin see across every barangay.
                'barangay_id' => null,
            ],
            [
                'name' => 'Paul Orozco',
                'email' => 'admin@barangay.gov',
                'password' => 'admin123',
                'role' => 'Admin',
                'barangay_id' => $paknaanId,
            ],
            [
                'name' => 'Precious Dignos',
                'email' => 'custodian@barangay.gov',
                'password' => 'custodian123',
                'role' => 'Custodian',
                'barangay_id' => $paknaanId,
            ],
            [
                'name' => 'Justine Mae Belia',
                'email' => 'custodian2@barangay.gov',
                'password' => 'custodian123',
                'role' => 'Custodian',
                'barangay_id' => $paknaanId,
            ],
            [
                'name' => 'Jake Engana',
                'email' => 'maintenance@barangay.gov',
                'password' => 'maintenance123',
                'role' => 'Maintenance Personnel',
                'barangay_id' => $paknaanId,
            ],
            [
                'name' => 'Rohan Naveo',
                'email' => 'maintenance2@barangay.gov',
                'password' => 'maintenance123',
                'role' => 'Maintenance Personnel',
                'barangay_id' => $paknaanId,
            ],
            [
                'name' => 'Mia Santos',
                'email' => 'maintenance3@barangay.gov',
                'password' => 'maintenance123',
                'role' => 'Maintenance Personnel',
                'barangay_id' => $paknaanId,
            ],
        ];

        $profilePhotos = [
            'admin@barangay.gov' => 'cat-01.jpg',
            'custodian@barangay.gov' => 'cat-05.jpg',
            'custodian2@barangay.gov' => 'cat-06.jpg',
            'maintenance@barangay.gov' => 'cat-04.jpg',
            'maintenance2@barangay.gov' => 'cat-03.jpg',
            'maintenance3@barangay.gov' => 'cat-02.jpg',
        ];
        $barangay = Barangay::find($paknaanId);

        // City-scoped Super Admins: each manages only its own city's barangays and accounts (see SuperAdminController::abortUnlessInMyCity).
        $citySuperAdmins = [
            '072217000' => ['cebu.superadmin@barangay.gov', 'Cebu City Super Admin'],
            '072230000' => ['mandaue.superadmin@barangay.gov', 'Mandaue Super Admin'],
        ];
        foreach ($citySuperAdmins as $cityCode => [$email, $name]) {
            $cityId = \App\Models\City::where('code', $cityCode)->value('id');
            if (!$cityId) continue;
            User::updateOrCreate(['email' => $email], [
                'name' => $name,
                'password' => Hash::make('superadmin123'),
                'role' => 'Super Admin',
                'roles' => ['Super Admin'],
                'barangay_id' => null,
                'city_id' => $cityId,
                'is_active' => true,
                'approved_at' => now(),
            ]);
        }

        foreach ($users as $user) {
            User::updateOrCreate(
                ['email' => $user['email']],
                [
                    'name' => $user['name'],
                    'password' => Hash::make($user['password']),
                    'role' => $user['role'],
                    'roles' => [$user['role']],
                    'barangay_id' => $user['barangay_id'],
                    'city_id' => $user['barangay_id'] ? $barangay?->city_id : null,
                    'address' => $user['barangay_id'] ? 'Pahina Central, Cebu City, Cebu' : null,
                    'photo_url' => isset($profilePhotos[$user['email']])
                        ? rtrim(config('app.url'), '/').'/mockups/profiles/'.$profilePhotos[$user['email']]
                        : null,
                    'is_active' => true,
                    'approved_at' => now(),
                ],
            );
        }

        $this->call(ImpersonationAccountSeeder::class);
    }
}
