<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VrchatFriend;
use App\Rules\SafeCalendarUrl;
use App\Services\Crypto\SealedCredential;
use App\Services\Crypto\SealedCredentialException;
use App\Services\Vrcx\VrcxClient;
use App\Services\Vrcx\VrcxException;
use App\Services\Vrcx\VrcxSyncService;
use App\Support\FieldFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The VRChat (VRCX) connection: this owner's server URL and API key, which
 * custom field holds VRChat user ids, and a manual sync. §0.2 tier — see
 * VrcxSyncService. The API key is shown back to its owner in Settings, like the
 * calendar URL (the server can decrypt it either way); it is just never exported.
 */
class VrcxController extends Controller
{
    public function __construct(private readonly VrcxSyncService $sync) {}

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'vrcx_base_url' => ['sometimes', 'nullable', 'url:http,https', 'max:500', new SafeCalendarUrl(anyPort: true)],
            // Blank keeps the stored key; it is replaced only by a new value.
            'vrcx_api_key' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Opt-in: the server URL and key sealed in the browser (§0.1) as JSON {base_url, api_key}, with the key that opens
            // them for this request. The server checks them, stores only the sealed blob, and cannot sync in the background.
            'vrcx_credentials_ciphertext' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'credential_key' => ['sometimes', 'nullable', 'string', 'size:44'],
            // Opting back out: the plain base_url / api_key in this request replace the sealed ones.
            'vrcx_unseal' => ['sometimes', 'boolean'],
            'vrcx_auto_create_friends' => ['sometimes', 'boolean'],
            // The source every connection made from a new friend is tied to; one of this owner's own, or none.
            'vrcx_friends_source_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('connection_sources', 'id')
                ->where('user_id', $request->user()->id)->whereNull('deleted_at')],
            // One of this owner's own identifier / identifier-list fields; null unselects.
            'vrchat_user_id_definition_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('connection_attribute_definitions', 'id')
                ->where('user_id', $request->user()->id)->whereIn('type', FieldFeatures::BINDINGS['vrchat_user_id']['types'])->whereNull('deleted_at')],
            // Same kind of field for Discord user ids (optional); it can't be the VRChat one, as a field holds one kind of id.
            'discord_user_id_definition_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('connection_attribute_definitions', 'id')
                ->where('user_id', $request->user()->id)->whereIn('type', FieldFeatures::BINDINGS['discord_user_id']['types'])->whereNull('deleted_at')],
        ]);

        /** @var User $user */
        $user = $request->user();
        $before = [$user->vrcx_base_url, $user->vrcx_api_key, $user->vrcx_credentials_ciphertext, $user->vrchat_user_id_definition_id, $user->discord_user_id_definition_id];

        $credentialKey = $data['credential_key'] ?? null;
        $sealedBlob = $data['vrcx_credentials_ciphertext'] ?? null;
        $wasSealed = $user->vrcx_credentials_ciphertext !== null;
        $unseal = $wasSealed && (bool) ($data['vrcx_unseal'] ?? false);
        // Sealed credentials are only ever replaced by a sealed blob (or opted out of): plain ones in the request are ignored.
        if ($wasSealed && ! $unseal) {
            unset($data['vrcx_base_url'], $data['vrcx_api_key']);
        }

        // Nothing on $user changes until every check has passed.
        $current = VrcxClient::credentialsOf($user, $credentialKey);
        $newUrl = $current['base_url'] ?? $user->vrcx_base_url;
        $newKey = $current['api_key'] ?? $user->vrcx_api_key;
        $urlChanged = false;
        $newSealed = $wasSealed && ! $unseal ? $user->vrcx_credentials_ciphertext : null;

        if ($sealedBlob !== null && $sealedBlob !== '') {
            try {
                $opened = SealedCredential::openJson($sealedBlob, (string) $credentialKey);
            } catch (SealedCredentialException $e) {
                throw ValidationException::withMessages(['vrcx_credentials_ciphertext' => $e->getMessage()]);
            }

            $openedUrl = (string) ($opened['base_url'] ?? '');
            $openedKey = (string) ($opened['api_key'] ?? '');

            // The same checks the plain field gets (it must be a safe, public http(s) address), on the opened value.
            Validator::make(['vrcx_base_url' => $openedUrl], ['vrcx_base_url' => ['required', 'url:http,https', 'max:500', new SafeCalendarUrl(anyPort: true)]])->validate();

            if ($openedKey === '' || strlen($openedKey) > 500) {
                throw ValidationException::withMessages(['vrcx_credentials_ciphertext' => 'Enter the VRCX API key.']);
            }

            $normalized = VrcxClient::normalizeBaseUrl($openedUrl);
            $urlChanged = $normalized !== $newUrl;
            $newUrl = $normalized;
            $newKey = $openedKey;
            $newSealed = $sealedBlob;
            unset($data['vrcx_base_url'], $data['vrcx_api_key']);
        }

        if (array_key_exists('vrcx_base_url', $data)) {
            $baseUrl = $data['vrcx_base_url'] === null || $data['vrcx_base_url'] === ''
                ? null
                : VrcxClient::normalizeBaseUrl($data['vrcx_base_url']);
            $urlChanged = $baseUrl !== null && $baseUrl !== $user->vrcx_base_url;
            $newUrl = $baseUrl;
        }

        if (($data['vrcx_api_key'] ?? '') !== '') {
            $newKey = $data['vrcx_api_key'];
        }

        $wasAutoCreating = (bool) $user->vrcx_auto_create_friends;
        $autoCreate = array_key_exists('vrcx_auto_create_friends', $data) ? (bool) $data['vrcx_auto_create_friends'] : $wasAutoCreating;
        $fieldId = array_key_exists('vrchat_user_id_definition_id', $data) ? $data['vrchat_user_id_definition_id'] : $user->vrchat_user_id_definition_id;

        $discordFieldId = array_key_exists('discord_user_id_definition_id', $data) ? $data['discord_user_id_definition_id'] : $user->discord_user_id_definition_id;

        // One field holds one kind of id: not the same as the other, nor as the Telegram or Steam one.
        FieldFeatures::assertDistinctIdFields($user, array_intersect_key($data, array_flip(['vrchat_user_id_definition_id', 'discord_user_id_definition_id'])));

        if ($autoCreate && $fieldId === null) {
            throw ValidationException::withMessages(['vrcx_auto_create_friends' => 'Choose the VRChat user ID field first: it is where each new connection stores its friend\'s ID.']);
        }

        // Only a new address, or a newly enabled feature, is probed; saving other fields never depends on VRCX being up.
        $enabling = $autoCreate && ! $wasAutoCreating;
        if ($enabling && $newUrl === null && $wasSealed && $newSealed !== null) {
            throw ValidationException::withMessages(['vrcx_auto_create_friends' => 'Unlock your vault to turn this on: the server address is sealed with it.']);
        }

        if (($urlChanged || $enabling) && $newUrl !== null) {
            try {
                VrcxClient::assertCompatible($newUrl, $autoCreate ? ['/api/v1/friends' => 'get'] : []);
            } catch (VrcxException $e) {
                throw ValidationException::withMessages([$urlChanged ? 'vrcx_base_url' : 'vrcx_auto_create_friends' => $e->getMessage()]);
            }
        }

        if ($newSealed !== null) {
            // Sealed in the browser: the server-encrypted copies are gone, only the browser can open these.
            $user->vrcx_credentials_ciphertext = $newSealed;
            $user->vrcx_base_url = null;
            $user->vrcx_api_key = null;
        } else {
            $user->vrcx_credentials_ciphertext = null;
            $user->vrcx_base_url = $newUrl;
            $user->vrcx_api_key = $newKey;
        }
        $user->vrcx_auto_create_friends = $autoCreate;
        $user->vrchat_user_id_definition_id = $fieldId;
        $user->discord_user_id_definition_id = $discordFieldId;
        if (array_key_exists('vrcx_friends_source_id', $data)) {
            $user->vrcx_friends_source_id = $data['vrcx_friends_source_id'];
        }

        // A different server, key or field means whatever was synced no longer reflects the settings.
        if ($before !== [$user->vrcx_base_url, $user->vrcx_api_key, $user->vrcx_credentials_ciphertext, $user->vrchat_user_id_definition_id, $user->discord_user_id_definition_id]) {
            $user->vrcx_synced_at = null;
        }

        $user->save();

        // A newly chosen Discord field is filled from the Discord ids already learned, at once (no VRCX round trip).
        $discordFilled = $user->discord_user_id_definition_id !== null && $user->discord_user_id_definition_id !== $before[4]
            ? $this->sync->backfillDiscordField($user)
            : 0;

        return back()->with('status', 'VRChat settings saved.'.($discordFilled > 0 ? " Added Discord IDs to {$discordFilled} connection".($discordFilled === 1 ? '' : 's').'.' : ''));
    }

    /** Forgets the server and key (the field choice stays). Cached profiles and stays are kept. */
    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        $user->forceFill(['vrcx_base_url' => null, 'vrcx_api_key' => null, 'vrcx_credentials_ciphertext' => null, 'vrcx_synced_at' => null])->save();

        return back()->with('status', 'Disconnected from VRCX.');
    }

    /**
     * The friends waiting for the owner: VRChat friends that have no connection
     * yet. They stay here, across page loads, until the owner acts on each (a new
     * connection, added to an existing one, or dismissed): nothing is created
     * behind their back, and a connection's name is encrypted by the browser, so
     * the browser does the creating when told to.
     */
    public function pendingFriends(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->vrcx_auto_create_friends || $user->vrchat_user_id_definition_id === null) {
            return response()->json(['friends' => [], 'source_id' => null]);
        }

        $friends = VrchatFriend::where('user_id', $user->id)->where('status', VrchatFriend::PENDING)->get()
            // Names are encrypted at rest, so the order is made here rather than by the database.
            ->sortBy(fn (VrchatFriend $f) => mb_strtolower((string) ($f->display_name ?? $f->vrchat_user_id)))
            ->map(fn (VrchatFriend $f) => [
                'id' => $f->id,
                'vrchat_user_id' => $f->vrchat_user_id,
                'display_name' => $f->display_name,
                'picture_url' => $f->profile_picture_url,
            ])->values();

        return response()->json(['friends' => $friends, 'source_id' => $user->vrcx_friends_source_id]);
    }

    /**
     * The owner dealt with these friends: `ids` got a connection (created, or added
     * to an existing one); `skipped` are dismissed for good. Anyone not mentioned
     * stays pending.
     */
    public function completeFriends(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['present', 'array', 'max:500'],
            'ids.*' => ['uuid'],
            'skipped' => ['sometimes', 'array', 'max:500'],
            'skipped.*' => ['uuid'],
        ]);

        $pending = fn () => VrchatFriend::where('user_id', $request->user()->id)->where('status', VrchatFriend::PENDING);

        $done = $pending()->whereIn('id', $data['ids'])->update(['status' => VrchatFriend::CREATED]);
        $pending()->whereIn('id', $data['skipped'] ?? [])->update(['status' => VrchatFriend::DISMISSED]);

        return response()->json(['completed' => $done]);
    }

    /**
     * The browser appended these VRChat notes to the connections' (end-to-end
     * encrypted) notes. Settles each one whose note is still the text that was merged;
     * the server then forgets the note itself and keeps only a hash of it.
     */
    public function notesImported(Request $request): JsonResponse
    {
        $data = $request->validate([
            'imported' => ['required', 'array', 'max:500'],
            'imported.*.connection_id' => ['required', 'uuid'],
            'imported.*.vrchat_user_id' => ['required', 'string', 'max:100'],
            'imported.*.note' => ['required', 'string', 'max:20000'],
        ]);

        return response()->json(['settled' => $this->sync->markNotesImported($request->user(), $data['imported'])]);
    }

    /** Runs the sync now, in the request, so the owner sees the outcome. */
    public function syncNow(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $ran = $this->sync->sync($user, $request->string('credential_key')->toString() ?: null);
        } catch (VrcxException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ran' => $ran, 'warnings' => $this->sync->warnings()] + $this->sync->summary($user->refresh()));
    }

    /** Syncs just this connection's VRChat accounts, in the request. */
    public function syncConnection(Request $request, string $connection): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $connection = $user->connections()->where('id', $connection)->firstOrFail();

        try {
            $this->sync->refreshConnection($user, $connection, $request->string('credential_key')->toString() ?: null);
        } catch (VrcxException $e) {
            // The connection's own id only (never a VRChat id): a failure here leaves the owner just the message in their browser otherwise.
            Log::warning("VRCX sync of connection {$connection->id} failed: ".$e->getMessage());

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ran' => true, 'warnings' => $this->sync->warnings()] + $this->sync->summary($user->refresh()));
    }

    /** Current profiles and stats, for refreshing the Connections page without a reload. */
    public function summary(Request $request): JsonResponse
    {
        return response()->json($this->sync->summary($request->user()));
    }

    /** Recent shared-instance intervals with one connection, newest first. */
    public function stays(Request $request, string $connection): JsonResponse
    {
        $connection = $request->user()->connections()->where('id', $connection)->firstOrFail();

        $stays = $connection->vrchatStays()->get()
            ->map(fn ($stay) => $stay->payload)
            ->sortByDesc('start')
            ->take(200)
            ->values();

        return response()->json(['stays' => $stays]);
    }
}
