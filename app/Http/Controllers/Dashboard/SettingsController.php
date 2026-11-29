<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateSettingsRequest;
use App\Models\User;
use App\Rules\SafeCalendarUrl;
use App\Services\Calendar\ActivityExtractor;
use App\Services\Calendar\HighlightMatcher;
use App\Services\Calendar\HighlightWordsResolver;
use App\Services\Calendar\IcsParser;
use App\Services\Discord\DiscordClient;
use App\Services\Discord\DiscordSyncService;
use App\Services\Telegram\TelegramClient;
use App\Support\FieldFeatures;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner settings (Stage 7). None of this needs the client vault — calendar_url,
 * timezone, every event-name/regex pattern (and its live-preview example
 * text), and wake/sleep windows are all §0.2 server-runtime Crypt/APP_KEY
 * ciphertext at rest (User::casts()/AvailabilityWindow::casts()), not the
 * §0.1/§0.3 client vault: Eloquent's 'encrypted' cast decrypts them
 * transparently on every read below, so this controller still only ever
 * handles plaintext. Parsing mode, colors, and page title stay genuinely
 * plain metadata.
 */
class SettingsController extends Controller
{
    /**
     * Unlike HighlightMatcher::DEFAULT_CLAUSE_PATTERN, these aren't a
     * functional fallback — a blank dnd/nap pattern genuinely matches
     * nothing (App\Domain\Calendar\ParsedEvent::matchesEventNamePattern).
     * They're just the suggested starting value shown in the settings
     * form's field description for a user who's never set one (never
     * pre-filled into the field itself — an untouched, still-blank-in-the-
     * database setting must never look already active), named here so
     * that's a single source of truth instead of a literal baked into the
     * Vue page. Lowercase and `^...$`-anchored (a *whole-title* match, not
     * the "contains anywhere" default every one of these fields has) so
     * the suggestion itself doubles as a worked example of anchoring —
     * see the Vue page's own "What these text-match fields actually do"
     * crash course.
     */
    private const SUGGESTED_DND_EVENT_PATTERN = '^dnd$';

    private const SUGGESTED_NAP_EVENT_PATTERN = '^nap$';

    /**
     * Unlike dnd/nap above, this is a Flag-style pattern —
     * same treatment as IcsParser's tentative/open-end/open-start
     * patterns: matched AND stripped out of the title, at parse time
     * (IcsParser::DEFAULT_PUBLIC_EVENT_TITLE_PATTERN), not evaluated
     * later against the summary like the boolean patterns above. A match
     * tags the event as "public" — rendered in its own neutral category
     * on the /free calendar, its (marker-stripped) title run through the
     * same activity_clause_pattern extraction as a highlighted event
     * (e.g. "Dinner with Alice (public)" shows as "Dinner" to every
     * viewer), falling back to the full title when that pattern isn't
     * configured or doesn't match — instead of the generic "Busy" label
     * an ordinary unavailable block gets. Still independently eligible to
     * also match a share link's own highlight words, same as any other
     * event — a public event isn't exempt from also showing as
     * highlighted for the link it names.
     */
    private const SUGGESTED_PUBLIC_EVENT_PATTERN = '\(public\)\s*$';

    public function edit(Request $request): Response
    {
        /**
         * @var User $user
         */
        $user = $request->user();

        return Inertia::render('Dashboard/Settings', [
            'settings' => [
                'timezone' => $user->timezone,
                'week_start' => $user->week_start,
                'dnd_event_pattern' => $user->dnd_event_pattern,
                'dnd_event_pattern_preview' => $user->dnd_event_pattern_preview,
                'nap_event_pattern' => $user->nap_event_pattern,
                'nap_event_pattern_preview' => $user->nap_event_pattern_preview,
                'public_event_pattern' => $user->public_event_pattern,
                'public_event_pattern_preview' => $user->public_event_pattern_preview,
                'calendar_parsing_mode' => $user->calendar_parsing_mode,
                'highlight_clause_pattern' => $user->highlight_clause_pattern,
                'highlight_clause_pattern_preview' => $user->highlight_clause_pattern_preview,
                'highlight_split_pattern' => $user->highlight_split_pattern,
                'highlight_split_pattern_preview' => $user->highlight_split_pattern_preview,
                'activity_clause_pattern' => $user->activity_clause_pattern,
                'activity_clause_pattern_preview' => $user->activity_clause_pattern_preview,
                'tentative_pattern' => $user->tentative_pattern,
                'tentative_pattern_preview' => $user->tentative_pattern_preview,
                'open_end_pattern' => $user->open_end_pattern,
                'open_end_pattern_preview' => $user->open_end_pattern_preview,
                'open_start_pattern' => $user->open_start_pattern,
                'open_start_pattern_preview' => $user->open_start_pattern_preview,
                'public_page_title' => $user->public_page_title,
                'name' => $user->name,
                'accent_color_key' => $user->accent_color_key,
                'secondary_color_key' => $user->secondary_color_key,
                'sleep_color_key' => $user->sleep_color_key,
                'busy_color_key' => $user->busy_color_key,
                'public_color_key' => $user->public_color_key,
                'free_color_key' => $user->free_color_key,
                'highlight_color_key' => $user->highlight_color_key,
                'free_icon_key' => $user->free_icon_key,
                'busy_icon_key' => $user->busy_icon_key,
                'public_icon_key' => $user->public_icon_key,
                'sleep_icon_key' => $user->sleep_icon_key,
                'highlight_icon_key' => $user->highlight_icon_key,
                'now_color_key' => $user->now_color_key,
                'highlight_identifier_definition_id' => $user->highlight_identifier_definition_id,
                'bypass_dnd_definition_id' => $user->bypass_dnd_definition_id,
                'alternative_names_definition_id' => $user->alternative_names_definition_id,
                'primary_introducer_definition_id' => $user->primary_introducer_definition_id,
                'graph_field_ids' => $user->graphFields()->pluck('connection_attribute_definitions.id'),
                'availability' => $user->weeklyAvailability(),
            ],
            'defaults' => [
                'dndEventPattern' => self::SUGGESTED_DND_EVENT_PATTERN,
                'napEventPattern' => self::SUGGESTED_NAP_EVENT_PATTERN,
                'publicEventPattern' => self::SUGGESTED_PUBLIC_EVENT_PATTERN,
                'highlightClausePattern' => HighlightMatcher::DEFAULT_CLAUSE_PATTERN,
                'highlightSplitPattern' => HighlightMatcher::DEFAULT_SPLIT_PATTERN,
                'activityClausePattern' => ActivityExtractor::DEFAULT_PATTERN,
                'tentativePattern' => IcsParser::DEFAULT_TENTATIVE_TITLE_PATTERN,
                'openEndPattern' => IcsParser::DEFAULT_OPEN_END_TITLE_PATTERN,
                'openStartPattern' => IcsParser::DEFAULT_OPEN_START_TITLE_PATTERN,
            ],
            // Labels are §0.1 E2EE — the card decrypts them client-side once the vault is unlocked.
            'identifierListDefinitions' => $user->connectionAttributeDefinitions()
                ->whereIn('type', FieldFeatures::BINDINGS['highlight_tokens']['types'])
                ->get(['id', 'label_ciphertext']),
            'vrchatIdDefinitions' => $user->connectionAttributeDefinitions()
                ->whereIn('type', FieldFeatures::BINDINGS['vrchat_user_id']['types'])
                ->get(['id', 'label_ciphertext', 'type']),
            // Names are §0.1 E2EE: the card decrypts them client-side.
            // color_key is the source's category color (a plain palette key, not E2EE): the card draws it as a dot.
            'connectionSources' => $user->connectionSources()->ordered()->with('category:id,color_key')
                ->get(['id', 'name_ciphertext', 'category_id'])
                ->map(fn ($source) => [
                    'id' => $source->id,
                    'name_ciphertext' => $source->name_ciphertext,
                    'color_key' => $source->category?->color_key,
                ])->values(),
            'vrcx' => [
                // Sealed in the browser (opt-in): the owner's browser opens the blob, the server sends no values.
                'sealed' => $user->vrcx_credentials_ciphertext !== null,
                'credentials_ciphertext' => $user->vrcx_credentials_ciphertext,
                'base_url' => $user->vrcx_base_url,
                // Shown back to the owner verbatim, like the calendar URL below: the server can decrypt it either way.
                'api_key' => $user->vrcx_api_key,
                'vrchat_user_id_definition_id' => $user->vrchat_user_id_definition_id,
                'discord_user_id_definition_id' => $user->discord_user_id_definition_id,
                'auto_create_friends' => $user->vrcx_auto_create_friends,
                'friends_source_id' => $user->vrcx_friends_source_id,
                'synced_at' => $user->vrcx_synced_at?->toIso8601String(),
            ],
            // §0.2 tier: only whether a grant exists and whose it is. The tokens themselves never leave the server.
            'discord' => [
                'available' => DiscordClient::isConfigured(),
                'connected' => $user->discord_refresh_token !== null || $user->discord_credentials_ciphertext !== null,
                'sealed' => $user->discord_credentials_ciphertext !== null,
                'legacy' => $user->discord_refresh_token !== null && $user->discord_credentials_ciphertext === null,
                'seal_pending' => app(DiscordSyncService::class)->hasPendingSeal($user),
                'account_name' => $user->discord_account_name,
                'synced_at' => $user->discord_synced_at?->toIso8601String(),
                'user_id_definition_id' => $user->discord_user_id_definition_id,
            ],
            // §0.2 tier: only whether a session exists and whose it is. The session string never leaves the server.
            // `available` is false unless the operator set up the Telegram sidecar; the card is then not shown.
            'telegram' => [
                'available' => TelegramClient::isConfigured(),
                'connected' => $user->telegram_session !== null || $user->telegram_session_ciphertext !== null,
                'sealed' => $user->telegram_session_ciphertext !== null,
                'legacy' => $user->telegram_session !== null && $user->telegram_session_ciphertext === null,
                'account_name' => $user->telegram_account_name,
                'synced_at' => $user->telegram_synced_at?->toIso8601String(),
                'user_id_definition_id' => $user->telegram_user_id_definition_id,
            ],
            // The API key is sealed in the browser (§0.1) and never sent back: only whether one exists, whether it is
            // sealed yet ('legacy' = still server-encrypted, the browser seals it on next unlock), and whose profile it reads.
            'steam' => [
                'connected' => $user->steam_api_key !== null || $user->steam_api_key_ciphertext !== null,
                'sealed' => $user->steam_api_key_ciphertext !== null,
                'legacy' => $user->steam_api_key !== null && $user->steam_api_key_ciphertext === null,
                'account_name' => $user->steam_account_name,
                'steam_id' => $user->steam_id,
                'synced_at' => $user->steam_synced_at?->toIso8601String(),
                'user_id_definition_id' => $user->steam_user_id_definition_id,
            ],
            // Other-names candidates: identifier lists, lists and multi-line fields. Labels are E2EE like the rest.
            'alternativeNamesDefinitions' => $user->connectionAttributeDefinitions()
                ->whereIn('type', FieldFeatures::BINDINGS['alternative_names']['types'])
                ->get(['id', 'label_ciphertext', 'type']),
            'primaryIntroducerDefinitions' => $user->connectionAttributeDefinitions()
                ->whereIn('type', FieldFeatures::BINDINGS['primary_introducer']['types'])
                ->get(['id', 'label_ciphertext', 'type']),
            'graphFieldDefinitions' => $user->connectionAttributeDefinitions()
                ->whereIn('type', FieldFeatures::BINDINGS['network_graph']['types'])
                ->get(['id', 'label_ciphertext', 'type']),
            'booleanDefinitions' => $user->connectionAttributeDefinitions()->whereIn('type', FieldFeatures::BINDINGS['bypass_dnd']['types'])->get(['id', 'label_ciphertext']),
            'timezones' => \DateTimeZone::listIdentifiers(),
            // Shown back to the owner verbatim, not masked — this is §0.2
            // server-runtime tier (Crypt/APP_KEY), not §0.1 client-vault
            // E2EE, so the server already has to be able to decrypt it on
            // every recompute regardless. Hiding it from the owner's own
            // settings page added confusion (an empty-looking input despite
            // a "Configured" badge) without any actual confidentiality
            // benefit — the server can decrypt this either way.
            'calendarUrl' => $user->calendar_url_ciphertext !== null
                ? Crypt::decryptString($user->calendar_url_ciphertext)
                : null,
            // start_date/end_date are §0.2 ciphertext (SleepException::casts())
            // — sorted here in PHP on the already-decrypted 'Y-m-d' string
            // rather than a DB ->orderBy('start_date'), which would sort
            // ciphertext noise instead of dates.
            'sleepExceptions' => $user->sleepExceptions()->get()->sortBy('start_date')->values()->map(fn ($e) => [
                'id' => $e->id,
                'start_date' => $e->start_date,
                'end_date' => $e->end_date,
                'label_ciphertext' => $e->label_ciphertext,
            ]),
            'activityLocalizations' => $user->activityLocalizations->map(fn ($r) => [
                'id' => $r->id,
                'pattern' => $r->pattern,
                'pattern_preview' => $r->pattern_preview,
                'label' => $r->label,
                'sort_order' => $r->sort_order,
                'icon_key' => $r->icon_key,
                'color_key' => $r->color_key,
            ]),
        ]);
    }

    /**
     * Every field a single card's PATCH payload might carry — Settings.vue
     * now submits 4 independent per-card useForm() instances to this same
     * endpoint, each with only its own fields. Only keys actually present
     * in $data (this request's own card) may touch $user; anything absent
     * must be left alone, or saving one card would silently null out every
     * other card's settings.
     *
     * @var list<string>
     */
    private const SIMPLE_FIELDS = [
        'timezone', 'week_start', 'vault_lock_timeout_minutes', 'calendar_parsing_mode',
        'dnd_event_pattern', 'dnd_event_pattern_preview',
        'nap_event_pattern', 'nap_event_pattern_preview',
        'public_event_pattern', 'public_event_pattern_preview',
        'highlight_clause_pattern', 'highlight_clause_pattern_preview',
        'highlight_split_pattern', 'highlight_split_pattern_preview',
        'activity_clause_pattern', 'activity_clause_pattern_preview',
        'tentative_pattern', 'tentative_pattern_preview',
        'open_end_pattern', 'open_end_pattern_preview',
        'open_start_pattern', 'open_start_pattern_preview',
        'accent_color_key', 'secondary_color_key', 'sleep_color_key', 'busy_color_key',
        'public_color_key', 'free_color_key', 'highlight_color_key',
        'free_icon_key', 'busy_icon_key', 'public_icon_key',
        'sleep_icon_key', 'highlight_icon_key', 'now_color_key',
        'highlight_identifier_definition_id', 'bypass_dnd_definition_id',
        'alternative_names_definition_id', 'primary_introducer_definition_id',
    ];

    public function update(UpdateSettingsRequest $request): RedirectResponse
    {
        $data = $request->validated();

        /** @var User $user */
        $user = $request->user();

        if (array_key_exists('availability', $data)) {
            $user->setWeeklyAvailability($data['availability']);
        }

        $highlightSourceBefore = [$user->highlight_identifier_definition_id, $user->bypass_dnd_definition_id];

        $user->fill(array_intersect_key($data, array_flip(self::SIMPLE_FIELDS)));
        $user->save();

        if (array_key_exists('graph_field_ids', $data)) {
            $user->graphFields()->sync($data['graph_field_ids']);
        }

        // Switching the highlight-words or bypass-DND source changes every link's inputs, so cached results are stale.
        if ([$user->highlight_identifier_definition_id, $user->bypass_dnd_definition_id] !== $highlightSourceBefore) {
            HighlightWordsResolver::invalidateCaches($user->shareLinks()->pluck('id'));
        }

        // Not mass-assignable (see App\Models\Concerns\HasLocalizedFields)
        // — saved via its own call, same as calendar_url_ciphertext. Only
        // touched when this card's own payload actually carried it.
        if (array_key_exists('public_page_title', $data)) {
            $user->setLocalizedField('public_page_title', $data['public_page_title']);
        }

        return back()->with('status', 'Settings saved.');
    }

    /**
     * Deliberately its own action, not folded into update() above: a
     * pending, not-yet-previewed calendar_url used to make the *entire*
     * settings save fail closed together (e.g. changing your timezone
     * while an old unconfirmed URL edit was still sitting in that field
     * silently saved nothing at all, calendar_url included) — genuinely
     * confusing since the validation error's connection to "why didn't my
     * timezone change save" isn't obvious. Splitting it out means an
     * unconfirmed URL can only ever block itself.
     */
    public function updateCalendarUrl(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'calendar_url' => ['required', 'url', new SafeCalendarUrl],
            'calendar_url_preview_confirmed' => ['required', 'accepted'],
        ]);

        // Direct property assignment, not update()/fill() — calendar_url_ciphertext
        // is deliberately not in User::$fillable (nothing should mass-assign
        // ciphertext), so mass assignment here would silently no-op.
        $user = $request->user();
        $user->calendar_url_ciphertext = Crypt::encryptString($data['calendar_url']);
        $user->save();

        return back()->with('status', 'Calendar URL saved.');
    }
}
