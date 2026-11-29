<?php

namespace Tests\Feature;

use App\Models\ConnectionAttributeDefinition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** One custom field holds one kind of account id: the VRChat, Discord, Telegram and Steam fields must all differ, whichever one is being saved. */
class IdFieldConflictTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMNS = [
        'vrchat' => 'vrchat_user_id_definition_id',
        'discord' => 'discord_user_id_definition_id',
        'telegram' => 'telegram_user_id_definition_id',
        'steam' => 'steam_user_id_definition_id',
    ];

    private function field(User $user): string
    {
        return ConnectionAttributeDefinition::create([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'label_ciphertext' => 'opaque', 'type' => 'identifier_list',
        ])->id;
    }

    /** @return array{0: string, 1: array<string, mixed>} the route and body that save one service's field. */
    private function save(string $service, ?string $fieldId): array
    {
        $column = self::COLUMNS[$service];

        return match ($service) {
            'vrchat', 'discord' => [route('settings.vrcx.update'), [$column => $fieldId]],
            'telegram' => [route('settings.telegram.update'), [$column => $fieldId]],
            'steam' => [route('settings.steam.update'), [$column => $fieldId]],
        };
    }

    private function saveField(User $user, string $service, ?string $fieldId): TestResponse
    {
        [$url, $body] = $this->save($service, $fieldId);

        return in_array($service, ['vrchat', 'discord'], true)
            ? $this->actingAs($user)->patch($url, $body)
            : $this->actingAs($user)->put($url, $body);
    }

    /** @return iterable<string, array{string, string}> every ordered pair of different services. */
    public static function pairs(): iterable
    {
        foreach (array_keys(self::COLUMNS) as $first) {
            foreach (array_keys(self::COLUMNS) as $second) {
                if ($first !== $second) {
                    yield "$second field cannot be the $first one" => [$first, $second];
                }
            }
        }
    }

    #[DataProvider('pairs')]
    public function test_a_field_already_used_by_another_service_is_refused(string $first, string $second): void
    {
        $user = User::factory()->create();
        $field = $this->field($user);
        $user->forceFill([self::COLUMNS[$first] => $field])->save();

        $this->saveField($user, $second, $field)->assertSessionHasErrors(self::COLUMNS[$second]);

        $this->assertNull($user->refresh()->{self::COLUMNS[$second]});
        $this->assertSame($field, $user->{self::COLUMNS[$first]});
    }

    public function test_a_different_field_is_accepted_for_every_service(): void
    {
        $user = User::factory()->create();

        foreach (array_keys(self::COLUMNS) as $service) {
            $this->saveField($user, $service, $this->field($user))->assertSessionHasNoErrors();
        }

        $this->assertCount(4, array_unique(array_filter(array_map(fn ($c) => $user->refresh()->{$c}, self::COLUMNS))));
    }

    public function test_the_message_names_the_services_involved(): void
    {
        $user = User::factory()->create();
        $field = $this->field($user);
        $user->forceFill(['telegram_user_id_definition_id' => $field])->save();

        $this->saveField($user, 'steam', $field)->assertSessionHasErrors(['steam_user_id_definition_id' => 'The Telegram and Steam user ID fields must be different fields: one field holds one kind of ID.']);
    }

    public function test_choosing_the_same_field_twice_in_one_vrchat_and_discord_save_is_refused(): void
    {
        $user = User::factory()->create();
        $field = $this->field($user);

        $this->actingAs($user)->patch(route('settings.vrcx.update'), ['vrchat_user_id_definition_id' => $field, 'discord_user_id_definition_id' => $field])
            ->assertSessionHasErrors('vrchat_user_id_definition_id');

        $this->assertNull($user->refresh()->vrchat_user_id_definition_id);
        $this->assertNull($user->discord_user_id_definition_id);
    }

    public function test_an_old_conflict_does_not_block_saving_something_else_nor_unselecting(): void
    {
        $user = User::factory()->create();
        $field = $this->field($user);
        // From before the check existed: Telegram and Steam already share a field.
        $user->forceFill(['telegram_user_id_definition_id' => $field, 'steam_user_id_definition_id' => $field])->save();

        $this->saveField($user, 'vrchat', $this->field($user))->assertSessionHasNoErrors();
        $this->saveField($user, 'steam', null)->assertSessionHasNoErrors();
        $this->assertNull($user->refresh()->steam_user_id_definition_id);
    }

    public function test_saving_the_field_a_service_already_has_is_not_a_conflict_with_itself(): void
    {
        $user = User::factory()->create();
        $field = $this->field($user);
        $user->forceFill(['steam_user_id_definition_id' => $field])->save();

        $this->saveField($user, 'steam', $field)->assertSessionHasNoErrors();
    }
}
