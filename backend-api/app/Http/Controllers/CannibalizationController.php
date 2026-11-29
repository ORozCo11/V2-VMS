<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesAbilities;
use App\Models\ActivityLog;
use App\Models\CannibalizationPart;
use App\Models\CannibalizationRecord;
use App\Models\DonorPart;
use App\Models\TicketSubIssue;
use App\Models\Vehicle;
use App\Models\VehicleHistory;
use Illuminate\Http\Request;

/**
 * Follow-up actions on parts taken off a vehicle. New parts are logged on a
 * repair ticket (cannibalized sub-issue -> donor parts, see TicketController);
 * cannibalization_records / cannibalization_parts only hold older direct logs.
 * For either kind a part can be marked put back, and the "can the donor still
 * respond without it?" answer can be corrected.
 */
class CannibalizationController extends Controller
{
    use AuthorizesAbilities;

    private const RETIRED = ['Inactive', 'Decommissioned'];

    /**
     * A part that was taken off a vehicle has been put back. Until then an active donor is shown as
     * missing that part (and cannot be ready to respond if it needs it). No inventory is touched.
     */
    public function restorePart(Request $request, int $part)
    {
        $this->requireAbility($request, 'cannibalization.record');
        $row = CannibalizationPart::findOrFail($part);
        abort_if($row->restored_at, 422, 'This part is already marked as restored.');
        $record = CannibalizationRecord::findOrFail($row->cannibalization_id);
        abort_if($record->donor_type === 'retired', 422, 'This part came off a retired vehicle, so there is nothing to put back.');

        $row->update(['restored_at' => now(), 'restored_by' => $request->user()->id]);
        VehicleHistory::create([
            'vehicle_id' => $record->source_vehicle_id, 'activity_type' => 'Part Restored',
            'description' => "{$record->record_number}: {$row->quantity} × {$row->part_name} put back.",
            'related_table' => 'cannibalization_records', 'related_record_id' => (string) $record->cannibalization_id, 'updated_by' => $request->user()->id,
        ]);
        ActivityLog::create([
            'user_id' => $request->user()->id,
            'role' => $request->attributes->get('vms_acted_as_role', $request->user()->role),
            'action' => 'Part Restored',
            'module' => 'Cannibalization',
            'affected_record_id' => (string) $record->cannibalization_id,
            'details' => "{$record->record_number}: {$row->part_name} marked restored.",
        ]);

        return response()->json($row->fresh());
    }

    /** Same as restorePart(), for a part that was taken during a cannibalized repair on a ticket. */
    public function restoreDonorPart(Request $request, int $part)
    {
        $this->requireAbility($request, 'cannibalization.record');
        $row = DonorPart::findOrFail($part);
        abort_if($row->restored_at, 422, 'This part is already marked as restored.');
        $donor = $row->donor_vehicle_id ? Vehicle::find($row->donor_vehicle_id) : null;
        abort_if($donor && in_array($donor->status, self::RETIRED, true), 422, 'This part came off a retired vehicle, so there is nothing to put back.');

        $row->update(['restored_at' => now(), 'restored_by' => $request->user()->id]);
        if ($row->donor_vehicle_id) {
            VehicleHistory::create([
                'vehicle_id' => $row->donor_vehicle_id, 'activity_type' => 'Part Restored',
                'description' => "{$row->quantity} × {$row->part_name} put back.",
                'related_table' => 'ticket_sub_issue_donor_parts', 'related_record_id' => (string) $row->part_id, 'updated_by' => $request->user()->id,
            ]);
        }
        ActivityLog::create([
            'user_id' => $request->user()->id,
            'role' => $request->attributes->get('vms_acted_as_role', $request->user()->role),
            'action' => 'Part Restored',
            'module' => 'Cannibalization',
            'affected_record_id' => (string) $row->part_id,
            'details' => "{$row->part_name} marked restored.",
        ]);

        return response()->json($row->fresh());
    }

    /**
     * Correct the answer to "can this vehicle still respond without the part?". The person who
     * logged it (for a mechanic), the Custodian and the Admin may do it; the change is logged.
     */
    private function changeReadinessFlag(Request $request, $row, ?int $loggedBy, ?int $donorVehicleId, string $label)
    {
        $this->requireAbility($request, 'cannibalization.record');
        $user = $request->user();
        if ($user->role === 'Maintenance Personnel') {
            abort_unless($loggedBy !== null && (int) $loggedBy === (int) $user->id, 403, 'Only the person who logged this part, the Custodian or the Admin can change this.');
        }
        $data = $request->validate(['blocks_readiness' => ['required', 'boolean']]);
        abort_if($row->restored_at, 422, 'This part has already been put back.');
        $donor = $donorVehicleId ? Vehicle::find($donorVehicleId) : null;
        abort_if($donor && in_array($donor->status, self::RETIRED, true), 422, 'A retired vehicle is not part of readiness, so this does not apply.');

        $row->update(['blocks_readiness' => (bool) $data['blocks_readiness']]);
        $answer = $data['blocks_readiness'] ? 'cannot respond without it' : 'can still respond without it';
        if ($donorVehicleId) {
            VehicleHistory::create([
                'vehicle_id' => $donorVehicleId, 'activity_type' => 'Missing Part Updated',
                'description' => "{$label}: marked as '{$answer}'.",
                'related_table' => $row->getTable(), 'related_record_id' => (string) $row->part_id, 'updated_by' => $user->id,
            ]);
        }
        ActivityLog::create([
            'user_id' => $user->id,
            'role' => $request->attributes->get('vms_acted_as_role', $user->role),
            'action' => 'Missing Part Updated',
            'module' => 'Cannibalization',
            'affected_record_id' => (string) $row->part_id,
            'details' => "{$label}: marked as '{$answer}'.",
            'barangay_id' => $donor?->barangay_id,
        ]);

        return response()->json($row->fresh());
    }

    public function updatePartReadiness(Request $request, int $part)
    {
        $row = CannibalizationPart::findOrFail($part);
        $record = CannibalizationRecord::findOrFail($row->cannibalization_id);

        return $this->changeReadinessFlag($request, $row, $record->recorded_by, $record->source_vehicle_id, "{$record->record_number}: {$row->part_name}");
    }

    public function updateDonorPartReadiness(Request $request, int $part)
    {
        $row = DonorPart::findOrFail($part);
        $mechanicId = TicketSubIssue::where('sub_issue_id', $row->sub_issue_id)->value('assigned_mechanic_id');

        return $this->changeReadinessFlag($request, $row, $mechanicId ? (int) $mechanicId : null, $row->donor_vehicle_id, $row->part_name);
    }
}
