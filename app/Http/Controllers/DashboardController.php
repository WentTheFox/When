<?php

namespace App\Http\Controllers;

use App\Domain\Calendar\AvailabilityResult;
use App\Domain\Calendar\AvailabilitySlot;
use App\Domain\Calendar\ParsedEvent;
use App\Models\Connection;
use App\Models\ShareLinkVisit;
use App\Models\SleepException;
use App\Models\User;
use App\Services\Calendar\AvailabilityService;
use App\Services\Calendar\BypassDndResolver;
use App\Services\Calendar\CalendarFetcher;
use App\Services\Calendar\EventNormalizer;
use App\Services\Calendar\HighlightWordsResolver;
use App\Services\Calendar\IcsParser;
use App\Services\Vrcx\VrchatStaySlots;
use App\Support\Locales;
use App\Support\PublicPageTheme;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    private const PAST_DAYS = 30;

    /** Trailing window for the "Time spent" leaderboard and the 90-day breakdown row. */
    private const TIME_SPENT_DAYS = 90;

    /** How many of this owner's most recent visits (across all their share links) get scanned for the unsupported-locale widget below. */
    private const MAX_VISITS_FOR_LOCALE_SCAN = 1000;

    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Dashboard/Index', [
            'userName' => $user->name,
            'usersCount' => User::count(),
            'shareLinkCount' => $user->shareLinks()->active()->count(),
            'connectionCount' => $user->connections()->count(),
            'hasCalendarUrl' => $user->calendar_url_ciphertext !== null,
            'unsupportedVisitorLocales' => $this->unsupportedVisitorLocales($user),
        ]);
    }

    /**
     * Real visitors' browser-reported locales (see ShareLinkVisitController)
     * whose base language subtag isn't one App\Support\Locales knows how to
     * render the /free page in — surfaced so the owner can see demand for a
     * language this app doesn't support yet. `locale` is an encrypted cast
     * (see ShareLinkVisit), so this has to decrypt and group in PHP, not
     * SQL — capped to the most recent MAX_VISITS_FOR_LOCALE_SCAN visits
     * across all of this owner's links so a heavily-viewed account can't
     * turn this into an unbounded scan.
     *
     * @return array<int, array{language: string, count: int}>
     */
    private function unsupportedVisitorLocales(User $user): array
    {
        $shareLinkIds = $user->shareLinks()->pluck('id');

        return ShareLinkVisit::whereIn('share_link_id', $shareLinkIds)
            ->latest('visited_at')
            ->limit(self::MAX_VISITS_FOR_LOCALE_SCAN)
            ->pluck('locale')
            ->filter()
            ->map(fn (string $locale) => strtolower(explode('-', $locale)[0]))
            ->reject(fn (string $language) => Locales::isValid($language))
            ->countBy()
            ->map(fn (int $count, string $language) => ['language' => $language, 'count' => $count])
            ->values()
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    /**
     * Feeds the dashboard's time-breakdown + top-time-spent widgets. One
     * synchronous, on-demand computation per request — nothing cached or
     * persisted beyond this response, same "just compute it" spirit as
     * CalendarPreviewController, except this reads the owner's own stored
     * calendar_url_ciphertext (decrypted transiently, same as
     * RecomputeShareLinkAvailability::handle()) rather than accepting a URL
     * in the request body. A single ICS fetch/parse is reused for both the
     * breakdown rows and every per-share-link highlight total below, rather
     * than fetching the feed once per widget.
     */
    public function statsAvailability(
        Request $request,
        CalendarFetcher $fetcher,
        IcsParser $icsParser,
        EventNormalizer $normalizer,
        AvailabilityService $availabilityService,
    ): JsonResponse {
        $user = $request->user();

        if ($user->calendar_url_ciphertext === null) {
            return response()->json(['error' => 'no_calendar']);
        }

        try {
            $tz = $user->timezone ?? 'UTC';
            $now = CarbonImmutable::now($tz);

            $todayStart = $now->startOfDay();
            $todayEnd = $todayStart->addDay();
            $weekStart = $now->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
            $weekEnd = $now->endOfWeek(CarbonImmutable::SUNDAY);
            $past30Start = $now->subDays(self::PAST_DAYS - 1)->startOfDay();

            $timeSpentStart = $now->subDays(self::TIME_SPENT_DAYS - 1)->startOfDay();

            $rangeStart = $timeSpentStart;
            $rangeEnd = $weekEnd;

            $calendarUrl = Crypt::decryptString($user->calendar_url_ciphertext);
            $icsBody = $fetcher->fetch($calendarUrl);

            $rawItems = $icsParser->parse(
                $icsBody,
                $rangeStart,
                $rangeEnd,
                $user->tentative_pattern,
                $user->open_end_pattern,
                $user->open_start_pattern,
                $user->calendar_parsing_mode,
                publicEventTitlePattern: $user->public_event_pattern,
            );
            $events = $normalizer->normalize($rawItems, $user->calendar_parsing_mode);

            $sleepExceptions = SleepException::where('user_id', $user->id)
                ->get(['start_date', 'end_date'])
                ->map(fn ($exception) => [
                    'start' => CarbonImmutable::parse($exception->start_date),
                    'end' => CarbonImmutable::parse($exception->end_date),
                ])
                ->all();

            $weeklyAvailability = $user->weeklyAvailability();

            $result = $availabilityService->compute(
                events: $events,
                weeklyAvailability: $weeklyAvailability,
                sleepExceptions: $sleepExceptions,
                dndEventPattern: $user->dnd_event_pattern,
                napEventPattern: $user->nap_event_pattern,
                highlightWords: [],
                bypassDnd: false,
                rangeStart: $rangeStart,
                rangeEnd: $rangeEnd,
            );

            $rows = [
                $this->buildRow('Today', $result, $todayStart, $todayEnd, 1),
                $this->buildRow('This week', $result, $weekStart, $weekStart->addDays(7), 7),
                $this->buildRow('Past '.self::PAST_DAYS.' days', $result, $past30Start, $todayEnd, self::PAST_DAYS),
                $this->buildRow('Past '.self::TIME_SPENT_DAYS.' days', $result, $timeSpentStart, $todayEnd, self::TIME_SPENT_DAYS),
            ];

            [$topHighlights, $restHighlights, $noTimeHighlights] = $this->computeHighlightLeaderboard(
                $user, $events, $availabilityService, $weeklyAvailability, $sleepExceptions, $timeSpentStart, $todayEnd,
            );

            return response()->json([
                'rows' => $rows,
                'highlights' => $topHighlights,
                'highlightsRest' => $restHighlights,
                'highlightsNoTime' => $noTimeHighlights,
            ]);
        } catch (\Throwable) {
            return response()->json(['error' => 'fetch_failed']);
        }
    }

    /**
     * Today and tomorrow, computed like a share link's result but for the owner: every active
     * link's highlight words and VRChat time at once, with DND events included. Computed on
     * demand and never cached, like statsAvailability().
     */
    public function agenda(
        Request $request,
        CalendarFetcher $fetcher,
        IcsParser $icsParser,
        EventNormalizer $normalizer,
        AvailabilityService $availabilityService,
        HighlightWordsResolver $highlightWordsResolver,
        VrchatStaySlots $vrchatStaySlots,
    ): JsonResponse {
        $user = $request->user();

        if ($user->calendar_url_ciphertext === null) {
            return response()->json(['error' => 'no_calendar']);
        }

        try {
            $today = CarbonImmutable::now($user->timezone ?? 'UTC')->startOfDay();
            // A day of margin each side, so blocks crossing midnight (and a
            // browser timezone differing from the unset owner one) stay whole.
            $rangeStart = $today->subDay();
            $rangeEnd = $today->addDays(3);

            $icsBody = $fetcher->fetch(Crypt::decryptString($user->calendar_url_ciphertext));

            $rawItems = $icsParser->parse(
                $icsBody,
                $rangeStart,
                $rangeEnd,
                $user->tentative_pattern,
                $user->open_end_pattern,
                $user->open_start_pattern,
                $user->calendar_parsing_mode,
                publicEventTitlePattern: $user->public_event_pattern,
            );

            $words = [];
            $stays = [];
            foreach ($user->shareLinks()->active()->with('connection.vrchatStays')->get() as $shareLink) {
                array_push($words, ...$highlightWordsResolver->forShareLink($shareLink, $user));
                array_push($stays, ...$vrchatStaySlots->highlightedSlots($shareLink->connection, $rangeStart, $rangeEnd));
            }

            $result = $availabilityService->compute(
                events: $normalizer->normalize($rawItems, $user->calendar_parsing_mode),
                weeklyAvailability: $user->weeklyAvailability(),
                sleepExceptions: SleepException::where('user_id', $user->id)
                    ->get(['start_date', 'end_date'])
                    ->map(fn ($exception) => [
                        'start' => CarbonImmutable::parse($exception->start_date),
                        'end' => CarbonImmutable::parse($exception->end_date),
                    ])
                    ->all(),
                dndEventPattern: $user->dnd_event_pattern,
                napEventPattern: $user->nap_event_pattern,
                highlightWords: array_values(array_unique($words)),
                bypassDnd: true,
                rangeStart: $rangeStart,
                rangeEnd: $rangeEnd,
                highlightClausePattern: $user->highlight_clause_pattern,
                activityClausePattern: $user->activity_clause_pattern,
                highlightSplitPattern: $user->highlight_split_pattern,
                activityLocalizations: $user->activityLocalizations->map(fn ($r) => ['pattern' => $r->pattern, 'label' => $r->label, 'icon_key' => $r->icon_key, 'color_key' => $r->color_key, 'has_capture_group' => $r->has_capture_group])->all(),
                extraHighlighted: $this->unionSlots($stays),
            );

            return response()->json([
                'events' => $result->toArray(),
                'timezone' => $user->timezone,
                ...PublicPageTheme::for($user),
            ]);
        } catch (\Throwable) {
            return response()->json(['error' => 'fetch_failed']);
        }
    }

    /**
     * Fuses overlapping VRChat slots, so time spent with several connections shows once.
     *
     * @param  list<AvailabilitySlot>  $slots  All alike apart from their times.
     * @return list<AvailabilitySlot>
     */
    private function unionSlots(array $slots): array
    {
        usort($slots, fn (AvailabilitySlot $a, AvailabilitySlot $b) => $a->start <=> $b->start);

        $merged = [];
        foreach ($slots as $slot) {
            $last = end($merged);

            if ($last === false || $slot->start->gt($last->end)) {
                $merged[] = $slot;
            } elseif ($slot->end->gt($last->end)) {
                $merged[count($merged) - 1] = new AvailabilitySlot(
                    start: $last->start,
                    end: $slot->end,
                    type: $last->type,
                    activity: $last->activity,
                    activityIcon: $last->activityIcon,
                );
            }
        }

        return array_values($merged);
    }

    /** @return array<string, mixed> */
    private function buildRow(
        string $title,
        AvailabilityResult $result,
        CarbonImmutable $bucketStart,
        CarbonImmutable $bucketEnd,
        int $days,
    ): array {
        $totalMin = $days * 1440;
        $sleepMin = $this->sumSlotMinutes($this->slotsOfType($result, 'sleep'), $bucketStart, $bucketEnd);
        $freeMin = $this->sumSlotMinutes($this->slotsOfType($result, 'free'), $bucketStart, $bucketEnd);
        $windowMin = max(0, $totalMin - $sleepMin);

        if ($windowMin === 0) {
            return [
                'title' => $title,
                'notAvail' => true,
                'sleepLabel' => '24:00', 'sleepPct' => 100, 'sleepBarPct' => 100,
                'busyLabel' => null, 'busyPct' => 0, 'busyBarPct' => 0,
                'freeLabel' => null, 'freePct' => null,
            ];
        }

        $busyMin = max(0, $windowMin - $freeMin);
        $hhmm = fn (int $m) => sprintf('%d:%02d', intdiv($m, 60), $m % 60);

        // All three percentages are shares of the whole bucket so they add up to
        // 100%; free is the remainder so rounding can't push the sum past it.
        $sleepPct = (int) round($sleepMin / $totalMin * 100);
        $busyPct = min(100 - $sleepPct, (int) round($busyMin / $totalMin * 100));
        $freePct = 100 - $sleepPct - $busyPct;

        return [
            'title' => $title,
            'notAvail' => false,
            'sleepLabel' => $hhmm($sleepMin),
            'sleepPct' => $sleepPct,
            'sleepBarPct' => $sleepPct,
            'busyLabel' => $hhmm($busyMin),
            'busyPct' => $busyPct,
            'busyBarPct' => $busyPct,
            'freeLabel' => $hhmm($freeMin),
            'freePct' => $freePct,
        ];
    }

    /**
     * "Top time spent": one entry per share link that has highlight words,
     * summing App\Domain\Calendar\AvailabilitySlot minutes matched by that
     * link's own words over the trailing TIME_SPENT_DAYS (90) days — the same matching
     * RecomputeShareLinkAvailability uses to build a viewer's own
     * highlighted blocks, just aggregated for the owner instead of encrypted
     * and cached for a viewer. No new "highlight group" concept: a share
     * link belongs to exactly one Connection (share_links.connection_id),
     * whose name is this row's label — decrypted client-side only, since
     * it's §0.1 E2EE and this method never sees its plaintext.
     *
     * @param  ParsedEvent[]  $events
     * @param  array<int, array{wake: ?string, sleep: ?string}>  $weeklyAvailability
     * @param  array{start: CarbonImmutable, end: CarbonImmutable}[]  $sleepExceptions
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>} [top 10 (minutes > 0), rest (minutes > 0), no-time-yet (minutes === 0)]
     */
    private function computeHighlightLeaderboard(
        User $user,
        array $events,
        AvailabilityService $availabilityService,
        array $weeklyAvailability,
        array $sleepExceptions,
        CarbonImmutable $rangeStart,
        CarbonImmutable $rangeEnd,
    ): array {
        $withTime = [];
        $noTime = [];

        $resolver = app(HighlightWordsResolver::class);
        $shareLinks = $user->shareLinks()->active()->with('connection.vrchatStays')->get();
        $activityLocalizations = $user->activityLocalizations->map(fn ($r) => ['pattern' => $r->pattern, 'label' => $r->label, 'icon_key' => $r->icon_key, 'color_key' => $r->color_key, 'has_capture_group' => $r->has_capture_group])->all();

        foreach ($shareLinks as $shareLink) {
            $words = $resolver->forShareLink($shareLink, $user);

            $vrchatSlots = app(VrchatStaySlots::class)->intervals($shareLink->connection, $rangeStart, $rangeEnd);

            if (empty($words) && $vrchatSlots === []) {
                continue;
            }

            $linkResult = $availabilityService->compute(
                events: $events,
                weeklyAvailability: $weeklyAvailability,
                sleepExceptions: $sleepExceptions,
                dndEventPattern: $user->dnd_event_pattern,
                napEventPattern: $user->nap_event_pattern,
                highlightWords: $words,
                bypassDnd: app(BypassDndResolver::class)->forShareLink($shareLink, $user),
                rangeStart: $rangeStart,
                rangeEnd: $rangeEnd,
                highlightClausePattern: $user->highlight_clause_pattern,
                highlightSplitPattern: $user->highlight_split_pattern,
                activityLocalizations: $activityLocalizations,
            );

            $linkHighlighted = empty($words) ? [] : $this->slotsOfType($linkResult, 'highlighted');
            $calendarEvents = $this->matchedSlotsInRange($linkHighlighted, $rangeStart, $rangeEnd);
            $vrchatEvents = array_map(fn (array $s) => [
                'start' => $s['start']->toIso8601String(),
                'end' => $s['end']->toIso8601String(),
                'tentative_start' => false,
                'tentative_end' => false,
                'activity' => null,
                'activity_label' => null,
                'highlight_words' => [],
                'summary' => null,
                'source' => 'vrchat',
            ], $vrchatSlots);
            $minutes = $this->unionMinutes(array_values(array_merge(
                array_map(fn (AvailabilitySlot $s) => ['start' => $s->start, 'end' => $s->end], $linkHighlighted),
                $vrchatSlots,
            )), $rangeStart, $rangeEnd);

            $connection = $shareLink->connection;

            $entry = [
                'share_link_id' => $shareLink->id,
                'minutes' => $minutes,
                'connection' => $connection ? ['id' => $connection->id, 'name_ciphertext' => $connection->name_ciphertext] : null,
                'events' => collect([...$calendarEvents, ...$vrchatEvents])->sortBy('start')->values()->all(),
            ];

            if ($minutes > 0) {
                $withTime[] = $entry;
            } else {
                $noTime[] = $entry;
            }
        }

        usort($withTime, fn ($a, $b) => $b['minutes'] <=> $a['minutes']);

        return [array_slice($withTime, 0, 10), array_slice($withTime, 10), $noTime];
    }

    /**
     * Whole minutes covered by the union of the given intervals within the
     * range, so calendar time and VRChat time that overlap count once.
     *
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable}>  $intervals
     */
    private function unionMinutes(array $intervals, CarbonImmutable $rangeStart, CarbonImmutable $rangeEnd): int
    {
        $clipped = [];
        foreach ($intervals as $i) {
            $start = $i['start']->max($rangeStart);
            $end = $i['end']->min($rangeEnd);
            if ($end->gt($start)) {
                $clipped[] = [$start, $end];
            }
        }

        usort($clipped, fn ($a, $b) => $a[0] <=> $b[0]);

        $minutes = 0.0;
        $curStart = null;
        $curEnd = null;
        foreach ($clipped as [$start, $end]) {
            if ($curEnd === null || $start->gt($curEnd)) {
                if ($curEnd !== null) {
                    $minutes += $curStart->diffInMinutes($curEnd);
                }
                [$curStart, $curEnd] = [$start, $end];
            } elseif ($end->gt($curEnd)) {
                $curEnd = $end;
            }
        }
        if ($curEnd !== null) {
            $minutes += $curStart->diffInMinutes($curEnd);
        }

        return (int) $minutes;
    }

    /**
     * Feeds the "highlight events" dialog: every highlighted slot for one
     * share link within the stats range, sorted chronologically. Unlike the
     * source app's own dialog — a plain substring match against raw ICS
     * event titles — this app's highlight matching is clause-based (§ see
     * HighlightMatcher's own doc comment: "with X"/one of the owner's own
     * configured activity_localizations), so there's no single raw "event name" to
     * show per match. AvailabilitySlot already carries everything the
     * /free viewer itself shows for a highlighted block (activity,
     * activity_label, tentative edges, matched words) — reusing that same
     * shape here instead of re-deriving a name keeps this dialog honest
     * about what actually matched.
     *
     * @param  AvailabilitySlot[]  $slots
     * @return array<int, array<string, mixed>>
     */
    private function matchedSlotsInRange(array $slots, CarbonImmutable $rangeStart, CarbonImmutable $rangeEnd): array
    {
        $inRange = array_values(array_filter(
            $slots,
            fn (AvailabilitySlot $slot) => $slot->end->gt($rangeStart) && $slot->start->lt($rangeEnd),
        ));

        usort($inRange, fn (AvailabilitySlot $a, AvailabilitySlot $b) => $a->start <=> $b->start);

        return array_map(fn (AvailabilitySlot $slot) => $slot->toArray() + ['summary' => $slot->summary], $inRange);
    }

    /** @return AvailabilitySlot[] */
    private function slotsOfType(AvailabilityResult $result, string $type): array
    {
        return array_values(array_filter($result->events, fn (AvailabilitySlot $s) => $s->type === $type));
    }

    /** @param  AvailabilitySlot[]  $slots */
    private function sumSlotMinutes(array $slots, CarbonImmutable $bucketStart, CarbonImmutable $bucketEnd): int
    {
        $minutes = 0;

        foreach ($slots as $slot) {
            $start = $slot->start->max($bucketStart);
            $end = $slot->end->min($bucketEnd);

            if ($end->gt($start)) {
                $minutes += $start->diffInMinutes($end);
            }
        }

        // Carbon 3's diffInMinutes() is fractional; the total is whole minutes (truncated, as the int return coerced it before).
        return (int) $minutes;
    }
}
