<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveType;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Signatories set on one leave carry forward to the same applicant's next
 * leave, so nobody retypes their usual recommending officer or approver.
 */
class RememberedSignatoriesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(LeaveTypeSeeder::class);
        config(['agency.branch_suffix' => 'PAF']);

        $this->admin = $this->person('5112', 'Marie Cris', 'Uri', ['admin', 'hr_officer']);
        $this->approver = $this->person('1001', 'Maricel', 'Tabaco', ['approver']);
    }

    private function person(string $no, string $first, string $last, array $roles): User
    {
        $u = User::factory()->create(['name' => "$first $last", 'employee_id' => Employee::create([
            'emp_no' => $no, 'first_name' => $first, 'last_name' => $last,
        ])->id]);
        $u->roles()->sync(Role::whereIn('name', $roles)->pluck('id'));

        return $u->fresh();
    }

    private function file(User $applicant): LeaveApplication
    {
        $this->actingAs($applicant)->post(route('leave.store'), [
            'leave_type_id' => LeaveType::where('code', 'vacation')->value('id'),
            'office_department' => 'SAO', 'applicant_last_name' => $applicant->employee->last_name,
            'applicant_first_name' => $applicant->employee->first_name, 'date_filing' => '2026-12-01',
            'position' => 'Clerk', 'detail_vacation' => 'within_philippines',
            'date_from' => '2026-12-07', 'date_to' => '2026-12-08',
            'commutation' => 'not_requested',
        ])->assertRedirect();

        return LeaveApplication::latest('id')->firstOrFail();
    }

    private function set(LeaveApplication $leave, string $slot, array $fields): void
    {
        $this->actingAs($this->admin)
            ->patch(route('leave.signatory', $leave), ['slot' => $slot] + $fields)
            ->assertRedirect();
    }

    public function test_the_next_leave_copies_the_signatories_set_on_the_last_one(): void
    {
        $dianne = $this->person('6001', 'Dianne', 'Relato', ['employee']);

        $first = $this->file($dianne);
        $this->assertNull($first->recommender_sig);
        $this->assertSame($this->approver->id, $first->approver_id);

        $this->set($first, 'recommender', ['type' => 'military', 'name' => 'Dexter J Eclar', 'rank' => 'MAJ']);
        $this->set($first, 'approver', ['type' => 'military', 'name' => 'Nolan Anacleto G Tumesa MNSA', 'rank' => 'COL']);

        $next = $this->file($dianne);

        $this->assertSame('DEXTER J ECLAR', $next->recommender_sig['name']);
        $this->assertSame('MAJ', $next->recommender_sig['rank']);
        $this->assertSame('NOLAN ANACLETO G TUMESA MNSA', $next->approver_sig['name']);
        $this->assertSame('COL', $next->approver_sig['rank']);
        // Not the role holder, so Maricel's e-signature can never print there.
        $this->assertNull($next->approver_id);
        // 7.A was never changed — still the default certifier.
        $this->assertSame($this->admin->id, $next->hr_officer_id);

        // Someone else's leave is untouched.
        $other = $this->file($this->person('6002', 'Juan', 'Cruz', ['employee']));
        $this->assertNull($other->recommender_sig);
        $this->assertSame($this->approver->id, $other->approver_id);
    }

    public function test_the_latest_change_wins_and_a_cleared_block_is_not_carried(): void
    {
        $dianne = $this->person('6001', 'Dianne', 'Relato', ['employee']);

        $first = $this->file($dianne);
        $this->set($first, 'recommender', ['type' => 'military', 'name' => 'Dexter J Eclar', 'rank' => 'MAJ']);

        $second = $this->file($dianne);
        $this->set($second, 'recommender', ['type' => 'civilian', 'name' => 'Ana Santos', 'position' => 'Chief Clerk']);
        $this->assertSame('ANA SANTOS', $this->file($dianne)->recommender_sig['name']);

        $this->set($second, 'recommender', ['type' => 'military', 'name' => '']);
        $this->assertNull($this->file($dianne)->recommender_sig);
    }
}
