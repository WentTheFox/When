<?php

namespace App\Support;

use App\Models\ConnectionAttributeDefinition;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Registry of site features that are bound to one of the owner's custom
 * attribute fields (e.g. "which field supplies a share link's highlight
 * tokens"). A field a feature depends on must not be deleted out from under
 * it, and every deletion path asks this class, so a feature only has to be
 * registered here to be protected.
 *
 * Adding a feature that points at a field? Add its column to BINDINGS.
 * FieldFeaturesTest fails if any table gains a foreign key to
 * connection_attribute_definitions that is neither listed here nor explicitly
 * allowed there, and it exercises every entry's protection automatically.
 */
final class FieldFeatures
{
    /**
     * `table`.`column` holds the bound field's id. `user_column` is the column
     * on that table that identifies the owning user. `types` are the field types the feature can use: validation of
     * the binding and the field-migration check (see bindingsBrokenBy) both read it, so it lives only here. `label` is shown to the
     * owner (it must not be derived from the field itself: field names are E2EE). `pivot` marks a table with one row
     * per bound field: releasing deletes the row instead of nulling the column.
     *
     * @var array<string, array{table: string, column: string, types: list<string>, user_column: string, label: string, pivot?: bool}>
     */
    public const BINDINGS = [
        'highlight_tokens' => [
            'table' => 'users',
            'column' => 'highlight_identifier_definition_id',
            'types' => ['identifier_list'],
            'user_column' => 'id',
            'label' => 'Highlight tokens',
        ],
        'bypass_dnd' => [
            'table' => 'users',
            'column' => 'bypass_dnd_definition_id',
            'types' => ['boolean'],
            'user_column' => 'id',
            'label' => 'Bypass DND',
        ],
        'alternative_names' => [
            'table' => 'users',
            'column' => 'alternative_names_definition_id',
            'types' => ['identifier_list', 'list', 'textarea'],
            'user_column' => 'id',
            'label' => 'Alternative names',
        ],
        // The introducer field a source's "introduced to by" connections are written to and read from.
        'primary_introducer' => [
            'table' => 'users',
            'column' => 'primary_introducer_definition_id',
            'types' => ['introducer'],
            'user_column' => 'id',
            'label' => 'Primary introducer',
        ],
        'vrchat_user_id' => [
            'table' => 'users',
            'column' => 'vrchat_user_id_definition_id',
            'types' => ['identifier', 'identifier_list'],
            'user_column' => 'id',
            'label' => 'VRChat user ID',
        ],
        'discord_user_id' => [
            'table' => 'users',
            'column' => 'discord_user_id_definition_id',
            'types' => ['identifier', 'identifier_list'],
            'user_column' => 'id',
            'label' => 'Discord user ID',
        ],
        'telegram_user_id' => [
            'table' => 'users',
            'column' => 'telegram_user_id_definition_id',
            'types' => ['identifier', 'identifier_list'],
            'user_column' => 'id',
            'label' => 'Telegram user ID',
        ],
        'steam_user_id' => [
            'table' => 'users',
            'column' => 'steam_user_id_definition_id',
            'types' => ['identifier', 'identifier_list'],
            'user_column' => 'id',
            'label' => 'Steam user ID',
        ],
        // The field whose icon rules colour a connection's circle on the map; any type can have icon rules.
        'map_color' => [
            'table' => 'users',
            'column' => 'map_color_definition_id',
            'types' => ConnectionAttributeDefinition::TYPES,
            'user_column' => 'id',
            'label' => 'Map color',
        ],
        // Several fields may feed the widget, so these are rows of a pivot table, not one column on users.
        'network_graph' => [
            'table' => 'connection_graph_fields',
            'column' => 'definition_id',
            'types' => ['relationship', 'connection', 'source'],
            'user_column' => 'user_id',
            'label' => 'Network graph',
            'pivot' => true,
        ],
        // Any field can have icon rules, so any type can be shown around a connection on the map.
        'map_icons' => [
            'table' => 'connection_map_icon_fields',
            'column' => 'definition_id',
            'types' => ConnectionAttributeDefinition::TYPES,
            'user_column' => 'user_id',
            'label' => 'Map icons',
            'pivot' => true,
        ],
    ];

    /**
     * Every field of this user that a feature currently depends on.
     *
     * @return array<string, list<string>> field id => labels of the features using it
     */
    public static function forUser(User $user): array
    {
        $map = [];

        foreach (self::BINDINGS as $binding) {
            $ids = DB::table($binding['table'])
                ->where($binding['user_column'], $user->getKey())
                ->whereNotNull($binding['column'])
                ->pluck($binding['column']);

            foreach ($ids as $id) {
                $map[$id][] = $binding['label'];
            }
        }

        return $map;
    }

    /**
     * The fields that hold an account id from a synced service: one field holds one kind of id, so no two of these
     * columns may point at the same field. column on users => the name shown in the error.
     */
    public const ID_FIELD_COLUMNS = [
        'vrchat_user_id_definition_id' => 'VRChat',
        'discord_user_id_definition_id' => 'Discord',
        'telegram_user_id_definition_id' => 'Telegram',
        'steam_user_id_definition_id' => 'Steam',
    ];

    /**
     * Refuses a save that would make two of the account-id fields (ID_FIELD_COLUMNS) the same field. `$changes` is
     * what the request sets (column => field id or null); everything else is read from the user, so the check sees the
     * result of the save. A conflict that does not involve a column being changed is left alone: it was already there
     * and must not block an unrelated save.
     *
     * @param  array<string, string|null>  $changes
     *
     * @throws ValidationException keyed by the first changed column in the conflict
     */
    public static function assertDistinctIdFields(User $user, array $changes): void
    {
        $effective = [];

        foreach (array_keys(self::ID_FIELD_COLUMNS) as $column) {
            $effective[$column] = array_key_exists($column, $changes) ? $changes[$column] : $user->{$column};
        }

        foreach (array_keys(self::ID_FIELD_COLUMNS) as $column) {
            $id = $effective[$column];

            if ($id === null || ! array_key_exists($column, $changes)) {
                continue;
            }

            $sharing = array_keys(array_filter($effective, fn ($other) => $other === $id));

            if (count($sharing) > 1) {
                $names = array_map(fn (string $c) => self::ID_FIELD_COLUMNS[$c], $sharing);
                $last = array_pop($names);

                throw ValidationException::withMessages([
                    $column => 'The '.implode(', ', $names).' and '.$last.' user ID fields must be different fields: one field holds one kind of ID.',
                ]);
            }
        }
    }

    /** @return list<string> Empty when nothing depends on the field, i.e. it may be deleted. */
    public static function labelsFor(User $user, string $definitionId): array
    {
        return self::forUser($user)[$definitionId] ?? [];
    }

    /**
     * The bindings of this field that its becoming `$newType` would invalidate.
     *
     * @return array<string, string> binding key => label
     */
    public static function bindingsBrokenBy(User $user, string $definitionId, string $newType): array
    {
        $broken = [];

        foreach (self::BINDINGS as $key => $binding) {
            $bound = DB::table($binding['table'])
                ->where($binding['user_column'], $user->getKey())
                ->where($binding['column'], $definitionId)
                ->exists();

            if ($bound && ! in_array($newType, $binding['types'], true)) {
                $broken[$key] = $binding['label'];
            }
        }

        return $broken;
    }

    /**
     * Unbinds the field from the given bindings.
     *
     * @param  list<string>  $keys  keys from bindingsBrokenBy
     */
    public static function release(User $user, string $definitionId, array $keys): void
    {
        foreach ($keys as $key) {
            $binding = self::BINDINGS[$key];
            $query = DB::table($binding['table'])
                ->where($binding['user_column'], $user->getKey())
                ->where($binding['column'], $definitionId);

            ($binding['pivot'] ?? false) ? $query->delete() : $query->update([$binding['column'] => null]);
        }
    }
}
