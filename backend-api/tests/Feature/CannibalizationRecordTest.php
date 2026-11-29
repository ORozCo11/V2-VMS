<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\CannibalizationPart;
use App\Models\CannibalizationRecord;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleCategory;
use App\Models\VehicleHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Older direct cannibalization records (cannibalization_records / _parts) are no longer created
 * through the API (parts are logged on repair tickets), but existing rows still count toward a
 * donor's readiness and can be marked put back or corrected.
 */
class CannibalizationRecordTest extends TestCase
{
    use RefreshDatabase;

    private Vehicle $donor;
    private Vehicle $repaired;
    private User $admin;
    private User $custodian;
    private User $mechanic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'Admin']);
        $this->custodian = User::factory()->create(['role' => 'Custodian']);
        $this->mechanic = User::factory()->create(['role' => 'Maintenance Personnel']);
        $category = VehicleCategory::create(['category_name' => 'Fire Truck', 'description' => 'test']);
        $make = fn ($name, $plate) => Vehicle::create([
            'vehicle_name' => $name, 'plate_number' => $plate, 'category_id' => $category->category_id,
            'brand' => 'Isuzu', 'model' => 'FTR', 'year_model' => 2019, 'capacity' => '5000 L', 'vehicle_color' => 'Red', 'current_location' => 'Depot',
        ]);
        $this->donor = $make('Old Pumper', 'OLD 1001');
        $this->repaired = $make('Active Pumper', 'ACT 2002');
    }

    /** An existing record, as the removed POST /cannibalizations used to write it. */
    private function logPart(string $name, bool $blocks, string $donorType = 'active', ?User $by = null): CannibalizationPart
    {
        $record = CannibalizationRecord::create([
            'record_number' => 'CAN-' . str_pad((string) (CannibalizationRecord::count() + 1), 4, '0', STR_PAD_LEFT),
            'source_vehicle_id' => $this->donor->vehicle_id, 'donor_type' => $donorType,
            'destination_type' => 'vehicle', 'destination_vehicle_id' => $this->repaired->vehicle_id,
            'reason' => 'Used on a repair.', 'source_reason' => 'Taken for a repair.', 'performed_by_name' => ($by ?? $this->mechanic)->name,
'recorded_by' => ($by ?? $this->mechanic)->id, 'removed_at' => now(),
        ]);

        return CannibalizationPart::create([
            'cannibalization_id' => $record->cannibalization_id, 'part_name' => $name, 'quantity' => 1,
            'blocks_readiness' => $donorType === 'retired' ? false : $blocks, 'unit' => 'pc',
        ]);
    }

    private function vehicleRow(Vehicle $vehicle): array
    {
        return collect($this->getJson('/api/vehicles')->assertOk()->json())->firstWhere('vehicle_id', $vehicle->vehicle_id);
    }

    #[Test]
    public function the_direct_record_endpoints_are_gone(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $this->getJson('/api/cannibalizations')->assertNotFound();
        $this->getJson('/api/cannibalizations/1')->assertNotFound();
        $this->postJson('/api/cannibalizations', [])->assertNotFound();
    }

    #[Test]
    public function only_a_part_the_vehicle_cannot_respond_without_makes_it_not_ready(): void
    {
        Sanctum::actingAs($this->custodian, ['*']);
        $this->logPart('Side mirror', false);

        // A minor part: still able to confirm readiness, and the reason does not name it.
        $row = $this->vehicleRow($this->donor);
        $this->assertSame(['Side mirror'], $row['minor_missing_parts']);
        $this->assertEmpty($row['missing_parts']);
        $this->assertStringNotContainsString('Missing part', (string) $row['not_ready_reason']);
        $this->assertNull($row['readiness_block_reason']);
        $this->getJson("/api/vehicles/{$this->donor->vehicle_id}/readiness")->assertOk()->assertJsonPath('minor_missing_parts', ['Side mirror']);
        $this->postJson("/api/vehicles/{$this->donor->vehicle_id}/readiness-check", ['confirmed' => true, 'all_passed' => true])->assertSuccessful();

        // A part it cannot respond without: Not Ready, and readiness cannot be confirmed.
        $this->logPart('Transmission', true);
        $row = $this->vehicleRow($this->donor);
        $this->assertSame('not_ready', $row['readiness_state']);
        $this->assertSame('Missing part: Transmission', $row['not_ready_reason']);
        $this->assertStringContainsString('Transmission', $row['readiness_block_reason']);
        $this->postJson("/api/vehicles/{$this->donor->vehicle_id}/readiness-check", ['confirmed' => true, 'all_passed' => true])->assertUnprocessable();
    }

    #[Test]
    public function a_part_put_back_no_longer_counts_as_missing(): void
    {
        Sanctum::actingAs($this->custodian, ['*']);
        $part = $this->logPart('Transmission', true);
        $this->assertTrue(CannibalizationPart::stillMissing((int) $this->donor->vehicle_id, ' transmission '));

        $this->putJson("/api/cannibalization-parts/{$part->part_id}/restore")->assertOk();
        $this->putJson("/api/cannibalization-parts/{$part->part_id}/restore")->assertUnprocessable();
        $this->assertFalse(CannibalizationPart::stillMissing((int) $this->donor->vehicle_id, 'Transmission'));
        $this->assertDatabaseHas('vehicle_histories', ['vehicle_id' => $this->donor->vehicle_id, 'activity_type' => 'Part Restored']);
        $this->assertTrue(ActivityLog::where('action', 'Part Restored')->exists());
        $this->assertNotSame('not_ready', $this->vehicleRow($this->donor)['readiness_state']);
    }

    #[Test]
    public function a_retired_donor_part_has_nothing_to_put_back_or_correct(): void
    {
        Sanctum::actingAs($this->custodian, ['*']);
        $this->donor->update(['status' => 'Decommissioned']);
        $part = $this->logPart('Radiator', true, 'retired');

        $this->putJson("/api/cannibalization-parts/{$part->part_id}/restore")->assertUnprocessable();
        $this->putJson("/api/cannibalization-parts/{$part->part_id}/readiness", ['blocks_readiness' => true])->assertUnprocessable();
        $row = $this->getJson("/api/vehicles/{$this->donor->vehicle_id}/missing-parts")->assertOk()->json();
        $this->assertFalse($row[0]['can_restore']);
    }

    #[Test]
    public function the_can_it_still_respond_answer_can_be_corrected_by_the_logger_custodian_or_admin(): void
    {
        $partId = $this->logPart('Side mirror', false, 'active', $this->mechanic)->part_id;

        // the mechanic who logged it may correct it
        Sanctum::actingAs($this->mechanic, ['*']);
        $this->putJson("/api/cannibalization-parts/{$partId}/readiness", ['blocks_readiness' => true])->assertOk()->assertJsonPath('blocks_readiness', true);
        $this->assertSame('not_ready', $this->vehicleRow($this->donor)['readiness_state']);

        // another mechanic may not
        Sanctum::actingAs(User::factory()->create(['role' => 'Maintenance Personnel']), ['*']);
        $this->putJson("/api/cannibalization-parts/{$partId}/readiness", ['blocks_readiness' => false])->assertForbidden();

        // the Custodian and the Admin may, and each change is written to the log and the vehicle history
        Sanctum::actingAs($this->custodian, ['*']);
        $this->putJson("/api/cannibalization-parts/{$partId}/readiness", ['blocks_readiness' => false])->assertOk();
        Sanctum::actingAs($this->admin, ['*']);
        $this->putJson("/api/cannibalization-parts/{$partId}/readiness", ['blocks_readiness' => true])->assertOk();
        $this->assertSame(3, ActivityLog::where('action', 'Missing Part Updated')->count());
        $this->assertSame(3, VehicleHistory::where('vehicle_id', $this->donor->vehicle_id)->where('activity_type', 'Missing Part Updated')->count());

        $this->putJson("/api/cannibalization-parts/{$partId}/readiness", [])->assertUnprocessable();
    }

    #[Test]
    public function super_admin_is_blocked(): void
    {
        $partId = $this->logPart('Hose', false)->part_id;
        Sanctum::actingAs(User::factory()->create(['role' => 'Super Admin']), ['*']);
        $this->putJson("/api/cannibalization-parts/{$partId}/restore")->assertForbidden();
        $this->putJson("/api/cannibalization-parts/{$partId}/readiness", ['blocks_readiness' => true])->assertForbidden();
    }
}
