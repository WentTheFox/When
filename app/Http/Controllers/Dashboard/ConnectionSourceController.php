<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\ConnectionAttributeValue;
use App\Models\User;
use App\Support\ColorSwatchKey;
use App\Support\SortOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * name_ciphertext, icon_ciphertext and previous_names_ciphertext are client-vault E2EE (§0.1) — see ConnectionController's doc comment.
 * color_key is a plaintext palette key, like the category's; both icon and color are overrides of the category's.
 */
class ConnectionSourceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        // category_id's exists check is scoped to this user's own
        // categories — a bare exists:connection_source_categories,id only
        // proves the id exists *somewhere*, not that it's this owner's,
        // which would otherwise let one user attach their own source to
        // another user's category (see ConnectionsIsolationTest).
        $data = $request->validate([
            'id' => ['required', 'uuid', 'unique:connection_sources,id'],
            'category_id' => ['nullable', 'uuid', Rule::exists('connection_source_categories', 'id')->where('user_id', $request->user()->id)],
            'name_ciphertext' => ['required', 'string'],
            'icon_ciphertext' => ['nullable', 'string'],
            // One padded newline-separated list, E2EE under the source's key; null clears it.
            'previous_names_ciphertext' => ['nullable', 'string'],
            // Null: use the category's color.
            'color_key' => ['nullable', Rule::enum(ColorSwatchKey::class)],
        ]);

        $source = $request->user()->connectionSources()->create($data + ['sort_order' => SortOrder::next($request->user()->connectionSources())]);

        return response()->json(['id' => $source->id], 201);
    }

    public function update(Request $request, string $source): JsonResponse
    {
        $userId = $request->user()->id;
        $data = $request->validate([
            'category_id' => ['nullable', 'uuid', Rule::exists('connection_source_categories', 'id')->where('user_id', $request->user()->id)],
            'name_ciphertext' => ['required', 'string'],
            'icon_ciphertext' => ['nullable', 'string'],
            // One padded newline-separated list, E2EE under the source's key; null clears it.
            'previous_names_ciphertext' => ['nullable', 'string'],
            // Null: use the category's color.
            'color_key' => ['nullable', Rule::enum(ColorSwatchKey::class)],
            // Who introduced this source: each entry is one connection's value in the primary introducer field (E2EE under
            // that connection's own key, null removes it). base_ciphertext is the value as the browser last saw it.
            'mirror_values' => ['nullable', 'array', 'max:500'],
            'mirror_values.*.connection_id' => ['required', 'uuid', Rule::exists('connections', 'id')->where('user_id', $userId)],
            'mirror_values.*.attribute_definition_id' => ['required', 'uuid', Rule::exists('connection_attribute_definitions', 'id')->where('user_id', $userId)],
            'mirror_values.*.value_ciphertext' => ['present', 'nullable', 'string'],
            'mirror_values.*.base_ciphertext' => ['present', 'nullable', 'string'],
        ]);

        $record = $request->user()->connectionSources()->where('id', $source)->firstOrFail();

        DB::transaction(function () use ($record, $data, $request) {
            $record->update(Arr::except($data, ['mirror_values']));
            $this->applyIntroducerValues($request->user(), $data['mirror_values'] ?? []);
        });

        return response()->json(['status' => 'ok']);
    }

    /**
     * Writes the introducer-field values the browser rewrote (it lists or drops this source). Everything is E2EE, so
     * the server only checks ownership, that the field really is an introducer field, and that nobody changed the
     * value since the browser read it (409 and the whole save rolls back, the browser reloads and retries).
     *
     * @param  array<int, array<string, mixed>>  $mirrors
     */
    private function applyIntroducerValues(User $user, array $mirrors): void
    {
        $types = $user->connectionAttributeDefinitions()->whereIn('id', array_column($mirrors, 'attribute_definition_id'))->pluck('type', 'id');

        foreach ($mirrors as $i => $mirror) {
            if (($types[$mirror['attribute_definition_id']] ?? null) !== 'introducer') {
                throw ValidationException::withMessages(["mirror_values.$i.attribute_definition_id" => 'Only an introducer field can be written here.']);
            }

            $row = ConnectionAttributeValue::where('connection_id', $mirror['connection_id'])
                ->where('attribute_definition_id', $mirror['attribute_definition_id'])
                ->lockForUpdate()
                ->first();

            if (($row?->value_ciphertext) !== $mirror['base_ciphertext']) {
                abort(409, 'A connection changed since it was loaded.');
            }

            if ($mirror['value_ciphertext'] === null) {
                $row?->delete();

                continue;
            }

            ConnectionAttributeValue::updateOrCreate(
                ['connection_id' => $mirror['connection_id'], 'attribute_definition_id' => $mirror['attribute_definition_id']],
                ['value_ciphertext' => $mirror['value_ciphertext'], 'identifier_value' => null, 'identifier_list_value' => null, 'boolean_value' => null],
            );
        }
    }

    public function destroy(Request $request, string $source): JsonResponse
    {
        // forceDelete(), not delete() — see ActivityLocalizationController::destroy's
        // comment: SoftDeletes on this model exists only for account-wide
        // deletion, not this single-record user action.
        $request->user()->connectionSources()->where('id', $source)->firstOrFail()->forceDelete();

        return response()->json(['status' => 'ok']);
    }
}
