<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** Rathalos runs `artisan down` for the whole rollout (docs/zero-downtime-deploy.md): the readiness probe must still pass. */
class MaintenanceModeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Artisan::call('up');
        parent::tearDown();
    }

    public function test_pages_get_the_maintenance_page_but_status_keeps_answering(): void
    {
        Artisan::call('down', ['--retry' => 10, '--refresh' => 10]);

        $this->get('/about')->assertStatus(503);
        $this->getJson('/status')->assertOk()->assertJson(['status' => 'ok']);
    }
}
