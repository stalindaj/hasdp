<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\IpcrRecord;
use App\Models\LeaveApplication;
use App\Support\CreditLedger;
use App\Support\LdTarget;
use App\Support\LeaveWorkflow;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $year = now()->year;

        // Admins see everyone — unless they've switched to employee view,
        // which LeaveWorkflow::isAdmin already accounts for.
        return LeaveWorkflow::isAdmin($user)
            ? $this->adminDashboard($year)
            : $this->employeeDashboard($user, $year);
    }

    /** Admin: every employee's IPCR / leave / L&D status at a glance. */
    private function adminDashboard(int $year)
    {
        $target = (float) config('agency.ld_target_hours');

        $employees = $this->plantilla()
            ->with([
                'ipcrRecords' => fn ($q) => $q->where('year', $year),
                // Only approved trainings count toward the target.
                'ldEntries' => fn ($q) => $q->approved()->whereYear('date', $year),
            ])
            ->orderBy('last_name')
            ->get();

        $rows = $employees->map(function ($e) use ($year) {
            $ipcr = $e->ipcrRecords->first();
            $ldHours = (float) $e->ldEntries->sum('hours');
            // Target follows salary grade (8h SG 1–14, 40h SG 15+).
            $ldTarget = LdTarget::hoursFor($e);

            // Ledger stays up to date even before anyone opens the card.
            CreditLedger::ensureUpToDate($e);

            $apps = LeaveApplication::where('employee_id', $e->id)->get();
            $used = (float) $apps
                ->where('status', LeaveWorkflow::APPROVED)
                ->filter(fn ($a) => optional($a->date_from)->year === $year)
                ->sum(fn ($a) => (float) ($a->days_with_pay ?? $a->working_days));

            return [
                'id'         => $e->id,
                'emp_no'     => $e->emp_no,
                'name'       => trim($e->last_name.', '.$e->first_name),
                'sem1'       => (bool) ($ipcr?->sem1_done),
                'sem2'       => (bool) ($ipcr?->sem2_done),
                'leave_used'    => $used,
                'leave_pending' => $apps->where('status', LeaveWorkflow::PENDING)->count(),
                'ld_hours'   => $ldHours,
                'ld_target'  => $ldTarget,
                'ld_pending' => max(0, $ldTarget - $ldHours),
            ];
        });

        // L&D submissions waiting for a decision, with their proof images.
        $pendingLd = \App\Models\LdEntry::with('employee:id,first_name,last_name')
            ->where('status', \App\Models\LdEntry::PENDING)
            ->oldest()
            ->get()
            ->map(fn ($l) => [
                'id'       => $l->id,
                'employee' => trim($l->employee->first_name.' '.$l->employee->last_name),
                'kind'     => $l->kind,
                'title'    => $l->title,
                'hours'    => (float) $l->hours,
                'date'     => $l->date->format('d F Y'),
                'certificate' => $l->certificate_path ? route('ld.file', [$l, 'certificate']) : null,
                'photo'       => $l->photo_path ? route('ld.file', [$l, 'photo']) : null,
            ]);

        $pendingLeaves = LeaveApplication::with(['user:id,name', 'leaveType:id,name,code'])
            ->where('status', LeaveWorkflow::PENDING)
            ->oldest()
            ->get()
            ->map(fn ($a) => [
                'id'        => $a->id,
                'applicant' => $a->applicant_name ?: $a->user->name,
                'type'      => $a->leaveType->name,
                'inclusive' => $a->inclusive_dates_text,
                'days'      => (float) $a->working_days,
            ]);

        return Inertia::render('Dashboard', [
            'mode' => 'admin',
            'year' => $year,
            'ldTarget' => $target,
            'rows' => $rows,
            'boxes' => [
                'ipcr' => [
                    'sem1_done' => $rows->where('sem1', true)->count(),
                    'sem2_done' => $rows->where('sem2', true)->count(),
                    'total'     => $rows->count(),
                ],
                'leave' => [
                    'pending'   => $pendingLeaves->count(),
                    'used_days' => round($rows->sum('leave_used'), 1),
                ],
                'ld' => [
                    'total_hours' => round($rows->sum('ld_hours'), 1),
                    'behind'      => $rows->where('ld_pending', '>', 0)->count(),
                    'pending'     => $pendingLd->count(),
                ],
            ],
            'pendingLeaves' => $pendingLeaves,
            'pendingLd'     => $pendingLd,
        ]);
    }

    /** Employee (or an admin previewing as one): their own status. */
    private function employeeDashboard($user, int $year)
    {
        $e = $user->employee;
        $target = LdTarget::hoursFor($e);

        $ipcr = $e?->ipcrRecords()->where('year', $year)->first();
        // The employee sees everything they submitted (with its status);
        // only approved hours count toward the target.
        $ldEntries = $e
            ? $e->ldEntries()->whereYear('date', $year)->orderByDesc('date')->get()
            : collect();
        $ldHours = (float) $ldEntries->where('status', \App\Models\LdEntry::APPROVED)->sum('hours');

        $balances = $e ? CreditLedger::balances($e) : null;
        $forced = $e ? CreditLedger::forcedLeaveStatus($e) : null;
        $pending = $e
            ? LeaveApplication::where('employee_id', $e->id)->where('status', LeaveWorkflow::PENDING)->count()
            : 0;

        return Inertia::render('Dashboard', [
            'mode' => 'employee',
            'year' => $year,
            'ldTarget' => $target,
            'me' => [
                'name'   => $user->name,
                'emp_no' => $e?->emp_no,
                // For the portal banner: what they do, and the hat they are
                // wearing right now (an admin previewing reads "employee").
                'position'  => $e?->position,
                'clearance' => 'employee',
                'sem1'   => (bool) ($ipcr?->sem1_done),
                'sem2'   => (bool) ($ipcr?->sem2_done),
                'balances'      => $balances,
                'forced'        => $forced,
                'leave_pending' => $pending,
                'ld_hours'      => $ldHours,
                'ld_pending'    => max(0, $target - $ldHours),
                'ld_entries'    => $ldEntries->map(fn ($l) => [
                    'title'   => $l->title,
                    'hours'   => (float) $l->hours,
                    'date'    => $l->date->format('d F Y'),
                    'status'  => $l->status,
                    'remarks' => $l->remarks,
                    'certificate' => $l->certificate_path ? route('ld.file', [$l, 'certificate']) : null,
                    'photo'       => $l->photo_path ? route('ld.file', [$l, 'photo']) : null,
                ]),
            ],
        ]);
    }

    /** Admin: one employee's full card — IPCR, balances + ledger, L&D, leaves. */
    public function showEmployee(Request $request, Employee $employee)
    {
        abort_unless(LeaveWorkflow::isAdmin($request->user()), 403);

        $year = now()->year;
        $target = LdTarget::hoursFor($employee);

        $ldEntries = $employee->ldEntries()->whereYear('date', $year)->orderByDesc('date')->get();
        $ldApproved = $ldEntries->where('status', \App\Models\LdEntry::APPROVED);

        return Inertia::render('Dashboard/Employee', [
            'year' => $year,
            'ldTarget' => $target,
            // For recording a leave the employee already took.
            'leaveTypes' => \App\Models\LeaveType::active()->get(['id', 'name', 'day_basis']),
            'holidays' => \App\Models\Holiday::orderBy('date')->get()
                ->mapWithKeys(fn ($h) => [$h->date->toDateString() => $h->name]),
            'employee' => [
                'id'      => $employee->id,
                'emp_no'  => $employee->emp_no,
                'name'    => trim($employee->first_name.' '.$employee->last_name),
                'position'=> $employee->position,
                'contact' => $employee->contact_no,
                'birthday'=> optional($employee->date_of_birth)->format('d F Y'),
                'last_ape'=> optional($employee->last_ape_date)->format('d F Y'),
            ],
            // Every year on record, so past compliance stays visible.
            'ipcr' => $employee->ipcrRecords()->orderByDesc('year')->get()
                ->map(fn ($r) => [
                    'year' => $r->year,
                    'sem1' => (bool) $r->sem1_done,
                    'sem2' => (bool) $r->sem2_done,
                ]),
            'balances' => CreditLedger::balances($employee),
            'forced'   => CreditLedger::forcedLeaveStatus($employee),
            'ledger'   => CreditLedger::history($employee),
            'ld' => [
                'hours'   => (float) $ldApproved->sum('hours'),
                'pending' => max(0, $target - (float) $ldApproved->sum('hours')),
                'entries' => $ldEntries->map(fn ($l) => [
                    'id'      => $l->id,
                    'title'   => $l->title,
                    'hours'   => (float) $l->hours,
                    'date'    => $l->date->format('d F Y'),
                    'status'  => $l->status,
                    'remarks' => $l->remarks,
                    'certificate' => $l->certificate_path ? route('ld.file', [$l, 'certificate']) : null,
                    'photo'       => $l->photo_path ? route('ld.file', [$l, 'photo']) : null,
                ]),
            ],
            'leaves' => LeaveApplication::with('leaveType:id,name')
                ->where('employee_id', $employee->id)
                ->latest()
                ->limit(20)
                ->get()
                ->map(fn ($a) => [
                    'id'     => $a->id,
                    'type'   => $a->leaveType->name,
                    'days'   => (float) $a->working_days,
                    'when'   => $a->inclusive_dates_text,
                    'status' => $a->status,
                    'status_label' => LeaveWorkflow::label($a->status),
                    // Keyed in by an admin rather than filed by the employee.
                    'recorded' => (bool) $a->recorded_by,
                ]),
        ]);
    }

    /**
     * An admin correction to one balance. Either an amount to add or remove
     * (+/-), or — mode "set" — the figure the balance should read, from which
     * the difference is worked out against the live balance. Both land in the
     * append-only ledger as one entry, so a "set" keeps the old figure on the
     * record ("Set VL to 9 (was 8.12)") and shows up in the audit trail with
     * the admin who made it.
     */
    public function adjustCredit(Request $request, Employee $employee)
    {
        $set = $request->input('mode') === 'set';

        $data = $request->validate([
            'mode'   => ['nullable', Rule::in(['adjust', 'set'])],
            'kind'   => ['required', Rule::in(['vl', 'sl', 'fl', 'wellness', 'spl'])],
            'amount' => [Rule::requiredIf(! $set), 'nullable', 'numeric', 'not_in:0', 'min:-999', 'max:999'],
            'target' => [Rule::requiredIf($set), 'nullable', 'numeric', 'min:-999', 'max:999'],
            // A straight overwrite must say why, for accountability.
            'note'   => [Rule::requiredIf($set), 'nullable', 'string', 'max:255'],
        ], [
            'note.required' => 'Give a reason — a corrected balance is kept on the record.',
        ]);

        $kind = $data['kind'];
        $amount = (float) ($data['amount'] ?? 0);
        $note = $data['note'] ?? null;

        if ($set) {
            $was = CreditLedger::balances($employee)[$kind];
            $target = round((float) $data['target'], 2);
            $amount = round($target - $was, 2);

            if ($amount == 0) {
                throw ValidationException::withMessages([
                    'target' => 'The balance is already '.$this->fmt($was).'.',
                ]);
            }

            $note = 'Set '.strtoupper($kind).' to '.$this->fmt($target).' (was '.$this->fmt($was).') — '.$note;
        }

        CreditLedger::adjust($employee, $kind, $amount, $note, $request->user()->id);

        return back()->with('success', $set
            ? strtoupper($kind).' balance set to '.$this->fmt($target).'.'
            : 'Balance adjusted.');
    }

    /** 9.00 → "9", 8.10 → "8.1". */
    private function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    /**
     * Admin records a leave the employee already took — a paper CS Form 6, or
     * anything from before go-live. It is stored as an approved application
     * (flagged as admin-recorded), so it deducts credits through the ledger
     * and shows up in the employee's leave log, days-used total and forced-
     * leave tracking exactly like a leave filed in the system.
     */
    public function recordLeave(Request $request, Employee $employee)
    {
        $user = $request->user();

        $type = \App\Models\LeaveType::find($request->input('leave_type_id'));

        $data = $request->validate([
            'leave_type_id' => ['required', 'exists:leave_types,id'],
            'date_from'     => ['required', 'date'],
            'date_to'       => ['required', 'date', 'after_or_equal:date_from'],
            // Prefilled from the dates, but the paper record wins if it
            // differs (half-days, exigency cancellations, and the like).
            'working_days'  => ['required', 'numeric', 'min:0.5', 'max:365'],
            'remarks'       => ['nullable', 'string', 'max:255'],
        ]);

        $application = LeaveApplication::create([
            'user_id'     => $employee->user?->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $data['leave_type_id'],

            'office_department'     => $employee->office_department,
            'applicant_last_name'   => $employee->last_name,
            'applicant_first_name'  => $employee->first_name,
            'applicant_middle_name' => $employee->middle_name,
            'position'              => $employee->position,
            'date_filing'           => $data['date_from'],

            'working_days' => $data['working_days'],
            'date_from'    => $data['date_from'],
            'date_to'      => $data['date_to'],
            'commutation'  => 'not_requested',

            // Already taken, so it lands approved and fully paid.
            'status'        => LeaveWorkflow::APPROVED,
            'decision'      => 'approved',
            'days_with_pay' => $data['working_days'],
            'decided_at'    => now(),
            'recorded_by'   => $user->id,
        ]);

        // The type and day count are already shown alongside the entry, so
        // the remark carries only what the admin typed.
        LeaveWorkflow::log(
            $application,
            $user,
            'recorded by admin',
            null,
            LeaveWorkflow::APPROVED,
            $data['remarks'] ?? null
        );

        CreditLedger::applyForApplication($application->fresh(['leaveType', 'employee']));

        return back()->with('success', sprintf(
            'Recorded %s day/s of %s for %s.',
            $data['working_days'],
            $type?->name,
            $employee->first_name
        ));
    }

    /** Admin ticks/unticks an IPCR semester for an employee. */
    public function toggleIpcr(Request $request, Employee $employee)
    {
        $data = $request->validate([
            'sem' => ['required', Rule::in([1, 2, '1', '2'])],
        ]);

        $record = IpcrRecord::firstOrCreate([
            'employee_id' => $employee->id,
            'year'        => now()->year,
        ]);

        $field = 'sem'.$data['sem'].'_done';
        $record->update([$field => ! $record->{$field}]);

        return back();
    }

    /** Admin logs an L&D training for an employee. */
    public function storeLd(Request $request, Employee $employee)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'hours' => ['required', 'numeric', 'min:0.5', 'max:999'],
            'date'  => ['required', 'date'],
        ]);

        $employee->ldEntries()->create($data);

        return back()->with('success', "L&D logged for {$employee->first_name} {$employee->last_name}.");
    }

    /**
     * Active plantilla staff — the 7.C/D signatory record is excluded, and so
     * are archived (deactivated) employees.
     */
    private function plantilla()
    {
        return Employee::query()
            ->active()
            ->whereNotNull('emp_no')
            ->where('emp_no', '!=', 'mission');
    }
}
