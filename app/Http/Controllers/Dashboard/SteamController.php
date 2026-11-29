<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\SteamFriend;
use App\Models\User;
use App\Services\Steam\SteamException;
use App\Services\Steam\SteamSyncService;
use App\Support\FieldFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The Steam connection: the owner's own Web API key and profile, a manual sync, and the friends waiting to be linked.
 * §0.2 tier — see SteamSyncService.
 */
class SteamController extends Controller
{
    public function __construct(private readonly SteamSyncService $sync) {}

    /**
     * Checks the key and profile against Steam, then stores them. The key arrives sealed by the browser (with the key
     * that opens it, for this request only), is stored sealed, and is never sent back.
     */
    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'api_key_ciphertext' => ['required', 'string', 'max:2000'],
            'credential_key' => ['required', 'string', 'size:44'],
            'profile' => ['required', 'string', 'max:200'],
        ]);

        try {
            $this->sync->connect($request->user(), $data['api_key_ciphertext'], $data['credential_key'], $data['profile']);
        } catch (SteamException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->sync->summary($request->user()->refresh()));
    }

    /** Step 1 of "Sign in through Steam": a plain link, answered with a redirect to Steam. */
    public function openIdStart(Request $request): RedirectResponse
    {
        return redirect()->away($this->sync->beginOpenId($request->user()));
    }

    /** Step 2: Steam sent the owner back with a signed assertion of their SteamID. */
    public function openIdCallback(Request $request): RedirectResponse
    {
        $settings = route('settings.edit', ['tab' => 'steam']);

        try {
            $this->sync->finishOpenId($request->user(), $request->string('state')->toString(), $request->server->getString('QUERY_STRING'));
        } catch (SteamException $e) {
            return redirect($settings)->withErrors(['steam_openid' => $e->getMessage()]);
        }

        return redirect($settings)->with('status', 'Signed in through Steam. Now enter your API key.');
    }

    /** Step 3: the API key, after signing in. It is checked against the signed-in profile and never sent back. */
    public function saveKey(Request $request): JsonResponse
    {
        $data = $request->validate([
            'api_key_ciphertext' => ['required', 'string', 'max:2000'],
            'credential_key' => ['required', 'string', 'size:44'],
        ]);

        try {
            $this->sync->saveKey($request->user(), $data['api_key_ciphertext'], $data['credential_key']);
        } catch (SteamException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->sync->summary($request->user()->refresh()));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->sync->disconnect($request->user());

        return back()->with('status', 'Disconnected from Steam.');
    }

    /** Chooses the custom field that holds Steam user ids (null unselects). */
    public function updateField(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $data = $request->validate([
            'steam_user_id_definition_id' => ['present', 'nullable', 'uuid', Rule::exists('connection_attribute_definitions', 'id')
                ->where('user_id', $user->id)->whereIn('type', FieldFeatures::BINDINGS['steam_user_id']['types'])->whereNull('deleted_at')],
        ]);

        $fieldId = $data['steam_user_id_definition_id'];

        // One field holds one kind of id.
        FieldFeatures::assertDistinctIdFields($user, ['steam_user_id_definition_id' => $fieldId]);

        $user->steam_user_id_definition_id = $fieldId;
        $user->save();

        return back()->with('status', 'Steam settings saved.');
    }

    /** Runs the sync now, in the request, so the owner sees the outcome. */
    public function syncNow(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $ran = $this->sync->sync($user, credentialKey: $request->string('credential_key')->toString() ?: null);
        } catch (SteamException $e) {
            // A rejected key was just forgotten: tell the page so it asks for a new one.
            return response()->json(['message' => $e->getMessage(), 'reauth' => $e->keyRejected], 422);
        }

        return response()->json(['ran' => $ran] + $this->sync->summary($user->refresh()));
    }

    /**
     * Looks up the Steam accounts on one connection by id (see SteamSyncService::lookup). Uses the owner's own key, so it
     * carries the credential key the browser opens it with.
     */
    public function lookup(Request $request, string $connection): JsonResponse
    {
        $connection = $request->user()->connections()->where('id', $connection)->firstOrFail();

        try {
            $profiles = $this->sync->lookup($request->user(), $connection->id, $request->string('credential_key')->toString() ?: null);
        } catch (SteamException $e) {
            return response()->json(['message' => $e->getMessage(), 'reauth' => $e->keyRejected], 422);
        }

        return response()->json(['profiles' => $profiles]);
    }

    /** Current state, for refreshing the page without a reload. */
    public function summary(Request $request): JsonResponse
    {
        return response()->json($this->sync->summary($request->user()));
    }

    /**
     * The friends waiting for the owner: Steam friends with no connection yet. They stay here, across page loads,
     * until the owner acts on each. The browser does the linking, as a connection's name is encrypted there.
     */
    public function pendingFriends(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $this->sync->isConfigured($user)) {
            return response()->json(['friends' => []]);
        }

        $friends = SteamFriend::where('user_id', $user->id)->where('status', SteamFriend::PENDING)->get()
            // Names are encrypted at rest, so the order is made here rather than by the database.
            ->sortBy(fn (SteamFriend $f) => mb_strtolower((string) ($f->persona_name ?? $f->steam_user_id)))
            ->map(fn (SteamFriend $f) => [
                'id' => $f->id,
                'steam_user_id' => $f->steam_user_id,
                'name' => $f->persona_name,
                'picture_url' => $f->avatar_url,
                'friend_since' => $f->friend_since?->toIso8601String(),
            ])->values();

        return response()->json(['friends' => $friends]);
    }

    /**
     * The owner dealt with these friends: `ids` got a connection (created, or added to an existing one);
     * `skipped` are dismissed for good. Anyone not mentioned stays pending.
     */
    public function completeFriends(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['present', 'array', 'max:500'],
            'ids.*' => ['uuid'],
            'skipped' => ['sometimes', 'array', 'max:500'],
            'skipped.*' => ['uuid'],
        ]);

        $pending = fn () => SteamFriend::where('user_id', $request->user()->id)->where('status', SteamFriend::PENDING);

        $done = $pending()->whereIn('id', $data['ids'])->update(['status' => SteamFriend::CREATED]);
        $pending()->whereIn('id', $data['skipped'] ?? [])->update(['status' => SteamFriend::DISMISSED]);

        // The friends just linked get their names as highlight tokens at once, not at the next sync.
        $this->sync->addNameTokens($request->user());

        return response()->json(['completed' => $done]);
    }
}
