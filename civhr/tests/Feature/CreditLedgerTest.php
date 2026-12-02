<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveCreditEntry;
use App\Models\LeaveType;
use App\Models\Role;
use App\Models\User;
use App\Support\CreditLedger;
use App\Support\LeaveWorkflow;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CreditLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Freeze mid-month so accrual-timing assertions are deterministic:
        // the running month (Aug) has not closed, so it does not accrue yet.
        Carbon::setTestNow('2026-08-17');
        $this->seed(RoleSeeder::class);
        $this->seed(LeaveTypeSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(array $attrs = []): Employee
    {
        return Employee::create(array_merge([
            'emp_no' => '5807', 'first_name' => 'Justin', 'last_name' => 'Bercades',
        ], $attrs));
    }

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->roles()->sync(Role::where('name', 'admin')->pluck('id'));

        return $u->fresh();
    }

    public function test_vl_and_sl_accrue_1_25_per_month_and_catch_up(): void
    {
        // Accrual began four months ago (Apr). Apr–Jul have closed and accrue;
        // the running month (Aug) does not yet → 4 monthly postings.
        $e = $this->employee(['credits_accrual_start' => now()->subMonths(4)->startOfMonth()]);

        $balances = CreditLedger::balances($e);

        $this->assertEquals(5.0, $balances['vl']);   // 4 × 1.25
        $this->assertEquals(5.0, $balances['sl']);

        // Reading again must not double-post.
        $this->assertEquals(5.0, CreditLedger::balances($e)['vl']);
    }

    public function test_an_accrual_posted_for_a_month_still_running_is_pruned(): void
    {
        // Frozen now is 2026-08-17, so August has not closed yet. Simulate a
        // row written under the old "post on the 1st" rule, alongside a genuine
        // boss adjustment that must survive.
        $e = $this->employee(['credits_accrual_start' => '2026-06-01']);

        LeaveCreditEntry::insert([
            ['employee_id' => $e->id, 'kind' => 'vl', 'amount' => 1.25, 'period' => '2026-08', 'note' => 'Monthly accrual 2026-08', 'created_at' => now(), 'updated_at' => now()],
            ['employee_id' => $e->id, 'kind' => 'sl', 'amount' => 1.25, 'period' => '2026-08', 'note' => 'Monthly accrual 2026-08', 'created_at' => now(), 'updated_at' => now()],
        ]);
        CreditLedger::adjust($e, 'vl', 10, 'Opening balance per 201 file', 1);

        $balances = CreditLedger::balances($e);

        // Jun + Jul accrue (2 months); the premature Aug row is dropped. Plus 10.
        $this->assertEquals(2 * 1.25 + 10, $balances['vl']);
        $this->assertEquals(2 * 1.25, $balances['sl']);

        // The premature August accrual is gone…
        $this->assertEquals(0, $e->creditEntries()->where('period', '2026-08')->count());
        // …but the boss's manual adjustment (no period) is untouched.
        $this->assertEquals(
            1,
            $e->creditEntries()->whereNull('period')->where('kind', 'vl')->count()
        );
    }

    public function test_a_closed_year_forfeits_unused_mandatory_leave(): void
    {
        // Accrual ran the whole of 2025 (a closed year) and into 2026. 2025
        // earned 15 VL; nothing was availed, so 5 mandatory days are forfeited
        // and the year carries forward 10 VL, not 15.
        $e = $this->employee(['credits_accrual_start' => '2025-01-01']);

        $balances = CreditLedger::balances($e);

        // 2025: 15 − 5 forfeited = 10. 2026 (Jan–Jul closed; Aug still running): 7 × 1.25.
        $this->assertEquals(10 + 7 * 1.25, $balances['vl']);
        // SL never forfeits: a full 2025 plus 2026 to date.
        $this->assertEquals((12 + 7) * 1.25, $balances['sl']);

        // The forfeiture is one auditable ledger row, and re-reading is idempotent.
        $this->assertEquals($balances['vl'], CreditLedger::balances($e)['vl']);
        $this->assertEquals(
            1,
            $e->creditEntries()->where('event_key', 'forfeit-fl-2025')->count()
        );
    }

    public function test_mandatory_leave_availed_in_a_year_is_not_forfeited(): void
    {
        $e = $this->employee(['credits_accrual_start' => '2025-01-01']);
        $applicant = User::factory()->create(['employee_id' => $e->id]);
        $applicant->roles()->sync(Role::where('name', 'employee')->pluck('id'));
        $admin = $this->admin();

        // A 5-day vacation taken within 2025 uses the mandatory allotment in
        // full, so nothing is forfeited for that year.
        $this->actingAs($applicant)->post(route('leave.store'), [
            'leave_type_id' => LeaveType::where('code', 'vacation')->value('id'),
            'office_department' => 'DP', 'applicant_last_name' => 'Bercades',
            'applicant_first_name' => 'Justin', 'date_filing' => '2025-07-03',
            'position' => 'Clerk', 'detail_vacation' => 'within_philippines',
            // Mon–Fri Jul 21–25, 2025 → 5 working days.
            'date_from' => '2025-07-21', 'date_to' => '2025-07-25',
            'commutation' => 'not_requested',
        ]);
        $this->withRecommender(LeaveApplication::firstOrFail());
        $this->actingAs($admin)->post(route('leave.decide', LeaveApplication::firstOrFail()), [
            'decision' => 'approved', 'days_with_pay' => 5,
        ]);

        // 2025: 15 earned − 5 availed − 0 forfeited = 10. Plus 2026 to date.
        $this->assertEquals(10 + 7 * 1.25, CreditLedger::balances($e->fresh())['vl']);
        $this->assertEquals(
            0,
            $e->creditEntries()->where('event_key', 'forfeit-fl-2025')->count()
        );
    }

    public function test_wellness_and_spl_are_annual_entitlements(): void
    {
        $e = $this->employee();
        $balances = CreditLedger::balances($e);

        $this->assertEquals(5.0, $balances['wellness']);
        $this->assertEquals(3.0, $balances['spl']);
    }

    public function test_an_admin_adjustment_changes_the_balance_and_is_recorded(): void
    {
        $e = $this->employee(['credits_accrual_start' => now()->subMonthNoOverflow()->startOfMonth()]);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('dashboard.credit', $e), [
            'kind' => 'vl', 'amount' => 10.5, 'note' => 'Opening balance per 201 file',
        ])->assertRedirect();

        // 1.25 (last month's accrual) + 10.5 adjustment.
        $this->assertEquals(11.75, CreditLedger::balances($e)['vl']);
        $this->assertStringContainsString(
            'Opening balance',
            $e->creditEntries()->whereNull('period')->first()->note
        );
    }

    public function test_an_admin_can_set_a_balance_directly_and_the_old_figure_is_kept(): void
    {
        $e = $this->employee(['credits_accrual_start' => now()->subMonthNoOverflow()->startOfMonth()]);
        $admin = $this->admin();

        // 1.25 accrued; the admin's own computation says it should read 9.
        $this->actingAs($admin)->post(route('dashboard.credit', $e), [
            'mode' => 'set', 'kind' => 'vl', 'target' => 9, 'note' => 'Per manual computation',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertEquals(9.0, CreditLedger::balances($e)['vl']);

        // Recorded as a +7.75 ledger entry, naming the old and new figures
        // and who made the change.
        $entry = $e->creditEntries()->whereNull('period')->latest('id')->first();
        $this->assertEquals(7.75, (float) $entry->amount);
        $this->assertStringContainsString('Set VL to 9 (was 1.25)', $entry->note);
        $this->assertStringContainsString('Per manual computation', $entry->note);
        $this->assertStringContainsString('by user #'.$admin->id, $entry->note);

        // Setting it lower works too.
        $this->actingAs($admin)->post(route('dashboard.credit', $e), [
            'mode' => 'set', 'kind' => 'vl', 'target' => 8.5, 'note' => 'Recount',
        ])->assertSessionHasNoErrors();
        $this->assertEquals(8.5, CreditLedger::balances($e)['vl']);
    }

    public function test_setting_a_balance_requires_a_reason_and_a_change(): void
    {
        $e = $this->employee(['credits_accrual_start' => now()->subMonthNoOverflow()->startOfMonth()]);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('dashboard.credit', $e), [
            'mode' => 'set', 'kind' => 'vl', 'target' => 9,
        ])->assertSessionHasErrors('note');

        $this->actingAs($admin)->post(route('dashboard.credit', $e), [
            'mode' => 'set', 'kind' => 'vl', 'target' => 1.25, 'note' => 'No-op',
        ])->assertSessionHasErrors('target');

        $this->assertSame(0, $e->creditEntries()->whereNull('period')->count());
    }

    public function test_an_approved_vacation_leave_deducts_from_vl(): void
    {
        $e = $this->employee(['credits_accrual_start' => now()->subMonthNoOverflow()->startOfMonth()]);
        $applicant = User::factory()->create(['employee_id' => $e->id]);
        $applicant->roles()->sync(Role::where('name', 'employee')->pluck('id'));
        $admin = $this->admin();

        $this->actingAs($applicant)->post(route('leave.store'), [
            'leave_type_id' => LeaveType::where('code', 'vacation')->value('id'),
            'office_department' => 'DP', 'applicant_last_name' => 'Bercades',
            'applicant_first_name' => 'Justin', 'date_filing' => now()->toDateString(),
            'position' => 'Clerk', 'detail_vacation' => 'within_philippines',
            // Tue–Wed Jul 21–22, 2026 → 6.C computes 2 working days.
            'date_from' => '2026-07-21',
            'date_to' => '2026-07-22', 'commutation' => 'not_requested',
        ])->assertRedirect();

        $leave = LeaveApplication::firstOrFail();
        $this->withRecommender($leave);
        $this->actingAs($admin)->post(route('leave.decide', $leave), [
            'decision' => 'approved', 'days_with_pay' => 2,
        ]);

        // 1.25 accrued − 2 approved.
        $this->assertEquals(-0.75, CreditLedger::balances($e)['vl']);

        // Re-deciding with different days replaces (not stacks) the deduction.
        $this->withRecommender($leave->fresh());
        $this->actingAs($admin)->post(route('leave.decide', $leave->fresh()), [
            'decision' => 'approved', 'days_with_pay' => 1,
        ]);
        $this->assertEquals(0.25, CreditLedger::balances($e)['vl']);

        // Disapproving refunds it entirely.
        $this->withRecommender($leave->fresh());
        $this->actingAs($admin)->post(route('leave.decide', $leave->fresh()), [
            'decision' => 'disapproved', 'disapproval_reason' => 'exigency',
        ]);
        $this->assertEquals(1.25, CreditLedger::balances($e)['vl']);
    }

    public function test_an_approved_wellness_leave_reduces_the_annual_entitlement(): void
    {
        $e = $this->employee(['credits_accrual_start' => now()->subMonthNoOverflow()->startOfMonth()]);
        $applicant = User::factory()->create(['employee_id' => $e->id]);
        $applicant->roles()->sync(Role::where('name', 'employee')->pluck('id'));
        $admin = $this->admin();

        $this->actingAs($applicant)->post(route('leave.store'), [
            'leave_type_id' => LeaveType::where('code', 'wellness')->value('id'),
            'office_department' => 'DP', 'applicant_last_name' => 'Bercades',
            'applicant_first_name' => 'Justin', 'date_filing' => now()->toDateString(),
            'position' => 'Clerk',
            // Tue–Wed Jul 21–22, 2026 → 6.C computes 2 working days.
            'date_from' => '2026-07-21',
            'date_to' => '2026-07-22', 'commutation' => 'not_requested',
        ])->assertRedirect();

        $this->withRecommender(LeaveApplication::firstOrFail());
        $this->actingAs($admin)->post(route('leave.decide', LeaveApplication::firstOrFail()), [
            'decision' => 'approved', 'days_with_pay' => 2,
        ]);

        $balances = CreditLedger::balances($e);
        $this->assertEquals(3.0, $balances['wellness']);   // 5 − 2
        $this->assertEquals(1.25, $balances['vl']);        // VL untouched
    }

    public function test_mandatory_leave_uses_its_own_5_days_not_vl(): void
    {
        $e = $this->employee(['credits_accrual_start' => '2026-01-01']);
        $applicant = User::factory()->create(['employee_id' => $e->id]);
        $applicant->roles()->sync(Role::where('name', 'employee')->pluck('id'));

        $before = CreditLedger::balances($e);
        $this->assertEquals(5.0, $before['fl']);   // a fresh 5 every year

        $this->actingAs($applicant)->post(route('leave.store'), [
            'leave_type_id' => LeaveType::where('code', 'forced')->value('id'),
            'office_department' => 'DP', 'applicant_last_name' => 'Bercades',
            'applicant_first_name' => 'Justin', 'date_filing' => now()->toDateString(),
            'position' => 'Clerk',
            // Mon–Wed Jul 20–22, 2026 → 3 working days.
            'date_from' => '2026-07-20', 'date_to' => '2026-07-22',
            'commutation' => 'not_requested',
        ])->assertRedirect();
        $leave = LeaveApplication::firstOrFail();

        // The approval screen checks it against the mandatory balance.
        $this->actingAs($this->admin())->get(route('leave.show', $leave))
            ->assertInertia(fn ($page) => $page->where('balanceCheck.kind', 'Mandatory'));

        $this->withRecommender($leave);
        $this->actingAs($this->admin())->post(route('leave.decide', $leave), [
            'decision' => 'approved', 'days_with_pay' => 3,
        ])->assertSessionHasNoErrors();

        $after = CreditLedger::balances($e->fresh());
        $this->assertEquals(2.0, $after['fl']);            // 5 − 3
        $this->assertEquals($before['vl'], $after['vl']);  // VL untouched
        // And it still counts toward the year's 5 mandatory days.
        $this->assertEquals(3.0, CreditLedger::forcedLeaveStatus($e->fresh())['used']);

        // Next year the mandatory days are back to 5.
        Carbon::setTestNow('2027-01-15');
        $this->assertEquals(5.0, CreditLedger::balances($e->fresh())['fl']);
    }

    public function test_mandatory_leave_taken_in_a_closed_year_is_not_forfeited_again(): void
    {
        $e = $this->employee(['credits_accrual_start' => '2025-01-01']);
        $applicant = User::factory()->create(['employee_id' => $e->id]);
        $applicant->roles()->sync(Role::where('name', 'employee')->pluck('id'));

        $this->actingAs($applicant)->post(route('leave.store'), [
            'leave_type_id' => LeaveType::where('code', 'forced')->value('id'),
            'office_department' => 'DP', 'applicant_last_name' => 'Bercades',
            'applicant_first_name' => 'Justin', 'date_filing' => '2025-07-03',
            'position' => 'Clerk',
            'date_from' => '2025-07-21', 'date_to' => '2025-07-25',   // 5 working days
            'commutation' => 'not_requested',
        ]);
        $this->withRecommender(LeaveApplication::firstOrFail());
        $this->actingAs($this->admin())->post(route('leave.decide', LeaveApplication::firstOrFail()), [
            'decision' => 'approved', 'days_with_pay' => 5,
        ]);

        // The 5 mandatory days were taken, so 2025 keeps its full 15 VL.
        $this->assertEquals(15 + 7 * 1.25, CreditLedger::balances($e->fresh())['vl']);
        $this->assertEquals(0, $e->creditEntries()->where('event_key', 'forfeit-fl-2025')->count());
    }

    public function test_forced_leave_usage_is_tracked_and_vl_counts_toward_it(): void
    {
        $e = $this->employee(['credits_accrual_start' => now()->startOfMonth()]);
        $applicant = User::factory()->create(['employee_id' => $e->id]);
        $applicant->roles()->sync(Role::where('name', 'employee')->pluck('id'));
        $admin = $this->admin();

        // Give enough VL to cover the leave, then approve a 2-day vacation.
        CreditLedger::adjust($e, 'vl', 10, 'opening', $admin->id);

        $this->actingAs($applicant)->post(route('leave.store'), [
            'leave_type_id' => LeaveType::where('code', 'vacation')->value('id'),
            'office_department' => 'DP', 'applicant_last_name' => 'Bercades',
            'applicant_first_name' => 'Justin', 'date_filing' => now()->toDateString(),
            'position' => 'Clerk', 'detail_vacation' => 'within_philippines',
            // Tue–Wed Jul 21–22, 2026 → 6.C computes 2 working days.
            'date_from' => '2026-07-21',
            'date_to' => '2026-07-22', 'commutation' => 'not_requested',
        ]);
        $this->withRecommender(LeaveApplication::firstOrFail());
        $this->actingAs($admin)->post(route('leave.decide', LeaveApplication::firstOrFail()), [
            'decision' => 'approved', 'days_with_pay' => 2,
        ]);

        // Any VL availment counts toward the 5-day mandatory/forced leave.
        $forced = CreditLedger::forcedLeaveStatus($e->fresh());
        $this->assertEquals(2.0, $forced['used']);
        $this->assertEquals(3.0, $forced['remaining']);

        // …and the employee card exposes it to the admin.
        $this->actingAs($admin)->get(route('dashboard.employee', $e))
            ->assertInertia(fn ($page) => $page
                ->where('forced.used', fn ($v) => (float) $v === 2.0)
                ->where('forced.remaining', fn ($v) => (float) $v === 3.0));
    }

    public function test_the_approval_screen_checks_the_balance_and_splits_pay(): void
    {
        // Only 1.25 VL accrued, but 5 days applied → 1.25 with pay / 3.75 without.
        $e = $this->employee(['credits_accrual_start' => now()->subMonthNoOverflow()->startOfMonth()]);
        $applicant = User::factory()->create(['employee_id' => $e->id]);
        $applicant->roles()->sync(Role::where('name', 'employee')->pluck('id'));
        $admin = $this->admin();

        $this->actingAs($applicant)->post(route('leave.store'), [
            'leave_type_id' => LeaveType::where('code', 'vacation')->value('id'),
            'office_department' => 'DP', 'applicant_last_name' => 'Bercades',
            'applicant_first_name' => 'Justin', 'date_filing' => now()->toDateString(),
            'position' => 'Clerk', 'detail_vacation' => 'within_philippines',
            // Mon–Fri Jul 20–24, 2026 → 6.C computes 5 working days.
            'date_from' => '2026-07-20',
            'date_to' => '2026-07-24', 'commutation' => 'not_requested',
        ]);

        $leave = LeaveApplication::firstOrFail();

        $this->actingAs($admin)->get(route('leave.show', $leave))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('balanceCheck.kind', 'VL')
                ->where('balanceCheck.sufficient', false)
                ->where('balanceCheck.with_pay', fn ($v) => (float) $v === 1.25)
                ->where('balanceCheck.without_pay', fn ($v) => (float) $v === 3.75)
                ->where('balanceCheck.balances.wellness', fn ($v) => (float) $v === 5.0));
    }

    public function test_the_employee_card_shows_balances_and_is_admin_only(): void
    {
        $e = $this->employee(['credits_accrual_start' => now()->subMonthNoOverflow()->startOfMonth()]);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('dashboard.employee', $e))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard/Employee')
                ->where('balances.vl', fn ($v) => (float) $v === 1.25)
                ->has('ledger'));

        $employeeUser = User::factory()->create();
        $employeeUser->roles()->sync(Role::where('name', 'employee')->pluck('id'));
        $this->actingAs($employeeUser)->get(route('dashboard.employee', $e))->assertForbidden();
    }

    public function test_a_wellness_leave_prints_under_others_on_the_form(): void
    {
        config(['agency.branch_suffix' => 'PAF']);
        $marie = User::factory()->create([
            'employee_id' => Employee::create([
                'emp_no' => '5112', 'first_name' => 'Marie Cris', 'last_name' => 'Uri',
            ])->id,
        ]);
        $marie->roles()->sync(Role::whereIn('name', ['admin', 'hr_officer'])->pluck('id'));

        $e = $this->employee();
        $applicant = User::factory()->create(['employee_id' => $e->id]);
        $applicant->roles()->sync(Role::where('name', 'employee')->pluck('id'));

        $this->actingAs($applicant)->post(route('leave.store'), [
            'leave_type_id' => LeaveType::where('code', 'wellness')->value('id'),
            'office_department' => 'DP', 'applicant_last_name' => 'Bercades',
            'applicant_first_name' => 'Justin', 'date_filing' => now()->toDateString(),
            'position' => 'Clerk',
            // Tue Jul 21, 2026 → a single working day.
            'date_from' => '2026-07-21',
            'date_to' => '2026-07-21', 'commutation' => 'not_requested',
        ]);

        $leave = LeaveApplication::firstOrFail();
        $this->withRecommender($leave);
        $this->actingAs($marie->fresh())->post(route('leave.decide', $leave), [
            'decision' => 'approved', 'days_with_pay' => 1,
        ]);

        $this->actingAs($marie->fresh())->get(route('leave.print', $leave->fresh()))
            ->assertOk()
            ->assertSee('Wellness Leave');   // printed on the Others line
    }
}
