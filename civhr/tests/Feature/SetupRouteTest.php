<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * The one-time /setup/<token> page that runs migrations on the shell-less
 * host. A failure must show its real message, not a bare "500 Server Error".
 */
class SetupRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_is_hidden_without_the_right_token(): void
    {
        config(['app.setup_token' => '']);
        $this->get('/setup/anything')->assertNotFound();

        config(['app.setup_token' => 'secret']);
        $this->get('/setup/wrong')->assertNotFound();
    }

    public function test_it_migrates_and_seeds_and_says_done(): void
    {
        config(['app.setup_token' => 'secret']);

        $this->get('/setup/secret')
            ->assertOk()
            ->assertSee('== migrate ==')
            ->assertSee('== db:seed ==')
            ->assertSee('DONE.');
    }

    public function test_a_failing_step_shows_its_error_instead_of_a_bare_500(): void
    {
        config(['app.setup_token' => 'secret']);
        Artisan::command('migrate {--force}', function () {
            throw new \RuntimeException('Table already exists: photo_path');
        });

        $this->get('/setup/secret')
            ->assertStatus(500)
            ->assertSee('FAILED: RuntimeException: Table already exists: photo_path')
            ->assertSee('NOT DONE')
            ->assertDontSee('== db:seed ==');
    }
}
