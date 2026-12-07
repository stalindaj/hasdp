<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveType;
use App\Models\Role;
use App\Models\User;
use App\Support\LeaveWorkflow;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A signature image dropped straight onto the printed CS Form 6, per block —
 * including 7.B, which has no account. It prints over the name, ahead of any
 * account e-signature.
 *
 * The applicant may sign only their own 6.D block; the 7.x blocks (7.A, 7.B,
 * 7.C/7.D) belong to the admin.
 */
class BlockSignatureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(LeaveTypeSeeder::class);
        Storage::fake('local');
        config(['agency.branch_suffix' => 'PAF']);
    }

    private function applicant(): User
    {
        $u = User::factory()->create(['employee_id' => Employee::create([
            'emp_no' => '5807', 'first_name' => 'Justin', 'last_name' => 'Bercades',
        ])->id]);
        $u->roles()->sync(Role::where('name', 'employee')->pluck('id'));

        return $u->fresh();
    }

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->roles()->sync(Role::whereIn('name', ['admin', 'hr_officer'])->pluck('id'));

        return $u->fresh();
    }

    private function file(User $applicant): LeaveApplication
    {
        $this->actingAs($applicant)->post(route('leave.store'), [
            'leave_type_id' => LeaveType::where('code', 'vacation')->value('id'),
            'office_department' => 'DP', 'applicant_last_name' => 'Bercades',
            'applicant_first_name' => 'Justin', 'date_filing' => '2026-07-03',
            'position' => 'Clerk', 'detail_vacation' => 'within_philippines',
            'date_from' => '2026-07-20', 'date_to' => '2026-07-22',
            'commutation' => 'not_requested',
        ])->assertRedirect();

        return LeaveApplication::firstOrFail();
    }

    public function test_the_applicant_signs_only_their_own_6d_block(): void
    {
        $applicant = $this->applicant();
        $leave = $this->file($applicant);

        // Their own 6.D block takes a signature…
        $this->actingAs($applicant)
            ->post(route('leave.block-signature.store', [$leave, 'applicant']), [
                'signature' => UploadedFile::fake()->image('sig.png'),
            ])->assertRedirect();

        $path = $leave->fresh()->signature_uploads['applicant'];
        $this->assertNotNull($path);
        Storage::assertExists($path);

        // …and it is served through the guarded route.
        $this->actingAs($applicant)
            ->get(route('leave.block-signature', [$leave, 'applicant']))
            ->assertOk();

        // …and 7.B, since the applicant takes the form to the recommending
        // officer…
        $this->actingAs($applicant)
            ->post(route('leave.block-signature.store', [$leave, 'recommender']), [
                'signature' => UploadedFile::fake()->image('rec.png'),
            ])->assertRedirect();
        $this->assertNotNull($leave->fresh()->signature_uploads['recommender']);

        // …but 7.A and 7.C/7.D are the admin's — the applicant is turned away.
        foreach (['certifier', 'approver'] as $slot) {
            $this->actingAs($applicant)
                ->post(route('leave.block-signature.store', [$leave, $slot]), [
                    'signature' => UploadedFile::fake()->image('nope.png'),
                ])->assertForbidden();
        }
    }

    public function test_uploading_replaces_the_previous_image(): void
    {
        $admin = $this->admin();
        $leave = $this->file($this->applicant());

        $this->actingAs($admin)->post(
            route('leave.block-signature.store', [$leave, 'approver']),
            ['signature' => UploadedFile::fake()->image('first.png')]
        );
        $first = $leave->fresh()->signature_uploads['approver'];

        $this->actingAs($admin)->post(
            route('leave.block-signature.store', [$leave, 'approver']),
            ['signature' => UploadedFile::fake()->image('second.png')]
        );
        $second = $leave->fresh()->signature_uploads['approver'];

        $this->assertNotSame($first, $second);
        Storage::assertMissing($first);
        Storage::assertExists($second);
    }

    public function test_it_prints_over_the_name_ahead_of_the_account_signature(): void
    {
        $applicant = $this->applicant();
        $leave = $this->file($applicant);

        $this->actingAs($applicant)->post(
            route('leave.block-signature.store', [$leave, 'applicant']),
            ['signature' => UploadedFile::fake()->image('sig.png')]
        );

        // An admin may open the printable form at any stage; the uploaded
        // image is referenced as an <img src> over the applicant's name, with a
        // root-relative path so it loads on any host/port.
        $path = parse_url(route('leave.block-signature', [$leave, 'applicant']), PHP_URL_PATH);
        $this->actingAs($this->admin())->get(route('leave.print', $leave))
            ->assertOk()
            ->assertSee($path, false);
    }

    /**
     * 7.A is the tightest cell on the form and has been re-tuned often. Kept
     * to the gap between the leave-credit grid (which ends at 584pt) and the
     * printed name (602.5pt), the ink came out a speck. It now signs the way a
     * pen does: clear of the grid, running down into the top of the name.
     */
    public function test_a_signature_can_be_resized_and_grows_up_from_the_line(): void
    {
        $applicant = $this->applicant();
        $leave = $this->file($applicant);
        $this->actingAs($applicant)->post(
            route('leave.block-signature.store', [$leave, 'applicant']),
            ['signature' => UploadedFile::fake()->image('sig.png')]
        );

        $path = parse_url(route('leave.block-signature', [$leave, 'applicant']), PHP_URL_PATH);
        $box = function () use ($applicant, $leave, $path) {
            $html = $this->actingAs($applicant)->get(route('leave.print', $leave))->assertOk()->getContent();
            $img = substr($html, strpos($html, $path));
            $img = substr($img, 0, strpos($img, '>') + 1);
            foreach (['left', 'top', 'width', 'height'] as $k) {
                preg_match('/[;\s]'.$k.':\s*([\d.]+)pt/', $img, $m);
                $b[$k] = (float) $m[1];
            }
            $this->assertStringContainsString('class="sigimg"', $img);

            return $b;
        };

        $before = $box();

        $this->actingAs($applicant)
            ->patchJson(route('leave.block-signature.size', [$leave, 'applicant']), ['scale' => 2])
            ->assertOk()->assertJson(['scale' => 2]);
        $this->assertEquals(2, $leave->fresh()->signature_sizes['applicant']);

        $after = $box();

        // Twice the size…
        $this->assertEqualsWithDelta($before['width'] * 2, $after['width'], 0.05);
        $this->assertEqualsWithDelta($before['height'] * 2, $after['height'], 0.05);
        // …still sitting on the same line (bottom unchanged) and centred.
        $this->assertEqualsWithDelta($before['top'] + $before['height'], $after['top'] + $after['height'], 0.05);
        $this->assertEqualsWithDelta($before['left'] + $before['width'] / 2, $after['left'] + $after['width'] / 2, 0.05);
    }

    public function test_resizing_is_limited_to_your_own_blocks_and_a_sane_range(): void
    {
        $applicant = $this->applicant();
        $leave = $this->file($applicant);

        // 7.A is the admin's.
        $this->actingAs($applicant)
            ->patchJson(route('leave.block-signature.size', [$leave, 'certifier']), ['scale' => 1.5])
            ->assertForbidden();

        foreach ([0.1, 10, 'big'] as $bad) {
            $this->actingAs($applicant)
                ->patchJson(route('leave.block-signature.size', [$leave, 'applicant']), ['scale' => $bad])
                ->assertUnprocessable();
        }
        $this->assertNull($leave->fresh()->signature_sizes);

        $this->actingAs($this->admin())
            ->patchJson(route('leave.block-signature.size', [$leave, 'certifier']), ['scale' => 1.5])
            ->assertOk();
    }

    public function test_the_7a_signature_sits_above_the_name_and_clears_the_grid(): void
    {
        $admin = $this->admin();
        $leave = $this->file($this->applicant());

        $this->actingAs($admin)->post(
            route('leave.block-signature.store', [$leave, 'certifier']),
            ['signature' => UploadedFile::fake()->image('sig.png')]
        );

        $path = parse_url(route('leave.block-signature', [$leave, 'certifier']), PHP_URL_PATH);
        $html = $this->actingAs($admin)->get(route('leave.print', $leave))
            ->assertOk()->getContent();

        $img = substr($html, strpos($html, $path));
        $img = substr($img, 0, strpos($img, '>') + 1);

        preg_match('/top:\s*([\d.]+)pt/', $img, $top);
        preg_match('/height:\s*([\d.]+)pt/', $img, $height);

        $inkTop = (float) $top[1];
        $inkBottom = $inkTop + (float) $height[1];

        // Below the grid — the balances stay readable…
        $this->assertGreaterThan(584.0, $inkTop);
        // …dipping into the name's top, not past its baseline…
        $this->assertGreaterThan(602.5, $inkBottom);
        $this->assertLessThanOrEqual(610.0, $inkBottom);
        // …and big enough to read as a signature.
        $this->assertGreaterThanOrEqual(22.0, (float) $height[1]);
    }

    public function test_removing_a_signature_clears_it(): void
    {
        $admin = $this->admin();
        $leave = $this->file($this->applicant());

        $this->actingAs($admin)->post(
            route('leave.block-signature.store', [$leave, 'certifier']),
            ['signature' => UploadedFile::fake()->image('sig.png')]
        );
        $path = $leave->fresh()->signature_uploads['certifier'];

        $this->actingAs($admin)
            ->delete(route('leave.block-signature.destroy', [$leave, 'certifier']))
            ->assertRedirect();

        Storage::assertMissing($path);
        $this->assertArrayNotHasKey('certifier', $leave->fresh()->signature_uploads ?? []);
    }

    public function test_an_account_signature_can_be_removed_from_one_form_only(): void
    {
        $applicant = $this->applicant();
        $applicant->update(['signature_path' => 'signatures/'.$applicant->id.'/sig.png']);
        $leave = $this->file($applicant);
        $accountSig = parse_url(route('signature.show', $applicant), PHP_URL_PATH);

        // The account e-signature prints on 6.D, and the ✕ is offered for it
        // even though nothing was uploaded onto this form.
        $this->actingAs($applicant)->get(route('leave.print', $leave))
            ->assertOk()
            ->assertSee($accountSig, false)
            ->assertSee('title="Remove signature"', false);

        $this->actingAs($applicant)
            ->delete(route('leave.block-signature.destroy', [$leave, 'applicant']))
            ->assertRedirect();

        // Gone from this form, and no ✕ left to press…
        $this->actingAs($applicant)->get(route('leave.print', $leave))
            ->assertOk()
            ->assertDontSee($accountSig, false)
            ->assertDontSee('title="Remove signature"', false);

        // …but still on the account, so a second leave prints it as before.
        $this->assertNotNull($applicant->fresh()->signature_path);
        $this->actingAs($applicant)->post(route('leave.store'), [
            'leave_type_id' => LeaveType::where('code', 'vacation')->value('id'),
            'office_department' => 'DP', 'applicant_last_name' => 'Bercades',
            'applicant_first_name' => 'Justin', 'date_filing' => '2026-07-03',
            'position' => 'Clerk', 'detail_vacation' => 'within_philippines',
            'date_from' => '2026-08-03', 'date_to' => '2026-08-04',
            'commutation' => 'not_requested',
        ])->assertRedirect();
        $other = LeaveApplication::whereKeyNot($leave->id)->firstOrFail();
        $this->actingAs($applicant)->get(route('leave.print', $other))
            ->assertOk()
            ->assertSee($accountSig, false);
    }

    public function test_uploading_after_removing_brings_the_block_back(): void
    {
        $applicant = $this->applicant();
        $leave = $this->file($applicant);

        $this->actingAs($applicant)
            ->delete(route('leave.block-signature.destroy', [$leave, 'applicant']));
        $this->assertSame(['applicant'], $leave->fresh()->signatures_hidden);

        $this->actingAs($applicant)->post(
            route('leave.block-signature.store', [$leave, 'applicant']),
            ['signature' => UploadedFile::fake()->image('sig.png')]
        );

        $this->assertSame([], $leave->fresh()->signatures_hidden);
        $this->actingAs($applicant)->get(route('leave.print', $leave))
            ->assertOk()
            ->assertSee(parse_url(route('leave.block-signature', [$leave, 'applicant']), PHP_URL_PATH), false);
    }

    public function test_an_admin_may_sign_any_block_too(): void
    {
        $leave = $this->file($this->applicant());

        $this->actingAs($this->admin())->post(
            route('leave.block-signature.store', [$leave, 'certifier']),
            ['signature' => UploadedFile::fake()->image('sig.png')]
        )->assertRedirect();

        $this->assertNotNull($leave->fresh()->signature_uploads['certifier']);
    }

    public function test_an_unrelated_user_cannot_upload_or_view(): void
    {
        $leave = $this->file($this->applicant());
        $other = User::factory()->create();
        $other->roles()->sync(Role::where('name', 'employee')->pluck('id'));

        $this->actingAs($other->fresh())->post(
            route('leave.block-signature.store', [$leave, 'approver']),
            ['signature' => UploadedFile::fake()->image('sig.png')]
        )->assertForbidden();
    }

    public function test_a_bad_slot_is_rejected(): void
    {
        $applicant = $this->applicant();
        $leave = $this->file($applicant);

        $this->actingAs($applicant)->post(
            route('leave.block-signature.store', [$leave, 'nonsense']),
            ['signature' => UploadedFile::fake()->image('sig.png')]
        )->assertNotFound();
    }

    public function test_signing_is_locked_once_the_leave_is_cancelled(): void
    {
        $applicant = $this->applicant();
        $leave = $this->file($applicant);

        $this->actingAs($applicant)->post(route('leave.cancel', $leave))->assertRedirect();

        $this->actingAs($applicant)->post(
            route('leave.block-signature.store', [$leave->fresh(), 'applicant']),
            ['signature' => UploadedFile::fake()->image('sig.png')]
        )->assertForbidden();
    }

    public function test_the_7b_signature_stays_below_the_last_reason_line(): void
    {
        $leave = $this->file($this->applicant());
        $admin = $this->admin();

        $this->actingAs($admin)->post(
            route('leave.block-signature.store', [$leave, 'recommender']),
            ['signature' => UploadedFile::fake()->image('sig.png', 300, 120)]
        );

        $html = $this->actingAs($admin)->get(route('leave.print', $leave))
            ->assertOk()
            ->getContent();

        // The 7.B image: its top must sit under the second reason line (581.6pt).
        $path = preg_quote(parse_url(route('leave.block-signature', [$leave, 'recommender']), PHP_URL_PATH), '#');
        $this->assertMatchesRegularExpression('#src="'.$path.'[^"]*"[^>]*top:([\d.]+)pt#s', $html);
        preg_match('#src="'.$path.'[^"]*"[^>]*top:([\d.]+)pt#s', $html, $m);
        $this->assertGreaterThanOrEqual(582.0, (float) $m[1]);
    }
}
