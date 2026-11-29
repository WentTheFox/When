<?php

namespace Tests\Feature;

use App\Models\ConnectionAttributeDefinition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MapIconFieldsTest extends TestCase
{
    use RefreshDatabase;

    private function field(User $user, string $type = 'text'): ConnectionAttributeDefinition
    {
        return ConnectionAttributeDefinition::create([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'label_ciphertext' => 'opaque', 'type' => $type,
        ]);
    }

    public function test_the_setting_only_accepts_own_fields_and_is_handed_to_the_connections_page(): void
    {
        $user = User::factory()->create();
        $mine = $this->field($user, 'boolean');
        $other = $this->field($user, 'country');
        $theirs = $this->field(User::factory()->create());

        $this->actingAs($user)->patch('/settings', ['map_icon_field_ids' => [$mine->id, $other->id]])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$mine->id, $other->id], $user->mapIconFields()->pluck('connection_attribute_definitions.id')->all());

        $this->actingAs($user)->patch('/settings', ['map_icon_field_ids' => [$theirs->id]])->assertSessionHasErrors('map_icon_field_ids.0');

        $this->actingAs($user)->get('/dashboard/connections')
            ->assertInertia(fn ($page) => $page->has('mapIconFieldIds', 2));
        $this->actingAs($user)->get('/settings')
            ->assertInertia(fn ($page) => $page->has('mapIconFieldDefinitions', 2)->has('settings.map_icon_field_ids', 2));

        $this->actingAs($user)->patch('/settings', ['map_icon_field_ids' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, $user->mapIconFields()->count());
    }

    public function test_a_field_used_for_map_icons_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        $field = $this->field($user);
        $user->mapIconFields()->attach($field->id);

        $this->actingAs($user)->deleteJson("/dashboard/connection-attribute-definitions/{$field->id}")->assertStatus(422);
    }

    public function test_the_colour_field_is_one_own_field_handed_to_the_page_and_protected_from_deletion(): void
    {
        $user = User::factory()->create();
        $mine = $this->field($user, 'boolean');
        $theirs = $this->field(User::factory()->create());

        $this->actingAs($user)->patch('/settings', ['map_color_definition_id' => $theirs->id])->assertSessionHasErrors('map_color_definition_id');
        $this->assertNull($user->refresh()->map_color_definition_id);

        $this->actingAs($user)->patch('/settings', ['map_color_definition_id' => $mine->id])->assertSessionHasNoErrors();
        $this->assertSame($mine->id, $user->refresh()->map_color_definition_id);

        $this->actingAs($user)->get('/dashboard/connections')->assertInertia(fn ($page) => $page->where('mapColorFieldId', $mine->id));
        $this->actingAs($user)->get('/settings')->assertInertia(fn ($page) => $page->where('settings.map_color_definition_id', $mine->id));
        $this->actingAs($user)->deleteJson("/dashboard/connection-attribute-definitions/{$mine->id}")->assertStatus(422);

        $this->actingAs($user)->patch('/settings', ['map_color_definition_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($user->refresh()->map_color_definition_id);
    }
}
