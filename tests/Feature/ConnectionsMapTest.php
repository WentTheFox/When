<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The map is a tab of the Connections page; the old URL only forwards there. */
class ConnectionsMapTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_log_in(): void
    {
        $this->get('/dashboard/map')->assertRedirect();
    }

    public function test_the_old_map_url_forwards_to_the_map_tab_of_the_connections_page(): void
    {
        $this->actingAs(User::factory()->create())->get('/dashboard/map')->assertRedirect('/dashboard/connections?tab=map');
    }
}
