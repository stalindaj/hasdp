<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Database\Seeders\RosterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * /setup re-runs the seeders on every deploy, so the roster must find the
 * accounts it made before even after an admin has edited them.
 */
class RosterSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_re_running_after_an_email_change_does_not_duplicate_the_account(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(RosterSeeder::class);
        $count = User::count();

        $user = User::where('username', '5868')->firstOrFail();
        $user->update(['email' => 'philip.changed@example.com']);

        $this->seed(RosterSeeder::class);

        $this->assertSame($count, User::count());
        $this->assertSame('philip.changed@example.com', $user->fresh()->email);
    }
}
