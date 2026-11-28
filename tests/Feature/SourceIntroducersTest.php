<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionAttributeDefinition;
use App\Models\ConnectionAttributeValue;
use App\Models\ConnectionSource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A source's introducers are written into the connections' primary introducer field, in the same request. */
class SourceIntroducersTest extends TestCase
{
    use RefreshDatabase;

    private function setup3(User $user): array
    {
        $field = ConnectionAttributeDefinition::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'label_ciphertext' => 'l', 'type' => 'introducer']);
        $connection = Connection::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'name_ciphertext' => 'c']);
        $source = ConnectionSource::create(['user_id' => $user->id, 'name_ciphertext' => 's']);

        return [$field, $connection, $source];
    }

    private function payload(ConnectionSource $source, array $mirror): array
    {
        return ['name_ciphertext' => $source->name_ciphertext, 'mirror_values' => [$mirror]];
    }

    public function test_the_primary_introducer_setting_takes_only_the_owners_introducer_fields(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        [$field] = $this->setup3($user);
        [$theirs] = $this->setup3($other);
        $relationship = ConnectionAttributeDefinition::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'label_ciphertext' => 'l', 'type' => 'relationship']);

        $this->actingAs($user)->patch('/settings', ['primary_introducer_definition_id' => $field->id])->assertSessionHasNoErrors();
        $this->assertSame($field->id, $user->fresh()->primary_introducer_definition_id);

        foreach ([$theirs, $relationship] as $bad) {
            $this->actingAs($user)->patch('/settings', ['primary_introducer_definition_id' => $bad->id])->assertSessionHasErrors('primary_introducer_definition_id');
        }
    }

    public function test_updating_a_source_writes_the_connections_introducer_value(): void
    {
        $user = User::factory()->create();
        [$field, $connection, $source] = $this->setup3($user);

        $this->actingAs($user)->patchJson("/dashboard/connection-sources/{$source->id}", $this->payload($source, [
            'connection_id' => $connection->id, 'attribute_definition_id' => $field->id, 'value_ciphertext' => 'new', 'base_ciphertext' => null,
        ]))->assertOk();

        $this->assertSame('new', ConnectionAttributeValue::where('connection_id', $connection->id)->where('attribute_definition_id', $field->id)->value('value_ciphertext'));

        $this->actingAs($user)->patchJson("/dashboard/connection-sources/{$source->id}", $this->payload($source, [
            'connection_id' => $connection->id, 'attribute_definition_id' => $field->id, 'value_ciphertext' => null, 'base_ciphertext' => 'new',
        ]))->assertOk();

        $this->assertSame(0, ConnectionAttributeValue::where('connection_id', $connection->id)->count());
    }

    public function test_a_changed_value_conflicts_and_rolls_the_source_back(): void
    {
        $user = User::factory()->create();
        [$field, $connection, $source] = $this->setup3($user);
        ConnectionAttributeValue::create(['connection_id' => $connection->id, 'attribute_definition_id' => $field->id, 'value_ciphertext' => 'current']);

        $this->actingAs($user)->patchJson("/dashboard/connection-sources/{$source->id}", ['name_ciphertext' => 'renamed'] + $this->payload($source, [
            'connection_id' => $connection->id, 'attribute_definition_id' => $field->id, 'value_ciphertext' => 'x', 'base_ciphertext' => 'stale',
        ]))->assertStatus(409);

        $this->assertSame('s', $source->fresh()->name_ciphertext);
    }

    public function test_only_introducer_fields_and_own_connections_can_be_written(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        [$field, $connection, $source] = $this->setup3($user);
        [, $theirConnection] = $this->setup3($other);
        $text = ConnectionAttributeDefinition::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'label_ciphertext' => 'l', 'type' => 'text']);

        $this->actingAs($user)->patchJson("/dashboard/connection-sources/{$source->id}", $this->payload($source, [
            'connection_id' => $connection->id, 'attribute_definition_id' => $text->id, 'value_ciphertext' => 'x', 'base_ciphertext' => null,
        ]))->assertStatus(422);

        $this->actingAs($user)->patchJson("/dashboard/connection-sources/{$source->id}", $this->payload($source, [
            'connection_id' => $theirConnection->id, 'attribute_definition_id' => $field->id, 'value_ciphertext' => 'x', 'base_ciphertext' => null,
        ]))->assertStatus(422);
    }
}
