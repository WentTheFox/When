<?php

namespace Tests\Feature;

use App\Models\ConnectionAttributeDefinition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The setting that picks the relationship field where a connection lists whoever introduced it. */
class IntroducedBySettingTest extends TestCase
{
    use RefreshDatabase;

    private function definition(User $user, string $type): ConnectionAttributeDefinition
    {
        return ConnectionAttributeDefinition::create([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'label_ciphertext' => 'opaque', 'type' => $type,
        ]);
    }

    public function test_accepts_a_relationship_field_and_can_be_cleared(): void
    {
        $user = User::factory()->create();
        $field = $this->definition($user, 'relationship');

        $this->actingAs($user)->patch('/settings', ['introduced_by_definition_id' => $field->id])->assertSessionHasNoErrors();
        $this->assertSame($field->id, $user->fresh()->introduced_by_definition_id);

        $this->actingAs($user)->patch('/settings', ['introduced_by_definition_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->introduced_by_definition_id);
    }

    public function test_rejects_other_types_and_other_owners_fields(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        foreach ([$this->definition($user, 'connection'), $this->definition($user, 'introducer'), $this->definition($other, 'relationship')] as $field) {
            $this->actingAs($user)->patch('/settings', ['introduced_by_definition_id' => $field->id])
                ->assertSessionHasErrors('introduced_by_definition_id');
        }
    }

    public function test_the_connections_page_receives_the_field_and_the_settings_page_the_candidates(): void
    {
        $user = User::factory()->create();
        $field = $this->definition($user, 'relationship');
        $this->definition($user, 'connection');
        $user->forceFill(['introduced_by_definition_id' => $field->id])->save();

        $this->actingAs($user)->get('/dashboard/connections')
            ->assertInertia(fn ($page) => $page->where('introducedFieldId', $field->id));
        $this->actingAs($user)->get('/settings')
            ->assertInertia(fn ($page) => $page->has('introducedByDefinitions', 1)->where('settings.introduced_by_definition_id', $field->id));
    }
}
