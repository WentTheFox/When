<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionAttributeValue;
use App\Models\ConnectionSource;
use App\Models\ConnectionSourceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConnectionsGraphTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_graph_never_includes_another_users_nodes_or_edges(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $mine = Connection::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'name_ciphertext' => 'x']);
        $theirs = Connection::create(['id' => Str::uuid(), 'user_id' => $other->id, 'name_ciphertext' => 'y']);

        $response = $this->actingAs($owner)->getJson('/dashboard/connections/graph');

        $response->assertOk();
        $ids = array_column($response->json('nodes'), 'id');
        $this->assertContains((string) $mine->id, $ids);
        $this->assertNotContains((string) $theirs->id, $ids);
    }

    public function test_a_source_node_carries_its_categorys_color_key(): void
    {
        $owner = User::factory()->create();

        $category = ConnectionSourceCategory::create([
            'id' => Str::uuid(),
            'user_id' => $owner->id,
            'name_ciphertext' => 'x',
            'color_key' => 'jade',
        ]);
        $source = ConnectionSource::create([
            'id' => Str::uuid(),
            'user_id' => $owner->id,
            'category_id' => $category->id,
            'name_ciphertext' => 'x',
        ]);
        $connection = Connection::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'name_ciphertext' => 'x']);
        $connection->sources()->attach((string) $source->id);

        $response = $this->actingAs($owner)->getJson('/dashboard/connections/graph');

        $response->assertOk();
        $nodes = collect($response->json('nodes'));
        $sourceNode = $nodes->firstWhere('id', (string) $source->id);
        $this->assertSame('source', $sourceNode['type']);
        $this->assertSame('jade', $sourceNode['color_key']);

        $edges = collect($response->json('edges'));
        $introduced = $edges->firstWhere('kind', 'introduced');
        $this->assertSame((string) $connection->id, $introduced['from']);
        $this->assertSame((string) $source->id, $introduced['to']);
    }

    public function test_a_sources_own_color_overrides_its_categorys_and_icons_round_trip(): void
    {
        $owner = User::factory()->create();

        $category = ConnectionSourceCategory::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'name_ciphertext' => 'x', 'color_key' => 'jade']);
        $this->actingAs($owner)->patchJson("/dashboard/connection-source-categories/{$category->id}", ['name_ciphertext' => 'x', 'color_key' => 'jade', 'icon_ciphertext' => 'cat-icon'])->assertOk();

        $source = ConnectionSource::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'category_id' => $category->id, 'name_ciphertext' => 'x']);
        $this->actingAs($owner)->patchJson("/dashboard/connection-sources/{$source->id}", ['name_ciphertext' => 'x', 'category_id' => $category->id, 'color_key' => 'not-a-color'])->assertUnprocessable();
        $this->actingAs($owner)->patchJson("/dashboard/connection-sources/{$source->id}", ['name_ciphertext' => 'x', 'category_id' => $category->id, 'color_key' => 'blue', 'icon_ciphertext' => 'src-icon'])->assertOk();

        $this->assertSame('cat-icon', $category->fresh()->icon_ciphertext);
        $this->assertSame('src-icon', $source->fresh()->icon_ciphertext);
        $node = collect($this->actingAs($owner)->getJson('/dashboard/connections/graph')->json('nodes'))->firstWhere('id', (string) $source->id);
        $this->assertSame('blue', $node['color_key']);

        // Clearing the override falls back to the category's color.
        $this->actingAs($owner)->patchJson("/dashboard/connection-sources/{$source->id}", ['name_ciphertext' => 'x', 'category_id' => $category->id, 'color_key' => null, 'icon_ciphertext' => null])->assertOk();
        $node = collect($this->actingAs($owner)->getJson('/dashboard/connections/graph')->json('nodes'))->firstWhere('id', (string) $source->id);
        $this->assertSame('jade', $node['color_key']);
        $this->assertNull($source->fresh()->icon_ciphertext);
    }

    public function test_a_sources_previous_names_round_trip_as_one_opaque_blob(): void
    {
        $owner = User::factory()->create();
        $id = (string) Str::uuid();

        $this->actingAs($owner)->postJson('/dashboard/connection-sources', ['id' => $id, 'name_ciphertext' => 'n', 'previous_names_ciphertext' => 'old-names'])->assertCreated();
        $this->assertSame('old-names', ConnectionSource::find($id)->previous_names_ciphertext);

        $this->actingAs($owner)->patchJson("/dashboard/connection-sources/{$id}", ['name_ciphertext' => 'n', 'previous_names_ciphertext' => 'newer'])->assertOk();
        $this->assertSame('newer', ConnectionSource::find($id)->previous_names_ciphertext);

        $this->actingAs($owner)->patchJson("/dashboard/connection-sources/{$id}", ['name_ciphertext' => 'n', 'previous_names_ciphertext' => null])->assertOk();
        $this->assertNull(ConnectionSource::find($id)->previous_names_ciphertext);

        $this->actingAs($owner)->get('/dashboard/connections')->assertInertia(fn ($page) => $page->has('sources.0.previous_names_ciphertext'));
    }

    public function test_a_source_node_carries_the_icon_it_inherits_and_whose_key_opens_it(): void
    {
        $owner = User::factory()->create();
        $category = ConnectionSourceCategory::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'name_ciphertext' => 'x', 'icon_ciphertext' => 'cat-icon']);
        $inherits = ConnectionSource::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'category_id' => $category->id, 'name_ciphertext' => 'x']);
        $own = ConnectionSource::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'category_id' => $category->id, 'name_ciphertext' => 'x', 'icon_ciphertext' => 'own-icon']);
        $plain = ConnectionSource::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'name_ciphertext' => 'x']);

        $nodes = collect($this->actingAs($owner)->getJson('/dashboard/connections/graph')->json('nodes'));

        $this->assertSame(['cat-icon', (string) $category->id], [$nodes->firstWhere('id', (string) $inherits->id)['icon_ciphertext'], $nodes->firstWhere('id', (string) $inherits->id)['icon_key_id']]);
        $this->assertSame(['own-icon', (string) $own->id], [$nodes->firstWhere('id', (string) $own->id)['icon_ciphertext'], $nodes->firstWhere('id', (string) $own->id)['icon_key_id']]);
        $this->assertNull($nodes->firstWhere('id', (string) $plain->id)['icon_ciphertext']);
        $this->assertNull($nodes->firstWhere('id', (string) $plain->id)['icon_key_id']);
    }

    public function test_a_source_field_can_be_chosen_for_the_graph_and_is_handed_over_once_it_is(): void
    {
        $owner = User::factory()->create();
        $a = Connection::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'name_ciphertext' => 'x']);
        $field = $owner->connectionAttributeDefinitions()->create(['id' => (string) Str::uuid(), 'label_ciphertext' => 'l', 'type' => 'source', 'sort_order' => 1]);
        ConnectionAttributeValue::create(['connection_id' => $a->id, 'attribute_definition_id' => $field->id, 'value_ciphertext' => 'blob']);

        $this->actingAs($owner)->patch('/settings', ['graph_field_ids' => [$field->id]])->assertSessionHasNoErrors();

        $values = $this->actingAs($owner)->getJson('/dashboard/connections/graph')->assertOk()->json('field_values');
        $this->assertCount(1, $values);
        $this->assertSame('source', $values[0]['type']);
    }

    public function test_introducer_fields_are_always_handed_over_without_being_bound_to_the_graph(): void
    {
        $owner = User::factory()->create();
        $a = Connection::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'name_ciphertext' => 'x']);
        $field = $owner->connectionAttributeDefinitions()->create(['id' => (string) Str::uuid(), 'label_ciphertext' => 'l', 'type' => 'introducer', 'sort_order' => 1]);
        ConnectionAttributeValue::create(['connection_id' => $a->id, 'attribute_definition_id' => $field->id, 'value_ciphertext' => 'blob']);

        $values = $this->actingAs($owner)->getJson('/dashboard/connections/graph')->assertOk()->json('field_values');

        $this->assertCount(1, $values);
        $this->assertSame('introducer', $values[0]['type']);
        $this->assertSame('blob', $values[0]['value_ciphertext']);
    }

    public function test_connection_edges_are_never_computed_server_side_only_bound_field_ciphertext_is_handed_over(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $a = Connection::create(['id' => Str::uuid(), 'user_id' => $owner->id, 'name_ciphertext' => 'x']);
        $bound = $owner->connectionAttributeDefinitions()->create(['id' => (string) Str::uuid(), 'label_ciphertext' => 'l', 'type' => 'relationship', 'sort_order' => 1]);
        $unbound = $owner->connectionAttributeDefinitions()->create(['id' => (string) Str::uuid(), 'label_ciphertext' => 'l', 'type' => 'relationship', 'sort_order' => 2]);
        $owner->graphFields()->attach($bound->id);

        foreach ([$bound, $unbound] as $definition) {
            ConnectionAttributeValue::create([
                'connection_id' => $a->id,
                'attribute_definition_id' => $definition->id,
                'value_ciphertext' => 'blob-'.$definition->id,
            ]);
        }

        $response = $this->actingAs($owner)->getJson('/dashboard/connections/graph');

        $response->assertOk();
        $this->assertSame([], collect($response->json('edges'))->where('kind', 'mutual')->values()->all());
        $values = $response->json('field_values');
        $this->assertCount(1, $values);
        $this->assertSame('blob-'.$bound->id, $values[0]['value_ciphertext']);
        $this->assertSame('relationship', $values[0]['type']);
        $this->assertSame((string) $a->id, $values[0]['connection_id']);

        $this->assertSame([], $this->actingAs($other)->getJson('/dashboard/connections/graph')->json('field_values'));
    }

    public function test_category_color_key_must_be_a_valid_palette_key(): void
    {
        $owner = User::factory()->create();

        $response = $this->actingAs($owner)->postJson('/dashboard/connection-source-categories', [
            'id' => (string) Str::uuid(),
            'name_ciphertext' => 'x',
            'color_key' => 'not-a-real-color',
        ]);

        $response->assertStatus(422);
    }

    public function test_category_color_key_can_be_saved_and_cleared(): void
    {
        $owner = User::factory()->create();
        $id = (string) Str::uuid();

        $this->actingAs($owner)->postJson('/dashboard/connection-source-categories', [
            'id' => $id,
            'name_ciphertext' => 'x',
            'color_key' => 'teal',
        ])->assertCreated();

        $this->assertDatabaseHas('connection_source_categories', ['id' => $id, 'color_key' => 'teal']);

        $this->actingAs($owner)->patchJson("/dashboard/connection-source-categories/{$id}", [
            'name_ciphertext' => 'x',
            'color_key' => null,
        ])->assertOk();

        $this->assertDatabaseHas('connection_source_categories', ['id' => $id, 'color_key' => null]);
    }
}
