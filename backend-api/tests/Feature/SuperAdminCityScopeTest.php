<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\City;
use App\Models\Province;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** A Super Admin registered to a city (users.city_id) manages only that city's barangays and accounts. */
class SuperAdminCityScopeTest extends TestCase
{
    use RefreshDatabase;

    private Barangay $mandaueBarangay;
    private Barangay $cebuBarangay;
    private User $mandaueSuperAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $province = Province::create(['name' => 'Cebu', 'code' => '072200000']);
        $mandaue = City::create(['province_id' => $province->id, 'name' => 'Mandaue City', 'code' => '072230000']);
        $cebu = City::create(['province_id' => $province->id, 'name' => 'Cebu City', 'code' => '072217000']);
        $this->mandaueBarangay = Barangay::create(['city_id' => $mandaue->id, 'name' => 'Banilad']);
        $this->cebuBarangay = Barangay::create(['city_id' => $cebu->id, 'name' => 'Lahug (Pob.)']);
        $this->mandaueSuperAdmin = User::create([
            'name' => 'Mandaue SA', 'email' => 'mandaue-sa@example.com', 'password' => 'x',
            'role' => 'Super Admin', 'roles' => ['Super Admin'], 'city_id' => $mandaue->id,
            'is_active' => true, 'approved_at' => now(),
        ]);
    }

    #[Test]
    public function a_city_super_admin_only_lists_barangays_of_their_city(): void
    {
        Sanctum::actingAs($this->mandaueSuperAdmin);

        $names = collect($this->getJson('/api/superadmin/barangays')->assertOk()->json())->pluck('name');

        $this->assertSame(['Banilad'], $names->all());
    }

    #[Test]
    public function a_city_super_admin_cannot_add_an_admin_to_another_citys_barangay(): void
    {
        Sanctum::actingAs($this->mandaueSuperAdmin);

        $this->postJson("/api/superadmin/barangays/{$this->cebuBarangay->id}/admin", ['name' => 'Cebu Admin', 'email' => 'cebu-admin@example.com'])
            ->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'cebu-admin@example.com']);

        $this->postJson("/api/superadmin/barangays/{$this->mandaueBarangay->id}/admin", ['name' => 'Banilad Admin', 'email' => 'banilad-admin@example.com'])
            ->assertCreated();
    }

    #[Test]
    public function a_city_super_admin_cannot_manage_an_account_in_another_city(): void
    {
        $cebuStaff = User::create([
            'name' => 'Cebu Staff', 'email' => 'cebu-staff@example.com', 'password' => 'x',
            'role' => 'Custodian', 'roles' => ['Custodian'], 'barangay_id' => $this->cebuBarangay->id,
            'city_id' => $this->cebuBarangay->city_id, 'is_active' => true, 'approved_at' => now(),
        ]);
        Sanctum::actingAs($this->mandaueSuperAdmin);

        $this->assertNotContains('cebu-staff@example.com', collect($this->getJson('/api/superadmin/users')->assertOk()->json())->pluck('email'));
        $this->putJson("/api/superadmin/users/{$cebuStaff->id}/deactivate")->assertForbidden();
        $this->assertTrue($cebuStaff->fresh()->is_active);
    }
}
