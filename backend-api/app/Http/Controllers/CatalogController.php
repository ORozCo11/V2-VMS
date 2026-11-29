<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesAbilities;
use App\Models\FaultCategory;
use App\Models\MaintenanceTicket;
use App\Models\MaintenanceType;
use App\Models\ReportedPerson;
use App\Models\TicketSubIssue;
use App\Models\VehicleIssueReport;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VehicleMaintenanceSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * CRUD for the two small, user-growable catalogs (fault categories, used
 * as tickets' fault_category / issue reports' issue_type; and maintenance
 * types, used by sub-issues, maintenance records, and schedules) that the
 * CreatableSelect dropdown lets any user add to on the fly.
 *
 * Deliberately its own endpoints instead of deferring the save to whatever
 * form the dropdown happens to be embedded in — the ticket/issue/record
 * that form submits and the catalog entry it references are two separate
 * things, and tying the catalog write to that unrelated submission meant a
 * newly-typed value was silently lost if the user backed out of that form
 * without submitting it.
 */
class CatalogController extends Controller
{
    use AuthorizesAbilities;

    public function faultCategories()
    {
        return FaultCategory::orderBy('name')->get(['id', 'name']);
    }

    public function storeFaultCategory(Request $request)
    {
        $this->requireAbility($request, 'catalog.create');
        $data = $request->validate(['name' => ['required', 'string', 'max:150']]);

        return response()->json(FaultCategory::findOrCreateByName($data['name']), 201);
    }

    /**
     * Fault categories/maintenance types are referenced by NAME (not a
     * foreign key) from several other tables — a rename has to cascade to
     * every one of them, or old records would keep showing the un-fixed
     * typo forever while the catalog itself moved on. This is the entire
     * reason "edit" is a real endpoint and not just a client-side relabel.
     */
    public function updateFaultCategory(Request $request, FaultCategory $faultCategory)
    {
        $this->requireAbility($request, 'catalog.edit');
        $data = $request->validate(['name' => ['required', 'string', 'max:150']]);
        $newName = trim($data['name']);

        $duplicate = FaultCategory::whereRaw('LOWER(name) = ?', [mb_strtolower($newName)])
            ->where('id', '!=', $faultCategory->id)
            ->first();
        abort_if($duplicate, 422, "\"{$newName}\" already exists as a fault category — pick a different name, or delete this one and use that instead.");

        $oldName = $faultCategory->name;

        DB::transaction(function () use ($faultCategory, $newName, $oldName) {
            $faultCategory->update(['name' => $newName]);
            MaintenanceTicket::withoutGlobalScopes()->where('fault_category', $oldName)->update(['fault_category' => $newName]);
            VehicleIssueReport::withoutGlobalScopes()->where('issue_type', $oldName)->update(['issue_type' => $newName]);
        });

        return $faultCategory->fresh();
    }

    public function destroyFaultCategory(Request $request, FaultCategory $faultCategory)
    {
        $this->requireAbility($request, 'catalog.delete');

        $this->abortIfInUse($faultCategory->name, [
            'ticket'       => MaintenanceTicket::withoutGlobalScopes()->where('fault_category', $faultCategory->name)->count(),
            'issue report' => VehicleIssueReport::withoutGlobalScopes()->where('issue_type', $faultCategory->name)->count(),
        ]);

        $faultCategory->delete();

        return response()->noContent();
    }

    public function maintenanceTypes()
    {
        return MaintenanceType::inUsualOrder(MaintenanceType::get(['id', 'name']));
    }

    public function storeMaintenanceType(Request $request)
    {
        $this->requireAbility($request, 'catalog.create');
        $data = $request->validate(['name' => ['required', 'string', 'max:150']]);

        return response()->json(MaintenanceType::findOrCreateByName($data['name']), 201);
    }

    public function updateMaintenanceType(Request $request, MaintenanceType $maintenanceType)
    {
        $this->requireAbility($request, 'catalog.edit');
        $data = $request->validate(['name' => ['required', 'string', 'max:150']]);
        $newName = trim($data['name']);

        $duplicate = MaintenanceType::whereRaw('LOWER(name) = ?', [mb_strtolower($newName)])
            ->where('id', '!=', $maintenanceType->id)
            ->first();
        abort_if($duplicate, 422, "\"{$newName}\" already exists as a maintenance type — pick a different name, or delete this one and use that instead.");

        $oldName = $maintenanceType->name;

        DB::transaction(function () use ($maintenanceType, $newName, $oldName) {
            $maintenanceType->update(['name' => $newName]);
            TicketSubIssue::withoutGlobalScopes()->where('maintenance_type', $oldName)->update(['maintenance_type' => $newName]);
            VehicleMaintenanceRecord::withoutGlobalScopes()->where('maintenance_type', $oldName)->update(['maintenance_type' => $newName]);
            VehicleMaintenanceSchedule::withoutGlobalScopes()->where('maintenance_type', $oldName)->update(['maintenance_type' => $newName]);
        });

        return $maintenanceType->fresh();
    }

    public function destroyMaintenanceType(Request $request, MaintenanceType $maintenanceType)
    {
        $this->requireAbility($request, 'catalog.delete');

        $this->abortIfInUse($maintenanceType->name, [
            'work order'         => TicketSubIssue::withoutGlobalScopes()->where('maintenance_type', $maintenanceType->name)->count(),
            'maintenance record' => VehicleMaintenanceRecord::withoutGlobalScopes()->where('maintenance_type', $maintenanceType->name)->count(),
            'schedule'           => VehicleMaintenanceSchedule::withoutGlobalScopes()->where('maintenance_type', $maintenanceType->name)->count(),
        ]);

        $maintenanceType->delete();

        return response()->noContent();
    }

    public function externalReasons()
    {
        return DB::table('external_reasons')->orderBy('name')->get(['id', 'name']);
    }

    public function storeExternalReason(Request $request)
    {
        $this->requireAbility($request, 'catalog.create');
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $name = trim($data['name']);
        $existing = DB::table('external_reasons')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if (!$existing) {
            DB::table('external_reasons')->insert(['name' => $name]);
            $existing = DB::table('external_reasons')->where('name', $name)->first();
        }

        return response()->json($existing, 201);
    }

    public function updateExternalReason(Request $request, int $reason)
    {
        $this->requireAbility($request, 'catalog.edit');
        $current = DB::table('external_reasons')->where('id', $reason)->first();
        abort_unless($current, 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $newName = trim($data['name']);
        abort_if(DB::table('external_reasons')->whereRaw('LOWER(name) = ?', [mb_strtolower($newName)])->where('id', '!=', $reason)->exists(), 422, "\"{$newName}\" already exists — pick a different name, or delete this one and use that instead.");

        DB::transaction(function () use ($reason, $current, $newName) {
            DB::table('external_reasons')->where('id', $reason)->update(['name' => $newName]);
            TicketSubIssue::withoutGlobalScopes()->where('external_reason', $current->name)->update(['external_reason' => $newName]);
        });

        return DB::table('external_reasons')->where('id', $reason)->first(['id', 'name']);
    }

    public function destroyExternalReason(Request $request, int $reason)
    {
        $this->requireAbility($request, 'catalog.delete');
        $current = DB::table('external_reasons')->where('id', $reason)->first();
        abort_unless($current, 404);
        $this->abortIfInUse($current->name, [
            'external repair' => TicketSubIssue::withoutGlobalScopes()->where('external_reason', $current->name)->count(),
        ]);
        DB::table('external_reasons')->where('id', $reason)->delete();

        return response()->noContent();
    }

    public function partNames()
    {
        return DB::table('part_names')->orderBy('name')->get(['id', 'name']);
    }

    public function storePartName(Request $request)
    {
        $this->requireAbility($request, 'catalog.create');
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $name = trim((string) preg_replace('/\s+/', ' ', $data['name']));
        $existing = DB::table('part_names')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if (!$existing) {
            DB::table('part_names')->insert(['name' => $name]);
            $existing = DB::table('part_names')->where('name', $name)->first();
        }

        return response()->json($existing, 201);
    }

    public function updatePartName(Request $request, int $part)
    {
        $this->requireAbility($request, 'catalog.edit');
        $current = DB::table('part_names')->where('id', $part)->first();
        abort_unless($current, 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $newName = trim((string) preg_replace('/\s+/', ' ', $data['name']));
        abort_if(DB::table('part_names')->whereRaw('LOWER(name) = ?', [mb_strtolower($newName)])->where('id', '!=', $part)->exists(), 422, "\"{$newName}\" already exists — pick a different name, or delete this one and use that instead.");

        DB::transaction(function () use ($part, $current, $newName) {
            DB::table('part_names')->where('id', $part)->update(['name' => $newName]);
            DB::table('cannibalization_parts')->where('part_name', $current->name)->update(['part_name' => $newName]);
            DB::table('ticket_sub_issue_donor_parts')->where('part_name', $current->name)->update(['part_name' => $newName]);
        });

        return DB::table('part_names')->where('id', $part)->first(['id', 'name']);
    }

    public function destroyPartName(Request $request, int $part)
    {
        $this->requireAbility($request, 'catalog.delete');
        $current = DB::table('part_names')->where('id', $part)->first();
        abort_unless($current, 404);
        $this->abortIfInUse($current->name, [
            'cannibalization record' => DB::table('cannibalization_parts')->where('part_name', $current->name)->count(),
            'repair donor part' => DB::table('ticket_sub_issue_donor_parts')->where('part_name', $current->name)->count(),
        ]);
        DB::table('part_names')->where('id', $part)->delete();

        return response()->noContent();
    }

    // The column is `months`; the JSON also carries it as `name` because the
    // SPA's shared catalog picker reads and writes a `name` field.
    private function recurrenceIntervalQuery()
    {
        return DB::table('recurrence_intervals')->select('id', 'months', DB::raw('months as name'));
    }

    // Accept `months`, or `name` from the shared catalog picker.
    private function recurrenceMonthsInput(Request $request, ?int $ignoreId = null): int
    {
        $field = $request->has('months') ? 'months' : 'name';
        $unique = \Illuminate\Validation\Rule::unique('recurrence_intervals', 'months');
        $rules = ['required', 'integer', 'min:1', 'max:60'];
        if ($ignoreId !== null) {
            $rules[] = $unique->ignore($ignoreId);
        }
        return (int) $request->validate([$field => $rules])[$field];
    }

    public function recurrenceIntervals()
    {
        return $this->recurrenceIntervalQuery()->orderBy('months')->get();
    }

    public function storeRecurrenceInterval(Request $request)
    {
        $this->requireAbility($request, 'catalog.create');
        $months = $this->recurrenceMonthsInput($request);
        DB::table('recurrence_intervals')->insertOrIgnore(['months' => $months]);
        return response()->json($this->recurrenceIntervalQuery()->where('months', $months)->first(), 201);
    }

    public function updateRecurrenceInterval(Request $request, int $interval)
    {
        $this->requireAbility($request, 'catalog.edit');
        abort_unless(DB::table('recurrence_intervals')->where('id', $interval)->exists(), 404);
        $months = $this->recurrenceMonthsInput($request, $interval);
        // Catalog presets do not change the recurrence of existing schedules.
        DB::table('recurrence_intervals')->where('id', $interval)->update(['months' => $months]);
        return $this->recurrenceIntervalQuery()->where('id', $interval)->first();
    }

    public function destroyRecurrenceInterval(Request $request, int $interval)
    {
        $this->requireAbility($request, 'catalog.delete');
        abort_unless(DB::table('recurrence_intervals')->where('id', $interval)->delete(), 404);
        return response()->noContent();
    }

    public function reportedPersons()
    {
        return ReportedPerson::orderBy('name')->get(['id', 'name']);
    }

    public function storeReportedPerson(Request $request)
    {
        // Custodians are the ones naming drivers (Reported On Behalf Of,
        // Sent By) while filling forms — adding a name is harmless, so it
        // follows issue.create; renaming/deleting stay catalog.* (Admin).
        $this->requireAbility($request, 'issue.create');
        $data = $request->validate(['name' => ['required', 'string', 'max:150']]);

        return response()->json(ReportedPerson::findOrCreateByName($data['name']), 201);
    }

    public function updateReportedPerson(Request $request, ReportedPerson $reportedPerson)
    {
        $this->requireAbility($request, 'catalog.edit');
        $data = $request->validate(['name' => ['required', 'string', 'max:150']]);
        $newName = trim($data['name']);

        $duplicate = ReportedPerson::whereRaw('LOWER(name) = ?', [mb_strtolower($newName)])
            ->where('id', '!=', $reportedPerson->id)
            ->first();
        abort_if($duplicate, 422, "\"{$newName}\" already exists — pick a different name, or delete this one and use that instead.");

        $oldName = $reportedPerson->name;

        DB::transaction(function () use ($reportedPerson, $newName, $oldName) {
            $reportedPerson->update(['name' => $newName]);
            TicketSubIssue::where('external_sent_by', $oldName)->update(['external_sent_by' => $newName]);
        });

        return $reportedPerson->fresh();
    }

    public function destroyReportedPerson(Request $request, ReportedPerson $reportedPerson)
    {
        $this->requireAbility($request, 'catalog.delete');

        $this->abortIfInUse($reportedPerson->name, [
            'ticket' => TicketSubIssue::where('external_sent_by', $reportedPerson->name)->count(),
        ]);

        $reportedPerson->delete();

        return response()->noContent();
    }

    /**
     * Fault categories and maintenance types are global catalogs — referenced
     * by NAME (not FK) from several tables that are otherwise tenant-scoped
     * (see ScopedThroughVehicle). withoutGlobalScopes() bypasses that scoping
     * deliberately: the guard must see usage across every barangay, not just
     * the deleting Admin's own, or it would let them delete a value that's
     * still actively used somewhere they can't see.
     *
     * $countsByLabel maps a human label (e.g. "ticket") to how many rows
     * reference $name under that label. Aborts 422 listing every non-zero
     * one so the Admin knows exactly what's still depending on it.
     */
    private function abortIfInUse(string $name, array $countsByLabel): void
    {
        $parts = [];
        foreach ($countsByLabel as $label => $count) {
            if ($count > 0) {
                $parts[] = $count . ' ' . $label . ($count === 1 ? '' : 's');
            }
        }

        if ($parts) {
            abort(422, "Can't delete \"{$name}\" — it's still used by " . implode(', ', $parts) . '.');
        }
    }
}
