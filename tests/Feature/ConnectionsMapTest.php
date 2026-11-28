<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionAttributeDefinition;
use App\Models\ConnectionAttributeValue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ConnectionsMapTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected(): void
    {
        $this->get('/dashboard/map')->assertRedirect();
    }

    public function test_the_map_only_gets_the_owners_connections_as_ciphertext(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $mine = Connection::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'name_ciphertext' => 'cipher-mine']);
        Connection::create(['id' => Str::uuid(), 'user_id' => $other->id, 'name_ciphertext' => 'cipher-theirs']);

        $this->actingAs($owner)->get('/dashboard/map')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('connections', 1)
            ->where('connections.0.id', (string) $mine->id)
            ->where('connections.0.name_ciphertext', 'cipher-mine')
            ->has('sources', 0)
            ->has('categories', 0)
            ->has('discord')->has('vrchat')->has('telegram'));
    }

    public function test_the_map_gets_only_the_alternative_names_field_values(): void
    {
        $owner = User::factory()->create();
        $mine = Connection::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'name_ciphertext' => 'c']);
        $field = ConnectionAttributeDefinition::create(['user_id' => $owner->id, 'label_ciphertext' => 'l', 'type' => 'text']);
        $other = ConnectionAttributeDefinition::create(['user_id' => $owner->id, 'label_ciphertext' => 'l', 'type' => 'text']);
        ConnectionAttributeValue::create(['connection_id' => $mine->id, 'attribute_definition_id' => $field->id, 'value_ciphertext' => 'alt-cipher']);
        ConnectionAttributeValue::create(['connection_id' => $mine->id, 'attribute_definition_id' => $other->id, 'value_ciphertext' => 'unrelated']);

        $this->actingAs($owner)->get('/dashboard/map')->assertInertia(fn (Assert $page) => $page->has('alternativeNames', 0));

        $owner->forceFill(['alternative_names_definition_id' => $field->id])->save();

        $this->actingAs($owner)->get('/dashboard/map')->assertInertia(fn (Assert $page) => $page
            ->has('alternativeNames', 1)
            ->where('alternativeNames.0.value_ciphertext', 'alt-cipher'));
    }
}
