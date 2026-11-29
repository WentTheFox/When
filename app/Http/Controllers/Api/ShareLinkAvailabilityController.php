<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\RecomputeShareLinkAvailability;
use App\Models\ShareLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * §5.3's public API: serves whatever's cached, and triggers a recompute
 * when it's stale or missing — no scheduled/cron job, purely on-demand from
 * request traffic. No computation ever happens synchronously in this
 * request; it just reads (and possibly refreshes) share_link_cache.
 */
class ShareLinkAvailabilityController extends Controller
{
    /** How long a cached result is served before a request triggers a refresh. */
    private const CACHE_TTL_MINUTES = 15;

    /**
     * While a result is still pending (no cache row at all yet), the
     * frontend polls this endpoint roughly every 2 seconds — without a
     * guard, every single one of those hits would attempt another dispatch
     * for the whole time the first fetch+compute is in flight. The job
     * itself is ShouldBeUnique, so those extra dispatches were always
     * getting collapsed rather than actually running twice, but "collapsed"
     * still costs a lock-acquisition query each time, and piling that up
     * every 2 seconds for as long as an initial fetch takes is needless
     * pressure on whatever backs the lock (here, the `database` cache
     * store — no Redis-speed atomic lock to fall back on). Cache::add is
     * itself atomic, so only the poll that actually wins gets to dispatch;
     * every other poll in this window just serves the still-pending status.
     */
    private const DISPATCH_DEBOUNCE_SECONDS = 30;

    /**
     * Owner-only manual refresh cooldown (see refresh() below) — deliberately
     * its own, much shorter window than CACHE_TTL_MINUTES, tracked under its
     * own cache key rather than reusing share_link_cache.encrypted_at.
     */
    private const MANUAL_REFRESH_COOLDOWN_SECONDS = 120;

    /**
     * Plain string token, not Eloquent route-model-binding — same reasoning
     * as ShareLinkController::show: looked up by highlight_token (every
     * share link gets one at creation — see
     * ShareLinkManagementController::store()), not by `id`, so implicit
     * binding (which only ever looks up by `id`) would 404 on every link.
     */
    public function show(string $token): JsonResponse
    {
        $shareLink = ShareLink::where('highlight_token', $token)->first();

        // Archiving only hides a connection (and its link) from the dashboard
        // stats; the link itself keeps working, so there is no archived check here.
        if ($shareLink === null) {
            abort(Response::HTTP_NOT_FOUND);
        }

        if ($shareLink->user->calendar_url_ciphertext === null) {
            // Distinct terminal status, not "pending": there is nothing to
            // fetch, and never will be until the owner sets a calendar URL,
            // so dispatching a recompute here would just no-op on every
            // single poll forever instead of ever computing anything — the
            // viewer would otherwise sit on "loading" with no explanation
            // and no way to tell this apart from a slow first fetch.
            return response()->json([
                'status' => 'unconfigured',
                'timezone' => $shareLink->user->timezone ?? 'UTC',
                'timezone_configured' => $shareLink->user->timezone !== null,
            ]);
        }

        $cache = $shareLink->cache;
        $isStale = $cache === null || $cache->encrypted_at->lt(now()->subMinutes(self::CACHE_TTL_MINUTES));

        if ($isStale && Cache::add("recompute-dispatched:{$shareLink->id}", true, self::DISPATCH_DEBOUNCE_SECONDS)) {
            RecomputeShareLinkAvailability::dispatch($shareLink->id);
        }

        if ($cache === null) {
            return response()->json([
                'status' => 'pending',
                'timezone' => $shareLink->user->timezone ?? 'UTC',
                'timezone_configured' => $shareLink->user->timezone !== null,
            ], 202);
        }

        return response()->json([
            'status' => 'ready',
            'ciphertext' => $cache->ciphertext,
            'computed_range_start' => $cache->computed_range_start->toIso8601String(),
            'computed_range_end' => $cache->computed_range_end->toIso8601String(),
            'stale' => $isStale,
            // Lets the owner's manual refresh tell a genuinely recomputed result from the old, still-fresh cache it replaces.
            'computed_at' => $cache->encrypted_at->toIso8601String(),
            // Plaintext, not sensitive — same tier as availability_settings
            // (schedule shape, not content). Lets the viewer compare their
            // own timezone against the owner's, same as the source app.
            // timezone itself defaults to null (no DB default any more —
            // see Settings.vue's own client-side autodetect-on-first-save)
            // until the owner's first settings save, but this field always
            // falls back to 'UTC' regardless: it's not just the comparison
            // note, CalendarView.vue anchors the actual rendered day
            // boundaries to it, so a valid IANA identifier is required
            // either way. timezone_configured is the separate signal
            // Free/Show.vue actually gates the "Our timezones match!"/
            // offset note on — an owner who's never configured a timezone
            // shouldn't have a viewer shown a confident-looking comparison
            // against a guessed 'UTC'.
            'timezone' => $shareLink->user->timezone ?? 'UTC',
            'timezone_configured' => $shareLink->user->timezone !== null,
        ]);
    }

    /**
     * Owner-only: lets the owner force a recompute from their own /free
     * preview instead of waiting out CACHE_TTL_MINUTES, e.g. right after
     * adding a calendar event they want to immediately see reflected.
     *
     * Rate limited to once per MANUAL_REFRESH_COOLDOWN_SECONDS *per link*,
     * tracked under its own cache key — this used to just reuse show()'s own
     * staleness check (cache.encrypted_at vs. CACHE_TTL_MINUTES) on the
     * theory that "the cache is still fresh" and "a manual refresh was
     * already granted recently" were the same fact. They're not: any
     * ordinary *viewer* loading the page can land a background recompute via
     * show() too, which bumps encrypted_at exactly the same way a manual
     * refresh would — so an owner who'd never actually used this button
     * could still find it throttled for up to CACHE_TTL_MINUTES because
     * someone else's page load happened to refresh the cache first. Tracking
     * this cooldown separately means it only ever reflects the owner's own
     * clicks, and can be much shorter than the passive viewer TTL besides.
     */
    public function refresh(Request $request, string $token): JsonResponse
    {
        $shareLink = ShareLink::where('highlight_token', $token)->first();

        if ($shareLink === null) {
            abort(Response::HTTP_NOT_FOUND);
        }

        $authUser = $request->user();
        if ($authUser === null || $shareLink->user_id !== $authUser->id) {
            abort(Response::HTTP_FORBIDDEN);
        }

        if ($shareLink->user->calendar_url_ciphertext === null) {
            return response()->json(['status' => 'unconfigured'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $cooldownKey = "manual-refresh:{$shareLink->id}";
        $nextAllowedAt = now()->addSeconds(self::MANUAL_REFRESH_COOLDOWN_SECONDS);

        // Cache::add, not a get-then-put: atomically claims the cooldown
        // window itself, the same pattern show() uses for its dispatch
        // debounce — two rapid clicks (or an owner with two tabs open) must
        // only ever let one of them through.
        if (! Cache::add($cooldownKey, $nextAllowedAt, self::MANUAL_REFRESH_COOLDOWN_SECONDS)) {
            return response()->json([
                'status' => 'throttled',
                'retry_after_seconds' => now()->diffInSeconds(Cache::get($cooldownKey, $nextAllowedAt)),
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        RecomputeShareLinkAvailability::dispatch($shareLink->id);

        return response()->json(['status' => 'queued']);
    }
}
