<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\ConnectionAttributeDefinition;
use App\Models\ConnectionAttributeValue;
use App\Models\ShareLink;
use App\Services\Calendar\HighlightWordsResolver;
use App\Services\ConnectionIdentity;
use App\Services\Discord\DiscordSyncService;
use App\Services\Steam\SteamException;
use App\Services\Steam\SteamSyncService;
use App\Services\Telegram\TelegramSyncService;
use App\Services\Vrcx\VrcxSyncService;
use App\Support\FieldFeatures;
use App\Support\FieldMigrations;
use App\Support\ListMerge;
use App\Support\SortOrder;
use App\Support\SteamUserId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Full Connections CRM CRUD (Stage 7, §0.1). Every field this controller
 * touches that's suffixed _ciphertext is client-vault E2EE end to end —
 * the client encrypts before sending and decrypts after fetching; this
 * controller only ever moves ciphertext blobs it cannot open. See
 * vault.ts's createRecordKey for how the client derives each record's key
 * before calling store().
 *
 * The one exception is attribute values of an 'identifier'-type definition:
 * those are §0.2-tier — sent as plaintext identifier_value and encrypted at
 * rest with APP_KEY (ConnectionAttributeValue's 'encrypted' cast), so the
 * server can use them for external-service matching. 'identifier_list' is the
 * same idea with an array (identifier_list_value, APP_KEY-encrypted JSON); the
 * one the owner selects in Settings supplies share-link highlight tokens. 'language' and
 * 'timezone' are stored the same way (a plaintext list), so the server can use them too.
 */
class ConnectionController extends Controller
{
    public function __construct(private readonly VrcxSyncService $vrcx, private readonly DiscordSyncService $discord, private readonly TelegramSyncService $telegram, private readonly SteamSyncService $steam, private readonly ConnectionIdentity $identities) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Dashboard/Connections', [
            'connections' => $user->connections()->with(['attributeValues', 'sources', 'shareLink'])->ordered()->get([
                'id', 'name_ciphertext', 'notes_ciphertext', 'archived', 'created_at', 'preferred_identity',
            ])->map(fn (Connection $c) => $this->serialize($c)),
            'sources' => $user->connectionSources()->ordered()->get(['id', 'category_id', 'name_ciphertext', 'icon_ciphertext', 'previous_names_ciphertext', 'color_key']),
            'categories' => $user->connectionSourceCategories()->ordered()->get(['id', 'name_ciphertext', 'color_key', 'icon_ciphertext']),
            // staged_label: a name the server gave a field it created itself, until the browser has encrypted it (VisitorFieldsBackfill).
            'attributeDefinitions' => $user->connectionAttributeDefinitions()->ordered()->get(['id', 'label_ciphertext', 'staged_label', 'type', 'options_ciphertext', 'icon_rules_ciphertext']),
            // Fields that site features depend on (field id => feature labels): those can't be deleted.
            'fieldFeatures' => (object) FieldFeatures::forUser($user),
            // Which field types each feature (by label) can use, and every type change a field may go through (the Migrate field section).
            'fieldFeatureTypes' => collect(FieldFeatures::BINDINGS)->mapWithKeys(fn ($b) => [$b['label'] => $b['types']]),
            'fieldMigrations' => FieldMigrations::all(),
            // The old plaintext "knows" edges, only until the browser has moved them into a relationship field.
            'legacyEdges' => $user->relationships_migrated_at === null
                ? $user->connectionEdges()->get(['id', 'from_connection_id', 'to_connection_id'])
                : [],
            'relationshipsFieldId' => $user->relationships_field_definition_id,
            // §0.2 tier (server-readable): cached VRChat names/pictures and time together.
            'vrchat' => $this->vrcx->summary($user),
            'discord' => $this->discord->summary($user),
            'telegram' => $this->telegram->summary($user),
            'steam' => $this->steam->summary($user),
            // The multi-line custom field that holds what used to be the built-in notes; null until there is one.
            'notesFieldId' => $user->notes_field_definition_id,
            // The custom field listing a connection's other names; the connection search matches on it too.
            'alternativeNamesFieldId' => $user->alternative_names_definition_id,
            // The relationship field (a Settings choice) where a connection lists whoever introduced it, automatically.
            // The introducer field a source's "introduced to by" connections live in.
            'primaryIntroducerFieldId' => $user->primary_introducer_definition_id,
            // The fields whose icon-rule icons are drawn around a connection on the map (a Settings choice).
            // The field whose icon rules colour a connection's circle on the map (a Settings choice), or null.
            'mapColorFieldId' => $user->map_color_definition_id,
            'mapIconFieldIds' => $user->mapIconFields()->pluck('connection_attribute_definitions.id'),
        ]);
    }

    /**
     * Notes are an ordinary multi-line custom field now, not a built-in. The browser calls this to
     *  - create that field (once per owner; the first call says how: its id, its encrypted label and a
     *    default icon rule, all built client-side because only the browser can encrypt them),
     *  - move every connection's old note into it, and
     *  - save new values for it (merged notes, VRChat notes carried over) while clearing the old note.
     *
     * The old note and a field value are encrypted with the same key (the connection's own), so moving one
     * is just moving the ciphertext; the server never reads either. Where a connection already has a value
     * in the field the two cannot be merged here, so its id comes back as a conflict and the browser merges
     * them and calls again with `values`. Safe to call repeatedly, and from two tabs at once.
     */
    public function notesField(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'id' => ['nullable', 'uuid'],
            'label_ciphertext' => ['nullable', 'string'],
            'icon_rules_ciphertext' => ['nullable', 'string'],
            'values' => ['nullable', 'array', 'max:500'],
            'values.*.connection_id' => ['required', 'uuid', Rule::exists('connections', 'id')->where('user_id', $user->id)],
            'values.*.value_ciphertext' => ['required', 'string'],
        ]);

        [$definition, $created, $changed, $conflicts] = DB::transaction(function () use ($user, $data) {
            // The same row lock the other field-binding writes take: two tabs can't both create the field.
            $owner = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $definition = $owner->notes_field_definition_id === null
                ? null
                : ConnectionAttributeDefinition::where('user_id', $owner->id)->where('id', $owner->notes_field_definition_id)->first();
            $created = false;

            if ($definition === null) {
                if (empty($data['id']) || empty($data['label_ciphertext'])) {
                    throw ValidationException::withMessages(['id' => 'There is no Notes field yet; say how to create it (id and label_ciphertext).']);
                }

                if (ConnectionAttributeDefinition::withTrashed()->where('id', $data['id'])->exists()) {
                    throw ValidationException::withMessages(['id' => 'That id is already taken.']);
                }

                $definition = $owner->connectionAttributeDefinitions()->create([
                    'id' => $data['id'],
                    'label_ciphertext' => $data['label_ciphertext'],
                    'type' => 'textarea',
                    'icon_rules_ciphertext' => $data['icon_rules_ciphertext'] ?? null,
                    'sort_order' => SortOrder::next($owner->connectionAttributeDefinitions()),
                ]);
                $owner->forceFill(['notes_field_definition_id' => $definition->id])->save();
                $created = true;
            }

            $changed = [];
            $conflicts = [];
            // Keyed by connection, so a repeated id is saved once (the last one wins).
            $given = [];
            foreach ($data['values'] ?? [] as $item) {
                $given[$item['connection_id']] = $item;
            }

            // Values the browser merged itself: they replace whatever is there and retire the old note.
            foreach ($given as $connectionId => $item) {
                ConnectionAttributeValue::updateOrCreate(
                    ['connection_id' => $connectionId, 'attribute_definition_id' => $definition->id],
                    ['value_ciphertext' => $item['value_ciphertext'], 'identifier_value' => null, 'identifier_list_value' => null, 'boolean_value' => null],
                );
                $owner->connections()->where('id', $connectionId)->update(['notes_ciphertext' => null]);
                $changed[] = $connectionId;
            }

            // Every other old note moves as it is, unless the connection already has a value in the field.
            $owner->connections()->whereNotNull('notes_ciphertext')->whereNotIn('id', array_keys($given))->lockForUpdate()->get()
                ->each(function (Connection $connection) use ($definition, &$changed, &$conflicts) {
                    $taken = ConnectionAttributeValue::where('connection_id', $connection->id)
                        ->where('attribute_definition_id', $definition->id)
                        ->whereNotNull('value_ciphertext')
                        ->exists();

                    if ($taken) {
                        $conflicts[] = $connection->id;

                        return;
                    }

                    ConnectionAttributeValue::updateOrCreate(
                        ['connection_id' => $connection->id, 'attribute_definition_id' => $definition->id],
                        ['value_ciphertext' => $connection->notes_ciphertext, 'identifier_value' => null, 'identifier_list_value' => null, 'boolean_value' => null],
                    );
                    $connection->forceFill(['notes_ciphertext' => null])->save();
                    $changed[] = $connection->id;
                });

            return [$definition, $created, $changed, $conflicts];
        });

        return response()->json([
            'definition' => $definition->only(['id', 'label_ciphertext', 'type', 'options_ciphertext', 'icon_rules_ciphertext']),
            'created' => $created,
            'connections' => $user->connections()->with(['attributeValues', 'sources', 'shareLink'])->whereIn('id', $changed)->get()
                ->map(fn (Connection $c) => $this->serialize($c))->values(),
            'conflicts' => $conflicts,
        ]);
    }

    /**
     * The old plaintext "knows" edges become a relationship custom field. Like notesField(), the browser calls this
     * to create the field (first call: id, label_ciphertext and optional icon_rules_ciphertext, built client-side),
     * to write each connection's merged list of related ids (E2EE, the server never reads it), and finally with
     * `finish` to retire the edges. A value whose base_ciphertext no longer matches comes back in `conflicts`
     * (connection id => the current ciphertext) and is not written; the browser merges again and re-sends.
     * Safe to call repeatedly, and from two tabs at once.
     */
    public function relationshipsField(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'id' => ['nullable', 'uuid'],
            'label_ciphertext' => ['nullable', 'string'],
            'icon_rules_ciphertext' => ['nullable', 'string'],
            'values' => ['nullable', 'array', 'max:500'],
            'values.*.connection_id' => ['required', 'uuid', Rule::exists('connections', 'id')->where('user_id', $user->id)],
            'values.*.value_ciphertext' => ['required', 'string'],
            'values.*.base_ciphertext' => ['present', 'nullable', 'string'],
            'finish' => ['sometimes', 'boolean'],
        ]);

        [$definition, $created, $changed, $conflicts] = DB::transaction(function () use ($user, $data) {
            $owner = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $definition = $owner->relationships_field_definition_id === null
                ? null
                : ConnectionAttributeDefinition::where('user_id', $owner->id)->where('id', $owner->relationships_field_definition_id)->first();
            $created = false;

            if ($definition === null) {
                if (empty($data['id']) || empty($data['label_ciphertext'])) {
                    throw ValidationException::withMessages(['id' => 'There is no Relationships field yet; say how to create it (id and label_ciphertext).']);
                }

                if (ConnectionAttributeDefinition::withTrashed()->where('id', $data['id'])->exists()) {
                    throw ValidationException::withMessages(['id' => 'That id is already taken.']);
                }

                $definition = $owner->connectionAttributeDefinitions()->create([
                    'id' => $data['id'],
                    'label_ciphertext' => $data['label_ciphertext'],
                    'type' => 'relationship',
                    'icon_rules_ciphertext' => $data['icon_rules_ciphertext'] ?? null,
                    'sort_order' => SortOrder::next($owner->connectionAttributeDefinitions()),
                ]);
                $owner->forceFill(['relationships_field_definition_id' => $definition->id])->save();
                // The network graph drew these edges before, so the new field feeds it from the start.
                $owner->graphFields()->syncWithoutDetaching([$definition->id]);
                $created = true;
            }

            $changed = [];
            $conflicts = [];

            foreach ($data['values'] ?? [] as $item) {
                $row = ConnectionAttributeValue::where('connection_id', $item['connection_id'])
                    ->where('attribute_definition_id', $definition->id)
                    ->lockForUpdate()
                    ->first();

                if (($row?->value_ciphertext) !== $item['base_ciphertext']) {
                    $conflicts[$item['connection_id']] = $row?->value_ciphertext;

                    continue;
                }

                ConnectionAttributeValue::updateOrCreate(
                    ['connection_id' => $item['connection_id'], 'attribute_definition_id' => $definition->id],
                    ['value_ciphertext' => $item['value_ciphertext'], 'identifier_value' => null, 'identifier_list_value' => null, 'boolean_value' => null],
                );
                $changed[] = $item['connection_id'];
            }

            if (($data['finish'] ?? false) && $conflicts === []) {
                $owner->connectionEdges()->delete();
                $owner->forceFill(['relationships_migrated_at' => now()])->save();
            }

            return [$definition, $created, $changed, $conflicts];
        });

        return response()->json([
            'definition' => $definition->only(['id', 'label_ciphertext', 'type', 'options_ciphertext', 'icon_rules_ciphertext']),
            'created' => $created,
            'connections' => $user->connections()->with(['attributeValues', 'sources', 'shareLink'])->whereIn('id', $changed)->get()
                ->map(fn (Connection $c) => $this->serialize($c))->values(),
            'conflicts' => (object) $conflicts,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateConnection($request, requireId: true);
        $data['attribute_values'] = $this->resolveSteamIds($request, $data['attribute_values'] ?? null, null);

        $connection = DB::transaction(function () use ($request, $data) {
            $connection = $request->user()->connections()->create([
                'sort_order' => SortOrder::next($request->user()->connections()),
                'id' => $data['id'],
                'name_ciphertext' => $data['name_ciphertext'],
                'notes_ciphertext' => $data['notes_ciphertext'] ?? null,
                'archived' => $data['archived'] ?? false,
            ]);

            if (array_key_exists('source_ids', $data)) {
                $connection->sources()->sync($data['source_ids']);
            }

            $this->syncAttributeValues($connection, $data['attribute_values'] ?? null);
            $this->applyMirrorValues($connection, $data['mirror_values'] ?? []);

            return $connection;
        });

        // A VRChat id entered on this save is looked up now, outside the transaction (it waits on VRCX). The VRCX server and
        // key are sealed in the browser, so this needs the key the save carries.
        $this->vrcx->syncConnection($request->user(), $connection, $this->vrcxCredentialKey($request));
        $discordProfiles = $this->discord->syncConnection($request->user(), $connection);

        $connection->refresh();

        return response()->json($this->serialize($connection) + [
            'vrchat_profiles' => $this->vrcx->profilesFor($connection->id),
            'discord_profiles' => $discordProfiles,
            'telegram_profiles' => $this->telegram->profilesFor($request->user(), $connection->id),
            'steam_profiles' => $this->steam->profilesFor($request->user(), $connection->id),
        ], 201);
    }

    public function update(Request $request, string $connection): JsonResponse
    {
        $connection = $this->findOwned($request, $connection);
        $data = $this->validateConnection($request, requireId: false);

        if (array_key_exists('attribute_values', $data)) {
            $data['attribute_values'] = $this->resolveSteamIds($request, $data['attribute_values'], $connection);
        }

        $highlightBefore = $this->highlightSnapshot($request, $connection);

        DB::transaction(function () use ($connection, $data) {
            $connection->fill(array_filter([
                'name_ciphertext' => $data['name_ciphertext'] ?? null,
                'notes_ciphertext' => $data['notes_ciphertext'] ?? null,
                'archived' => $data['archived'] ?? null,
            ], fn ($value) => $value !== null))->save();

            if (array_key_exists('source_ids', $data)) {
                $connection->sources()->sync($data['source_ids']);
            }

            if (array_key_exists('attribute_values', $data)) {
                $this->syncAttributeValues($connection, $data['attribute_values']);
            }

            $this->applyMirrorValues($connection, $data['mirror_values'] ?? []);
        });

        if (array_key_exists('attribute_values', $data)) {
            $this->vrcx->syncConnection($request->user(), $connection, $this->vrcxCredentialKey($request));
        }

        // VRCX may have just filled the Discord field, so this runs after it.
        $discordProfiles = $this->discord->syncConnection($request->user(), $connection);

        $connection->refresh();
        $this->invalidateIfHighlightsChanged($request, $connection, $highlightBefore);

        return response()->json($this->serialize($connection) + [
            'vrchat_profiles' => $this->vrcx->profilesFor($connection->id),
            'discord_profiles' => $discordProfiles,
            'telegram_profiles' => $this->telegram->profilesFor($request->user(), $connection->id),
            'steam_profiles' => $this->steam->profilesFor($request->user(), $connection->id),
        ]);
    }

    /**
     * What this connection currently contributes to share-link highlighting:
     * its own link's id plus its list under the owner's chosen field.
     * Null when no field is chosen (the legacy words are unaffected by
     * connection edits, so there's nothing to track).
     *
     * @return array{share_link_id: ?string, words: ?list<string>, bypass_dnd: ?bool}|null
     */
    private function highlightSnapshot(Request $request, Connection $connection): ?array
    {
        $user = $request->user();
        $wordsId = $user->highlight_identifier_definition_id;
        $bypassId = $user->bypass_dnd_definition_id;

        if ($wordsId === null && $bypassId === null) {
            return null;
        }

        $rows = ConnectionAttributeValue::where('connection_id', $connection->id)
            ->whereIn('attribute_definition_id', array_filter([$wordsId, $bypassId]))
            ->get()
            ->keyBy('attribute_definition_id');

        return [
            'share_link_id' => $connection->shareLink?->id,
            'words' => $wordsId === null || ! $rows->has($wordsId)
                ? null
                : HighlightWordsResolver::normalize($rows[$wordsId]->identifier_list_value),
            'bypass_dnd' => $bypassId === null || ! $rows->has($bypassId) ? null : $rows[$bypassId]->boolean_value,
        ];
    }

    /**
     * Computed share-link results embed the words and the bypass-DND flag, so drop the cached result of every link whose inputs just changed
     *
     * @param  array{share_link_id: ?string, words: ?list<string>, bypass_dnd: ?bool}|null  $before
     */
    private function invalidateIfHighlightsChanged(Request $request, Connection $connection, ?array $before): void
    {
        $after = $this->highlightSnapshot($request, $connection);

        if ($before === null || $after === null || $before === $after) {
            return;
        }

        HighlightWordsResolver::invalidateCaches([$after['share_link_id']]);
    }

    /**
     * Every create/update returns the full row (not just {status: ok}) so
     * the Vue page can splice it straight into its reactive list without a
     * full reload — see ConnectionCard.vue's props.
     *
     * @return array<string, mixed>
     */
    private function serialize(Connection $connection): array
    {
        return [
            'id' => $connection->id,
            'source_ids' => $connection->sources->pluck('id'),
            'name_ciphertext' => $connection->name_ciphertext,
            'notes_ciphertext' => $connection->notes_ciphertext,
            'share_link' => $this->serializeShareLink($connection->shareLink),
            // Which linked account stands for it (see ConnectionIdentity): 'discord:<id>' etc., 'none', or null for automatic.
            'preferred_identity' => $connection->preferred_identity,
            'archived' => $connection->archived,
            // When it was added: the page lists connections that still need sorting out newest first (see connectionTriage.ts).
            'created_at' => $connection->created_at?->toIso8601String(),
            // identifier_value is the server-decrypted (§0.2) field; see ConnectionAttributeValue.
            'attribute_values' => $connection->attributeValues()->get(['attribute_definition_id', 'value_ciphertext', 'identifier_value', 'identifier_list_value', 'boolean_value']),
        ];
    }

    /** @return array{id: string, highlight_token: ?string, last_visited_at: ?string}|null */
    private function serializeShareLink(?ShareLink $shareLink): ?array
    {
        return $shareLink === null ? null : [
            'id' => $shareLink->id,
            'highlight_token' => $shareLink->highlight_token,
            'last_visited_at' => $shareLink->last_visited_at?->toIso8601String(),
        ];
    }

    /**
     * Picks which linked Discord/VRChat/Telegram account stands for the connection: its picture in
     * the lists and its name and picture on the free page ('none' shows nobody, null is automatic).
     */
    public function updateIdentity(Request $request, string $connection): JsonResponse
    {
        $connection = $this->findOwned($request, $connection);
        $choice = $request->validate(['identity' => ['nullable', 'string', 'max:200']])['identity'] ?? null;

        if ($choice !== null && ! $this->identities->isValidChoice($connection, $choice)) {
            return response()->json(['message' => 'That account is not linked to this connection.'], 422);
        }

        $connection->update(['preferred_identity' => $choice]);

        return response()->json(['preferred_identity' => $connection->preferred_identity]);
    }

    public function destroy(Request $request, string $connection): JsonResponse
    {
        // forceDelete(), not delete() — see ActivityLocalizationController::destroy's
        // comment: SoftDeletes on this model exists only for account-wide
        // deletion, not this single-record user action. Also matters here
        // specifically: connection_attribute_values/connection_source_links'
        // cascadeOnDelete() FKs only fire on a real DELETE.
        $connection = $this->findOwned($request, $connection);
        // The share link (share_links.connection_id, cascadeOnDelete) goes with it.
        $connection->forceDelete();

        return response()->json(['status' => 'ok']);
    }

    /** The key that opens the owner's sealed VRCX address and key, when this save carries one (never stored or logged). */
    private function vrcxCredentialKey(Request $request): ?string
    {
        $key = $request->input('vrcx_credential_key');

        return is_string($key) && strlen($key) === 44 ? $key : null;
    }

    /**
     * source_ids/attribute_definition_id both scope their
     * `exists` check to the requesting user's own rows — an unscoped
     * `exists:table,id` only proves the id exists *somewhere*, not that it
     * belongs to this owner, which would otherwise let one user attach
     * their own connection to another user's source or
     * attribute definition (a real cross-user IDOR, not just a missing
     * test — see ConnectionsIsolationTest).
     *
     * @return array<string, mixed>
     */
    private function validateConnection(Request $request, bool $requireId): array
    {
        $userId = $request->user()->id;

        $data = $request->validate([
            'id' => $requireId ? ['required', 'uuid', 'unique:connections,id'] : ['sometimes'],
            'source_ids' => ['nullable', 'array'],
            'source_ids.*' => ['uuid', Rule::exists('connection_sources', 'id')->where('user_id', $userId)],
            'name_ciphertext' => $requireId ? ['required', 'string'] : ['sometimes', 'string'],
            'notes_ciphertext' => ['nullable', 'string'],
            'archived' => ['nullable', 'boolean'],
            'attribute_values' => ['nullable', 'array'],
            'attribute_values.*.attribute_definition_id' => ['required', 'uuid', Rule::exists('connection_attribute_definitions', 'id')->where('user_id', $userId)],
            'attribute_values.*.value_ciphertext' => ['nullable', 'string'],
            'attribute_values.*.identifier_value' => ['nullable', 'string', 'max:1000'],
            'attribute_values.*.boolean_value' => ['nullable', 'boolean'],
            'attribute_values.*.identifier_list_value' => ['nullable', 'array', 'max:500'],
            'attribute_values.*.identifier_list_value.*' => ['nullable', 'string', 'max:1000'],
            // What the client's copy of that list looked like when it loaded; see ListMerge. Optional: without it the list is replaced.
            'attribute_values.*.identifier_list_base' => ['nullable', 'array', 'max:500'],
            'attribute_values.*.identifier_list_base.*' => ['nullable', 'string', 'max:1000'],
            // Relationships are mirrored: the other connection's side of a relationship field, written in the same save.
            // base_ciphertext is that value as the client last saw it (null = none); a mismatch means someone else changed it.
            'mirror_values' => ['nullable', 'array', 'max:500'],
            'mirror_values.*.connection_id' => ['required', 'uuid', Rule::exists('connections', 'id')->where('user_id', $userId)],
            'mirror_values.*.attribute_definition_id' => ['required', 'uuid', Rule::exists('connection_attribute_definitions', 'id')->where('user_id', $userId)],
            'mirror_values.*.value_ciphertext' => ['present', 'nullable', 'string'],
            'mirror_values.*.base_ciphertext' => ['present', 'nullable', 'string'],
        ]);

        $this->assertValueShapesMatchDefinitions($data['attribute_values'] ?? [], $userId);

        return $data;
    }

    /**
     * Each definition type takes exactly one value column: 'identifier' →
     * identifier_value (plaintext string, §0.2), 'identifier_list' →
     * identifier_list_value (plaintext array, §0.2; so do 'language' and 'timezone'), 'boolean' →
     * boolean_value (§0.2, APP_KEY-encrypted yes/no), everything else →
     * value_ciphertext (E2EE, §0.1). Never two, never the wrong one, so a
     * client bug can't leak E2EE-intended data into a server-readable column
     * or vice versa.
     *
     * @param  array<int, array<string, mixed>>  $attributeValues
     */
    private function assertValueShapesMatchDefinitions(array $attributeValues, string $userId): void
    {
        if ($attributeValues === []) {
            return;
        }

        $types = ConnectionAttributeDefinition::where('user_id', $userId)
            ->whereIn('id', array_column($attributeValues, 'attribute_definition_id'))
            ->pluck('type', 'id');

        $columns = ['value_ciphertext', 'identifier_value', 'identifier_list_value', 'boolean_value'];

        foreach ($attributeValues as $i => $value) {
            $field = match ($types[$value['attribute_definition_id']] ?? null) {
                'identifier' => 'identifier_value',
                'identifier_list', 'language', 'timezone' => 'identifier_list_value',
                'boolean' => 'boolean_value',
                default => 'value_ciphertext',
            };

            $others = array_filter($columns, fn ($c) => $c !== $field && ($value[$c] ?? null) !== null);

            if (($value[$field] ?? null) === null || $others !== []) {
                throw ValidationException::withMessages(["attribute_values.$i.$field" => "Expected $field only for this attribute type."]);
            }
        }
    }

    /**
     * The other side of the relationships this save changed: each entry is one connection's value in a
     * relationship field (null removes it). Everything is E2EE, so the server only checks ownership, that
     * the field really is a relationship field, and that nobody changed the value since the browser read
     * it (409 and the whole save rolls back, the browser reloads and retries).
     *
     * @param  array<int, array<string, mixed>>  $mirrors
     */
    private function applyMirrorValues(Connection $connection, array $mirrors): void
    {
        if ($mirrors === []) {
            return;
        }

        $userId = $connection->user_id;
        $types = ConnectionAttributeDefinition::where('user_id', $userId)
            ->whereIn('id', array_column($mirrors, 'attribute_definition_id'))
            ->pluck('type', 'id');

        foreach ($mirrors as $i => $mirror) {
            if (! in_array($types[$mirror['attribute_definition_id']] ?? null, ['relationship', 'introducer'], true)) {
                throw ValidationException::withMessages(["mirror_values.$i.attribute_definition_id" => 'Only a relationship or introducer field is mirrored.']);
            }

            if ($mirror['connection_id'] === $connection->id) {
                throw ValidationException::withMessages(["mirror_values.$i.connection_id" => 'A connection is not related to itself.']);
            }

            $row = ConnectionAttributeValue::where('connection_id', $mirror['connection_id'])
                ->where('attribute_definition_id', $mirror['attribute_definition_id'])
                ->lockForUpdate()
                ->first();

            if (($row?->value_ciphertext) !== $mirror['base_ciphertext']) {
                abort(409, 'A related connection changed since it was loaded.');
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

    /**
     * Turns what was typed into the Steam ID field into SteamID64s: a profile link (steamcommunity.com/profiles/...) is
     * read as it is, and a custom profile name, bare or as a steamcommunity.com/id/... link, is asked of Steam with the
     * owner's own key (which the browser sends along, as the key is sealed with the vault). Done before the transaction,
     * so Steam is never waited on while rows are locked.
     *
     * Only what is new is touched: an entry already stored on this connection, a SteamID64, and anything that does not
     * look like a profile or a name (left as typed) never cost a lookup or block a save. A name Steam cannot resolve
     * refuses the save, on that entry, rather than storing text that would never match a friend.
     *
     * @param  array<int, array<string, mixed>>|null  $attributeValues
     * @return array<int, array<string, mixed>>|null
     */
    private function resolveSteamIds(Request $request, ?array $attributeValues, ?Connection $connection): ?array
    {
        $user = $request->user();
        $fieldId = $user->steam_user_id_definition_id;

        if ($attributeValues === null || $fieldId === null) {
            return $attributeValues;
        }

        $stored = [];

        if ($connection !== null) {
            $row = $connection->attributeValues()->where('attribute_definition_id', $fieldId)->first();
            $stored = array_values(array_filter([...($row->identifier_list_value ?? []), $row->identifier_value ?? null], 'is_string'));
        }

        $credentialKey = $request->string('credential_key')->toString() ?: null;
        $resolved = [];

        $resolve = function (string $entry, string $path) use ($user, $credentialKey, $stored, &$resolved): string {
            $typed = trim($entry);

            if ($typed === '' || SteamUserId::normalize($typed) !== null || in_array($entry, $stored, true)) {
                return $entry;
            }

            $parsed = SteamUserId::parseProfile($typed);

            if ($parsed['id'] !== null) {
                return $parsed['id'];
            }

            if ($parsed['vanity'] === null) {
                return $entry;
            }

            $vanity = $parsed['vanity'];

            if (! isset($resolved[$vanity])) {
                // A save names a handful at most; the cap keeps one request from becoming a burst of Steam calls.
                if (count($resolved) >= 10) {
                    throw ValidationException::withMessages([$path => 'Too many Steam names to look up at once: save fewer of them at a time.']);
                }

                try {
                    $resolved[$vanity] = $this->steam->resolveVanity($user, $vanity, $credentialKey);
                } catch (SteamException $e) {
                    throw ValidationException::withMessages([$path => "Could not look up the Steam name “{$vanity}”: {$e->getMessage()}"]);
                }
            }

            return $resolved[$vanity];
        };

        foreach ($attributeValues as $i => $value) {
            if (($value['attribute_definition_id'] ?? null) !== $fieldId) {
                continue;
            }

            if (isset($value['identifier_value']) && is_string($value['identifier_value'])) {
                $attributeValues[$i]['identifier_value'] = $resolve($value['identifier_value'], "attribute_values.$i.identifier_value");
            }

            if (isset($value['identifier_list_value']) && is_array($value['identifier_list_value'])) {
                $list = [];

                foreach ($value['identifier_list_value'] as $j => $entry) {
                    $list[] = is_string($entry) ? $resolve($entry, "attribute_values.$i.identifier_list_value.$j") : $entry;
                }

                // A name may have resolved to an ID the list already holds.
                $attributeValues[$i]['identifier_list_value'] = array_values(array_unique($list, SORT_REGULAR));
            }
        }

        return $attributeValues;
    }

    /** @param  array<int, array<string, mixed>>|null  $attributeValues */
    private function syncAttributeValues(Connection $connection, ?array $attributeValues): void
    {
        if ($attributeValues === null) {
            return;
        }

        $existing = $connection->attributeValues()->lockForUpdate()->get()->keyBy('attribute_definition_id');

        $connection->attributeValues()->delete();

        foreach ($attributeValues as $value) {
            $list = isset($value['identifier_list_value']) ? HighlightWordsResolver::normalize($value['identifier_list_value']) : null;

            // A list saved from a page that may be out of date is merged with what is stored now,
            // so tokens added since that page loaded (the VRChat name, a linked friend) survive.
            if ($list !== null && isset($value['identifier_list_base'])) {
                $current = HighlightWordsResolver::normalize($existing->get($value['attribute_definition_id'])?->identifier_list_value);
                $list = ListMerge::threeWay($current, HighlightWordsResolver::normalize($value['identifier_list_base']), $list);

                // Nothing left on either side: no value to keep.
                if ($list === []) {
                    continue;
                }
            }

            ConnectionAttributeValue::create([
                'connection_id' => $connection->id,
                'attribute_definition_id' => $value['attribute_definition_id'],
                'value_ciphertext' => $value['value_ciphertext'] ?? null,
                'identifier_value' => $value['identifier_value'] ?? null,
                'boolean_value' => $value['boolean_value'] ?? null,
                'identifier_list_value' => $list,
            ]);
        }
    }

    private function findOwned(Request $request, string $id): Connection
    {
        return $request->user()->connections()->where('id', $id)->firstOrFail();
    }
}
