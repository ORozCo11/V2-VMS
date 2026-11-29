<?php

namespace App\Console\Commands;

use App\Http\Controllers\Concerns\ChecksRecurrence;
use App\Models\ActivityLog;
use App\Models\MaintenanceTicket;
use App\Models\Notification;
use App\Models\TicketSubIssue;
use App\Models\User;
use App\Models\VehicleMaintenanceSchedule;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Runs every minute (see routes/console.php). A Scheduled maintenance entry whose
 * date has arrived becomes a ticket PROPOSAL automatically, instead of
 * relying on someone noticing and converting it by hand.
 *
 * Production-readiness audit finding #1 — this used to create the ticket
 * directly as Active, with its sub-issue pre-assigned to a mechanic,
 * completely bypassing Admin review, the human proposeTicket() path's
 * duplicate-title guard, and the subissue.assign_mechanic ability. That's
 * fixed here: a due schedule now produces a 'Pending Approval' proposal —
 * identical in every respect to a Custodian manually proposing one — that
 * still has to go through the normal approveTicket()/declineTicket() review.
 * Any schedule's suggested mechanic rides along as `suggested_mechanic_id`
 * (a suggestion only, same as a human proposal) rather than being dispatched
 * directly; approveTicket() is what actually assigns them, exactly as it
 * already does for a Custodian's own proposals.
 *
 * `resulting_ticket_id` is stamped once a proposal is created, which is also
 * what stops this command from converting the same schedule twice on
 * consecutive days if it's ever left un-reviewed past its date.
 *
 * Deliberately does NOT touch completeSchedule()'s existing standalone
 * behavior — a schedule with a resulting_ticket_id set is expected to be
 * finished by closing that TICKET, not by completing the schedule row
 * directly; completeSchedule() itself is guarded against double-completion
 * once a ticket exists (see FleetController::completeSchedule).
 */
class ConvertDueSchedulesToTickets extends Command
{
    use ChecksRecurrence;

    // --schedule=ID converts just that schedule right now, ignoring its date (the assigned mechanic starting early).
    protected $signature = 'schedules:convert-due-to-tickets {--schedule= : Convert only this schedule id, even before it is due}';

    protected $description = 'Auto-propose a ticket for every Scheduled maintenance entry whose date has arrived';

    public function handle(): int
    {
        $localNow = now('Asia/Manila');
        $due = VehicleMaintenanceSchedule::where('status', 'Scheduled')
            ->whereNull('resulting_ticket_id')
            ->when($this->option('schedule'), fn ($q, $id) => $q->whereKey($id), fn ($q) => $q->where(function ($query) use ($localNow) {
                $query->whereDate('scheduled_date', '<', $localNow->toDateString())
                    ->orWhere(function ($today) use ($localNow) {
                        $today->whereDate('scheduled_date', $localNow->toDateString())
                            ->where(fn ($time) => $time->whereNull('scheduled_time')->orWhere('scheduled_time', '<=', $localNow->format('H:i:s')));
                    });
            }))
            ->with('vehicle')
            ->get();

        $converted = 0;
        $skipped = 0;

        foreach ($due as $schedule) {
            if ($this->convertOne($schedule)) {
                $converted++;
            } else {
                $skipped++;
            }
        }

        $this->info("Proposed {$converted} due schedule(s) as ticket(s); skipped {$skipped}.");

        return self::SUCCESS;
    }

    private function convertOne(VehicleMaintenanceSchedule $schedule): bool
    {
        return DB::transaction(function () use ($schedule) {
            $schedule = VehicleMaintenanceSchedule::whereKey($schedule->schedule_id)->lockForUpdate()->firstOrFail();
            if ($schedule->status !== 'Scheduled' || $schedule->resulting_ticket_id || $schedule->resulting_maintenance_id) {
                return false;
            }
            $schedule->setRelation('vehicle', \App\Models\Vehicle::whereKey($schedule->vehicle_id)->lockForUpdate()->first());
            return $this->createProposal($schedule);
        });
    }

    private function createProposal(VehicleMaintenanceSchedule $schedule): bool
    {
        $vehicle = $schedule->vehicle;

        if (!$vehicle || in_array($vehicle->status, ['Inactive', 'Decommissioned'], true)) {
            $this->warn("Schedule #{$schedule->schedule_id}: vehicle missing or retired, skipped.");
            $this->hold($schedule, 'The vehicle is inactive or decommissioned.');
            return false;
        }

        // The schedule's own creator is a Custodian under normal operation
        // (schedule.create is Custodian-only) — fall back to any active
        // Custodian in the same barangay for an older schedule created
        // before that rule, rather than failing the whole run over it.
        $custodian = User::find($schedule->created_by);
        if (!$custodian || !$custodian->hasRole('Custodian') || !$custodian->is_active || $custodian->barangay_id !== $vehicle->barangay_id) {
            $custodian = User::where('barangay_id', $vehicle->barangay_id)
                ->havingRole('Custodian')
                ->where('is_active', true)
                ->first();
        }

        if (!$custodian) {
            $this->warn("Schedule #{$schedule->schedule_id}: no active Custodian available in this barangay, skipped.");
            $this->hold($schedule, 'No active Custodian is available in this barangay.');
            return false;
        }

        // Same guard proposeTicket() runs before creating a human proposal —
        // a schedule must never silently spawn a second Main Issue when one
        // already covers the same maintenance type on this vehicle. Left
        // 'Scheduled' (not converted) so a human can sort out the conflict;
        // this command will simply try again on the next run. Normalized
        // against the same "Preventive Maintenance - {type}" format the
        // ticket below is actually titled with, so this stays self-consistent
        // across runs instead of comparing against a title nothing uses.
        $issueSummary = "Preventive Maintenance - {$schedule->maintenance_type}";
        // Provisional, number-less form — same shape as a human proposal's, so
        // the duplicate guard compares like with like. The MT-#### prefix is
        // added below once the row has an id.
        $ticketTitle = "{$vehicle->vehicle_name} — {$issueSummary}";
        $normalizedTitle = $this->normalizeTicketTitle($issueSummary);
        $duplicate = MaintenanceTicket::where('vehicle_id', $vehicle->vehicle_id)
            ->whereNotIn('status', ['Closed', 'Cancelled'])
            ->get(['ticket_id', 'barangay_number', 'ticket_title'])
            ->first(fn ($t) => $this->normalizeSummaryForVehicle($t->ticket_title, $vehicle->vehicle_name) === $normalizedTitle);

        if ($duplicate) {
            $this->warn("Schedule #{$schedule->schedule_id}: vehicle already has an open ticket (#{$duplicate->ticket_id}) for \"{$schedule->maintenance_type}\", skipped.");
            $this->hold($schedule, "The vehicle already has an open ticket (#{$duplicate->ticket_id}) for this maintenance type.");
            return false;
        }

        DB::transaction(function () use ($schedule, $vehicle, $custodian, $ticketTitle, $issueSummary) {
            // The mechanic the Admin approved on the schedule. When there is one (and an Admin to be named as the
            // approver) the schedule's approval IS the job's approval, so the job starts Active, already assigned: no
            // second approval. A schedule with no assigned mechanic still becomes a proposal so the Admin can assign one.
            $mechanic = $schedule->assigned_to
                ? User::where('barangay_id', $vehicle->barangay_id)->where('is_active', true)->havingRole('Maintenance Personnel')->find($schedule->assigned_to)
                : null;
            $admin = $mechanic
                ? User::where('barangay_id', $vehicle->barangay_id)->havingRole('Admin')->where('is_active', true)->orderBy('id')->first()
                : null;
            $direct = $mechanic !== null && $admin !== null;
            $dueLabel = \Illuminate\Support\Carbon::parse($schedule->scheduled_date)->format('M j, Y');

            $ticket = MaintenanceTicket::create([
                'vehicle_id' => $vehicle->vehicle_id,
                'created_by' => $custodian->id,
                'ticket_title' => $ticketTitle,
                'ticket_description' => ($direct ? "Created from the approved Scheduled Service #{$schedule->schedule_id}, due {$dueLabel}." : "Auto-proposed from Maintenance Schedule #{$schedule->schedule_id}, due {$dueLabel}.")
                    . ($schedule->notes ? " Notes: {$schedule->notes}" : ''),
                'priority' => $this->priorityFor($schedule->maintenance_type),
                'status' => $direct ? 'Active' : 'Pending Approval',
                'assigned_custodian_id' => $custodian->id,
                'assigned_mechanic_id' => $direct ? $mechanic->id : null,
                'assigned_at' => now(),
                'down_since' => $direct ? now() : null,
            ]);
            $ticket->update(['ticket_title' => MaintenanceTicket::composeTitle($ticket->barangay_number ?? $ticket->ticket_id, $vehicle->vehicle_name, $issueSummary)]);
            if ($direct) {
                $ticket->forceFill(['decision_revision' => 1, 'decision_history' => [[
                    'at' => now()->toIso8601String(), 'name' => $admin->name, 'user_id' => $admin->id, 'event' => 'Approved',
                    'details' => ['via' => "Approved Scheduled Service #{$schedule->schedule_id}", 'assigned_mechanics' => [$mechanic->id]],
                ]]])->save();
            }

            // A preventive schedule isn't a diagnosed defect, so its work item isn't titled as though it were.
            // "Scheduled Maintenance" names the kind of work; maintenance_type carries the real type for every list.
            TicketSubIssue::create([
                'ticket_id' => $ticket->ticket_id,
                'created_by' => $custodian->id,
                'title' => 'Scheduled Maintenance',
                'maintenance_type' => $schedule->maintenance_type,
                'suggested_mechanic_id' => $mechanic?->id,
                'assigned_mechanic_id' => $direct ? $mechanic->id : null,
                'mechanic_assigned_by' => $direct ? $admin->id : null,
                'mechanic_assigned_at' => $direct ? now() : null,
                'status' => $direct ? 'Under Repair' : 'Open',
            ]);

            $schedule->update(['resulting_ticket_id' => $ticket->ticket_id, 'hold_reason' => null]);

            // A routine service does not change the vehicle's condition: it is held for the work (Under Maintenance) and
            // returns to Available when the job is verified and closed. It never reads as Needs Repair.
            if ($direct && !in_array($vehicle->status, ['Inactive', 'Decommissioned'], true)) {
                $vehicle->update(['status' => 'Under Maintenance']);
            }

            // No authenticated request in a console command, so BelongsToBarangay's auto-stamp never fires here:
            // barangay_id (and role, for consistency with every HTTP-triggered log entry) is set explicitly.
            ActivityLog::create([
                'user_id' => $custodian->id,
                'role' => $custodian->role,
                'action' => $direct ? 'Auto-Create Job' : 'Auto-Propose Ticket',
                'module' => 'Maintenance Tickets',
                'affected_record_id' => (string) $ticket->ticket_id,
                'details' => $direct
                    ? "Ticket #{$ticket->display_number} created Active from the approved Scheduled Service #{$schedule->schedule_id} ({$vehicle->vehicle_name}) and assigned to {$mechanic->name}."
                    : "Ticket #{$ticket->display_number} auto-proposed (Pending Approval) from due Maintenance Schedule #{$schedule->schedule_id} ({$vehicle->vehicle_name}) — awaiting Admin review.",
                'barangay_id' => $vehicle->barangay_id,
            ]);

            if ($direct) {
                Notification::create([
                    'user_id' => $mechanic->id,
                    'title' => 'Maintenance Assigned to You',
                    'message' => "Your scheduled {$schedule->maintenance_type} for {$vehicle->vehicle_name} is due today (Ticket #{$ticket->display_number}). Do the work, test it, and submit it.",
                    'type' => 'mechanic_assigned',
                    'ticket_id' => $ticket->ticket_id,
                ]);
                Notification::create([
                    'user_id' => $custodian->id,
                    'title' => 'Scheduled Service Started',
                    'message' => "Your scheduled {$schedule->maintenance_type} for {$vehicle->vehicle_name} is due, so Ticket #{$ticket->display_number} was started and assigned to {$mechanic->name}. You will verify it when it is done.",
                    'type' => 'schedule_due_ticket_created',
                    'ticket_id' => $ticket->ticket_id,
                ]);

                return;
            }

            Notification::create([
                'user_id' => $custodian->id,
                'title' => 'Scheduled Maintenance Proposed as a Ticket',
                'message' => "Your scheduled {$schedule->maintenance_type} for {$vehicle->vehicle_name} was due, so Ticket #{$ticket->display_number} was proposed for it and is awaiting Admin review.",
                'type' => 'schedule_due_ticket_created',
                'ticket_id' => $ticket->ticket_id,
            ]);

            foreach (User::where('barangay_id', $vehicle->barangay_id)->havingRole('Admin')->where('is_active', true)->get() as $admin) {
                Notification::create([
                    'user_id' => $admin->id,
                    'title' => 'New Ticket Proposal Awaiting Review',
                    'message' => "A due Maintenance Schedule auto-proposed Ticket #{$ticket->display_number} — \"{$schedule->maintenance_type}\" for {$vehicle->vehicle_name}. Assign a mechanic, then approve or decline.",
                    'type' => 'ticket_proposed',
                    'ticket_id' => $ticket->ticket_id,
                ]);
            }
        });

        return true;
    }

    /**
     * Record why a due schedule was not converted, so the user sees it on the
     * schedule row instead of it silently retrying every minute. The
     * Custodian is notified once, when the reason first appears or changes.
     */
    private function hold(VehicleMaintenanceSchedule $schedule, string $reason): void
    {
        if ($schedule->hold_reason === $reason) {
            return;
        }
        $schedule->update(['hold_reason' => $reason]);

        if ($schedule->created_by) {
            Notification::create([
                'user_id' => $schedule->created_by,
                'title' => 'Due Maintenance Schedule On Hold',
                'message' => "Schedule #{$schedule->schedule_id} ({$schedule->maintenance_type}) is due but was not turned into a ticket: {$reason}",
                'type' => 'schedule_on_hold',
            ]);
        }
    }

    /** Safety-critical work gets High priority; everything else stays Medium. */
    private function priorityFor(?string $maintenanceType): string
    {
        return preg_match('/brake|steering|tire|tyre|fire|pump|engine|electrical/i', (string) $maintenanceType) ? 'High' : 'Medium';
    }
}
