<script setup lang="ts">
import { ChevronLeftIcon, ChevronRightIcon, LockIcon, RotateCwIcon } from '@lucide/vue';
import AppIcon from '../../Components/AppIcon.vue';

/**
 * Vue/Inertia port of the public /free viewer. The crypto and fetch-polling
 * logic is carried over essentially unchanged from the earlier vanilla-TS
 * port — security-sensitive, already-tested code (decrypt flow, key
 * resolution for all three link types). The calendar rendering itself is
 * CalendarView.vue/AgendaView.vue/MonthView.vue, a from-WentTheNuxt port
 * (see CalendarView.vue's header comment) fed AvailabilityResult's flat,
 * tagged event list directly. CalendarView (desktop/week) and AgendaView
 * (mobile) are both always in the DOM and toggle visibility via CSS
 * breakpoint (same as the source app); MonthView replaces CalendarView
 * entirely when the owner switches to month view — AgendaView keeps
 * showing the same week regardless, since a month's worth of agenda rows
 * isn't a useful mobile view.
 */
import { Head, router, usePage } from '@inertiajs/vue3';
import OwnerOnlyAlert from '../../Components/OwnerOnlyAlert.vue';
import { clearOwnerMarkers, getOwnerMarkers } from '../../ownerMarker';
import axios from 'axios';
import { BButton, BFormSelect } from 'bootstrap-vue-next';
import {
  addDays as addDaysFns,
  addMonths,
  eachDayOfInterval,
  endOfMonth,
  startOfMonth,
  startOfWeek as startOfWeekFns,
} from 'date-fns';
import { currentLocale, loadLanguageAsync, trans } from 'laravel-vue-i18n';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { decryptString, DecryptionFailedError, deriveHighlightTokenKey } from '../../crypto';
import type { SharedPageProps } from '../../sharedPageProps';
import SiteFooter from '../../Components/SiteFooter.vue';
import SiteHeader from '../../Components/SiteHeader.vue';
import CalendarView from '../../free/CalendarView.vue';
import AgendaView from '../../free/AgendaView.vue';
import MonthView from '../../free/MonthView.vue';
import ViewErrorBoundary from '../../free/ViewErrorBoundary.vue';
import { BLOCK_ALPHA, fcalTextVars, hexToRgba, hexToRgbTriplet, yiqTextColor } from '../../free/color-utils';
import { resolveSwatchHex } from '../../free/color-palette';
import { resolveIcon } from '../../free/icon-palette';
import { useResolvedTheme } from '../../composables/useTheme';
import { rememberShareLinkToken } from '../../composables/useShareLinkToken';
import { resolveNowColorHex } from '../../free/now-color-presets';
import type { AvailabilityResponse } from '../../free/nuxt-blocks';

const props = defineProps<{
  token: string | null;
  /** False for a bare /free visit or a token that doesn't resolve to any share link — see ShareLinkController::render()'s doc comment. */
  linkFound: boolean;
  ownerName: string | null;
  /** The linked Discord/VRChat account the owner chose to show for this link; null shows nobody. */
  identity: { provider: string; name: string; username: string | null; picture_url: string | null } | null;
  pageTitle: string | null;
  locale: string;
  textDirection: 'ltr' | 'rtl';
  /** 0=Sunday..6=Saturday, owner-configurable (Settings), default Monday. */
  weekStart: number;
  colors: {
    accent: string | null;
    secondary: string | null;
    free: string | null;
    busy: string | null;
    work: string | null;
    school: string | null;
    public: string | null;
    sleep: string | null;
    highlighted: string | null;
    now: string | null;
  };
  icons: {
    free: string | null;
    busy: string | null;
    work: string | null;
    school: string | null;
    public: string | null;
    sleep: string | null;
    highlighted: string | null;
  };
}>();

// Runs before SiteFooter's own setup (child components mount after this
// component's setup body finishes), so its "Create your own calendar" link
// already sees this on this very page, not just after navigating away. Only
// the token is stored: the invite itself is created if the link is clicked.
if (props.linkFound && props.token) rememberShareLinkToken(props.token);

const resolvedTheme = useResolvedTheme();

const rootStyle = computed(() => {
  const theme = resolvedTheme.value;
  const accent = resolveSwatchHex(props.colors.accent, 'accent', theme);
  const secondary = resolveSwatchHex(props.colors.secondary, 'secondary', theme);
  const free = resolveSwatchHex(props.colors.free, 'free', theme);
  const busy = resolveSwatchHex(props.colors.busy, 'busy', theme);
  const work = resolveSwatchHex(props.colors.work, 'work', theme);
  const school = resolveSwatchHex(props.colors.school, 'school', theme);
  const publicColor = resolveSwatchHex(props.colors.public, 'public', theme);
  const sleep = resolveSwatchHex(props.colors.sleep, 'sleep', theme);
  const highlighted = resolveSwatchHex(props.colors.highlighted, 'highlighted', theme);
  const alpha = BLOCK_ALPHA[theme];

  return {
    '--app-accent': accent,
    '--app-accent-rgb': hexToRgbTriplet(accent),
    '--app-accent-text': yiqTextColor(accent),
    '--app-text-muted': secondary,
    '--app-color-free': hexToRgba(free, alpha.free),
    '--app-hue-free': free,
    '--app-color-busy': hexToRgba(busy, alpha.busy),
    '--app-color-work': hexToRgba(work, alpha.work),
    '--app-hue-work': work,
    '--app-color-school': hexToRgba(school, alpha.school),
    '--app-hue-school': school,
    '--app-color-public': hexToRgba(publicColor, alpha.public),
    '--app-hue-public': publicColor,
    '--app-color-sleep': hexToRgba(sleep, alpha.sleep),
    '--app-hue-sleep': sleep,
    '--app-color-highlighted': hexToRgba(highlighted, alpha.highlighted),
    '--app-hue-highlighted': highlighted,
    '--app-color-now': resolveNowColorHex(props.colors.now, theme),
    ...fcalTextVars(),
  };
});

// Icon shape doesn't vary by theme (only the block's own text color does,
// already handled by rootStyle above) — a flat, non-theme-reactive
// resolution, unlike rootStyle's color computed.
const resolvedIcons = computed(() => ({
  free: resolveIcon(props.icons.free, 'free'),
  busy: resolveIcon(props.icons.busy, 'busy'),
  work: resolveIcon(props.icons.work, 'work'),
  school: resolveIcon(props.icons.school, 'school'),
  public: resolveIcon(props.icons.public, 'public'),
  sleep: resolveIcon(props.icons.sleep, 'sleep'),
  highlighted: resolveIcon(props.icons.highlighted, 'highlighted'),
}));

class LinkExpiredError extends Error {
}

/** The owner hasn't set a calendar URL — nothing will ever compute for this link until they do, so this is a terminal state, not "still loading." */
class CalendarUnconfiguredError extends Error {
}

interface ApiResponse {
  status: 'pending' | 'ready' | 'unconfigured';
  ciphertext?: string;
  computed_range_start?: string;
  computed_range_end?: string;
  stale?: boolean;
  /** When the cached result was computed — changes only when a recompute actually lands. */
  computed_at?: string;
  timezone: string;
  /** False when the owner has never set a timezone — `timezone` above is still a valid IANA zone (defaults to 'UTC'), but that's a guess, not a real comparison point, so the match/offset note is suppressed rather than shown against it. */
  timezone_configured: boolean;
}

const showError = ref(false);

// ── Reactive UI state ───────────────────────────────────────────────
const showExpired = ref(false);
const showStatus = ref(true);
const statusText = ref(trans('free.loading'));
const showCalendar = ref(false);

const availability = ref<AvailabilityResponse>({ events: [] });
// End of the computed range (server-side lookahead) — nothing past it exists, so Next stops here.
const rangeEnd = ref<Date | null>(null);

function parseViewParam(): 'week' | 'month' {
  return new URLSearchParams(location.search).get('view') === 'month' ? 'month' : 'week';
}

/**
 * anchorDate is a real date (never earlier than today) that both view modes
 * derive their period from via snapToPeriodStart — it is NOT itself snapped
 * to a period start when switching views. Snapping on a view switch used to
 * move it to the 1st of the month (month mode) and then back to a week
 * start that could precede the current week ("week → month → week lands in
 * the past"). Keeping the date unchanged on a switch, and in the `at` URL
 * param, makes that impossible. Only prev/next navigation snaps (so
 * addMonths() can't drift, e.g. Jan 31 → Feb 28 → Mar 28), and it clamps
 * the result back up to today so the anchor never falls into the past.
 */
function snapToPeriodStart(date: Date, mode: 'week' | 'month', weekStart: number): Date {
  return mode === 'month'
    ? startOfMonth(date)
    : startOfWeekFns(date, { weekStartsOn: weekStart as 0 | 1 | 2 | 3 | 4 | 5 | 6 });
}

// A bookmarked/shared URL with a stale `at` from before today is clamped
// back to today rather than honored — same reasoning as goPrev's isAtStart
// guard below: this viewer should never land on a week/month that's
// entirely in the past.
function parseAtParam(): Date | null {
  const at = new URLSearchParams(location.search).get('at');
  if (!at || !/^\d{4}-\d{2}-\d{2}$/.test(at)) return null;
  const [y, m, d] = at.split('-').map(Number);
  const parsed = new Date(y, m - 1, d);
  const today = new Date();
  today.setHours(0, 0, 0, 0);

  // Any day before today (even within the current week/month) falls back to today.
  return parsed < today ? null : parsed;
}

const viewMode = ref<'week' | 'month'>(parseViewParam());
const anchorDate = ref(parseAtParam() ?? new Date());

function formatDateParam(d: Date): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function updateUrl(): void {
  const params = new URLSearchParams(location.search);
  params.set('view', viewMode.value);
  params.set('at', formatDateParam(anchorDate.value));
  history.replaceState(null, '', `${location.pathname}?${params.toString()}${location.hash}`);
}

// The week AgendaView (mobile) always shows, regardless of viewMode.
const weekDays = computed(() => {
  const weekStart = startOfWeekFns(anchorDate.value, { weekStartsOn: props.weekStart as 0 | 1 | 2 | 3 | 4 | 5 | 6 });
  return Array.from({ length: 7 }, (_, i) => addDaysFns(weekStart, i));
});

const monthDays = computed(() => eachDayOfInterval({
  start: startOfMonth(anchorDate.value),
  end: endOfMonth(anchorDate.value),
}));

// CalendarView/MonthView (desktop) switch between the two based on viewMode.
const visibleDays = computed(() => (viewMode.value === 'week' ? weekDays.value : monthDays.value));

// toLocaleDateString(undefined, ...) uses the *browser's* own language
// setting, not this page's locale — on the hu path that silently kept
// rendering this label in whatever language the viewer's browser/OS
// happened to be in, same class of bug as app.ts's boot-locale fix.
// Intl's BCP-47 tags don't take laravel-vue-i18n's bare 'hu'/'en' as-is.
const intlLocaleTag = computed(() => (currentLocale.value === 'hu' ? 'hu-HU' : 'en-US'));

const navLabel = computed(() => {
  const tag = intlLocaleTag.value;
  if (viewMode.value === 'month') {
    return anchorDate.value.toLocaleDateString(tag, { month: 'long', year: 'numeric' });
  }
  const start = weekDays.value[0]!;
  const end = weekDays.value[6]!;
  return `${start.toLocaleDateString(tag, {
    month: 'short',
    day: 'numeric',
  })} – ${end.toLocaleDateString(tag, { month: 'short', day: 'numeric', year: 'numeric' })}`;
});

const hasAnyFreeTime = computed(() => availability.value.events.some(e => e.type === 'free'));

const now = ref(new Date());
const currentTimePct = computed(() => ((now.value.getHours() * 60 + now.value.getMinutes()) / 1440) * 100);

// Never navigable earlier than the week/month containing "now" — a viewer
// has no reason to browse a friend's already-elapsed availability, and this
// is what actually prevents the Prev button (and a hand-edited `at` URL,
// via parseAtParam above) from going back into the past.
const isAtStart = computed(() => (viewMode.value === 'month'
  ? startOfMonth(anchorDate.value).getTime() <= startOfMonth(now.value).getTime()
  : startOfWeekFns(anchorDate.value, { weekStartsOn: props.weekStart as 0 | 1 | 2 | 3 | 4 | 5 | 6 }).getTime()
    <= startOfWeekFns(now.value, { weekStartsOn: props.weekStart as 0 | 1 | 2 | 3 | 4 | 5 | 6 }).getTime()));

// Mirror of isAtStart: Next is disabled once the following week/month would
// begin at or after the end of the computed range, so a viewer can't page
// into periods the server never computed.
const isAtEnd = computed(() => {
  if (rangeEnd.value === null) return false;
  const nextStart = viewMode.value === 'month'
    ? addMonths(startOfMonth(anchorDate.value), 1)
    : addDaysFns(startOfWeekFns(anchorDate.value, { weekStartsOn: props.weekStart as 0 | 1 | 2 | 3 | 4 | 5 | 6 }), 7);
  return nextStart.getTime() >= rangeEnd.value.getTime();
});

/** Snap to the current period's start, move one period, and never land before today. */
function shiftPeriod(direction: 1 | -1): Date {
  const start = snapToPeriodStart(anchorDate.value, viewMode.value, props.weekStart);
  const shifted = viewMode.value === 'week' ? addDaysFns(start, 7 * direction) : addMonths(start, direction);
  const today = new Date();

  return shifted < today ? today : shifted;
}

function goPrev(): void {
  if (isAtStart.value) return;
  anchorDate.value = shiftPeriod(-1);
  updateUrl();
}

function goNext(): void {
  if (isAtEnd.value) return;
  anchorDate.value = shiftPeriod(1);
  updateUrl();
}

function goToday(): void {
  anchorDate.value = new Date();
  updateUrl();
}

// Switching views deliberately leaves anchorDate (and the `at` param)
// untouched — see the anchorDate doc comment above.
function setViewWeek(): void {
  viewMode.value = 'week';
  updateUrl();
}

function setViewMonth(): void {
  viewMode.value = 'month';
  updateUrl();
}

function onWeekClick(day: Date): void {
  anchorDate.value = day;
  viewMode.value = 'week';
  updateUrl();
}

// ── Timezone comparison ─────────────────────────────────────────────

interface VisitorTimezoneOption {
  timezone: string;
  count: number;
}

interface VisitorLocaleOption {
  locale: string;
  count: number;
}

/** The viewer's own browser-reported timezone never changes over the page's lifetime, so this is read once, not reactively. */
const viewerBrowserTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone;

/** Set by boot() once the owner's configured timezone is known. */
const ownerTimezoneInfo = ref<{ timezone: string; timezoneConfigured: boolean } | null>(null);

/**
 * Set true by recordVisit() only when its POST comes back 202 — i.e. this
 * view *is* the owner previewing their own link (see
 * ShareLinkVisitController::store). Distinct from
 * `visitorTimezoneOptions.length > 0` because an owner preview with zero
 * recorded visits still needs to fall on the "nothing verified yet" branch
 * below, not silently fall back to comparing the owner's own browser
 * timezone against itself.
 */
const isOwnerPreview = ref(false);
/** Only ever sent to the owner (the visit endpoint's 202): which connection this link is for. */
const ownerConnectionId = ref<string | null>(null);

/** The header picture no longer loads: the owner's own sync refreshes it (viewers never get here with an id). */
async function onAvatarError(): Promise<void> {
  if (!ownerConnectionId.value || !props.identity) return;

  const { syncOnBrokenAvatar } = await import('../../dashboard/useAvatarAutoSync');
  if (await syncOnBrokenAvatar(ownerConnectionId.value, props.identity.provider)) router.reload({ only: ['identity'] });
}

/**
 * Only ever populated when isOwnerPreview is true — every distinct real
 * visitor timezone recorded for this link, with view counts, most-viewed
 * first.
 */
const visitorTimezoneOptions = ref<VisitorTimezoneOption[]>([]);

/** Bound to the owner-only picker below the calendar's timezone note. */
const selectedVisitorTimezone = ref<string | null>(null);

/**
 * Same as visitorTimezoneOptions, but for locale — purely informational
 * (there's no comparison/"match" note for locale), so this is just
 * displayed, never picked from.
 */
const visitorLocaleOptions = ref<VisitorLocaleOption[]>([]);

/**
 * Owner-only, client-side-only toggle (see the alert banner in the
 * template) — lets the owner see this page the way an ordinary visitor
 * would: the timezone-comparison picker, visitor-locales note, and
 * refresh button all disappear. The timezone stays whichever recorded
 * visitor timezone was last selected (see selectedVisitorTimezone), so
 * "as a visitor" still means as one of the link's real past visitors, not
 * as the owner's own browser. Never persisted — it's a per-view "preview
 * as a stranger" toggle, not a setting.
 */
const ownerCustomizationsEnabled = ref(true);

/** True while the owner preview's own customizations are actually showing — i.e. this *is* the owner's preview, and they haven't toggled it off. */
const showOwnerCustomizations = computed(() => isOwnerPreview.value && ownerCustomizationsEnabled.value);

/* Admin-only strings (owner banner, refresh button, visitor-locale/timezone notes) are deliberately plain English, never translated, whatever language the view is in. */

/** True while the owner is previewing "as a visitor" (customizations toggled off). */
const previewingAsVisitor = computed(() => isOwnerPreview.value && !ownerCustomizationsEnabled.value);

const supportedLocaleCodes = usePage<SharedPageProps>().props.locales.map((l) => l.code);

/**
 * The page language while previewing as a visitor: the most-viewed recorded
 * visitor locale (e.g. "hu-HU" -> "hu") that the app actually supports, else
 * the page's own locale. Only the client-side translations change; the
 * server-rendered title and URL stay as they were.
 */
const effectiveLocale = computed(() => {
  if (!previewingAsVisitor.value) return props.locale;
  for (const option of visitorLocaleOptions.value) {
    const base = option.locale.split(/[-_]/)[0].toLowerCase();
    if (supportedLocaleCodes.includes(base)) return base;
  }
  return props.locale;
});

const effectiveTextDirection = computed(() => (
  effectiveLocale.value === props.locale ? props.textDirection : (['ar', 'he'].includes(effectiveLocale.value) ? 'rtl' : 'ltr')
));

watch(effectiveLocale, (code) => {
  loadLanguageAsync(code).catch((e) => console.error(e));
});

/**
 * The timezone both the calendar grid and the offset note are computed
 * against. For an ordinary (non-owner) viewer, always the viewer's own
 * browser timezone. For the owner previewing their own link (with
 * customizations on or off), only a real, previously-recorded visitor
 * timezone — never the owner's own browser timezone, which would trivially
 * always "match" and tell the owner nothing; null (no note) until one has
 * been recorded.
 */
const comparisonTimezone = computed(() => (isOwnerPreview.value ? selectedVisitorTimezone.value : viewerBrowserTimezone));

/**
 * The timezone the calendar grid renders in. An ordinary viewer always gets
 * their own browser timezone (as the "Times shown in your local time" note
 * promises). The owner previewing their own link sees their own calendar's
 * configured timezone in the owner view (customizations on), and the
 * recorded visitor timezone picked for the offset note when previewing
 * "as a visitor" (customizations off), so they see what that visitor sees.
 * Either falls back to the browser timezone when there's nothing better —
 * the owner never configured one, or no visit has been recorded yet. The
 * computed slots are fixed instants, so this only changes which hours the
 * columns/labels line up with.
 */
const timezone = computed(() => {
  if (!isOwnerPreview.value) return viewerBrowserTimezone;
  if (showOwnerCustomizations.value) {
    const owner = ownerTimezoneInfo.value;
    return owner?.timezoneConfigured ? owner.timezone : viewerBrowserTimezone;
  }
  return comparisonTimezone.value ?? viewerBrowserTimezone;
});

const timezoneOffsetNote = computed(() => {
  const info = ownerTimezoneInfo.value;
  if (info === null || !info.timezoneConfigured || comparisonTimezone.value === null) {
    return '';
  }

  // getTimezoneOffsetMinutes is east-positive (UTC+2 → +120), so a positive
  // difference means the visitor's clock is ahead of the owner's.
  const now = new Date();
  const diffMinutes = getTimezoneOffsetMinutes(now, comparisonTimezone.value) - getTimezoneOffsetMinutes(now, info.timezone);

  if (diffMinutes === 0) {
    return trans('free.timezoneMatch');
  }

  const abs = Math.abs(diffMinutes);
  const hours = Math.floor(abs / 60);
  const minutes = abs % 60;
  const offset = `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`;
  const visitorAhead = diffMinutes > 0;

  // The owner view talks about the visitor ("Your friend is ..."), anyone
  // else (a real visitor, or the owner previewing as one) is addressed as
  // the visitor ("You are ...").
  if (showOwnerCustomizations.value) {
    return trans(visitorAhead ? 'free.timezoneFriendAhead' : 'free.timezoneFriendBehind', { offset });
  }
  return trans(visitorAhead ? 'free.timezoneAhead' : 'free.timezoneBehind', { offset });
});

function getTimezoneOffsetMinutes(date: Date, timeZone: string): number {
  const dtf = new Intl.DateTimeFormat('en-US', {
    timeZone,
    hourCycle: 'h23',
    year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit',
  });
  const parts = Object.fromEntries(dtf.formatToParts(date).map((p) => [p.type, p.value]));
  const asUtc = Date.UTC(
    Number(parts.year), Number(parts.month) - 1, Number(parts.day),
    Number(parts.hour), Number(parts.minute), Number(parts.second),
  );
  return (asUtc - date.getTime()) / 60000;
}

// ── Decryption ───────────────────────────────────────────────────────

/**
 * Every share link's key derives deterministically from its own URL token
 * — see HighlightTokenKey. Only ever called when linkFound is true (see
 * boot()'s early return above), so token is guaranteed non-null here even
 * though its prop type stays nullable for the no-link-found case.
 */
function resolveContentKey(): Promise<CryptoKey> {
  return deriveHighlightTokenKey(props.token!);
}

/**
 * A stale 'ready' response means the server has already dispatched a
 * recompute — keep waiting (up to REFRESH_POLL_TIMEOUT_MS) for the fresh
 * result instead of rendering old data, then fall back to the stale one if
 * the recompute never lands (e.g. the owner's feed is down).
 */
async function fetchWithPolling(): Promise<ApiResponse> {
  const staleDeadline = Date.now() + REFRESH_POLL_TIMEOUT_MS;
  let lastStale: ApiResponse | null = null;

  for (; ;) {
    const res = await fetch(`/api/share/${encodeURIComponent(props.token!)}`, {
      headers: { Accept: 'application/json' },
    });

    if (res.status === 401) {
      throw new LinkExpiredError();
    }

    if (!res.ok) {
      throw new Error(`Request failed: ${res.status}`);
    }

    const data: ApiResponse = await res.json();

    if (data.status === 'ready') {
      if (!data.stale) {
        return data;
      }

      lastStale = data;
      if (Date.now() >= staleDeadline) {
        return lastStale;
      }

      await new Promise((r) => setTimeout(r, REFRESH_POLL_INTERVAL_MS));
      continue;
    }

    if (data.status === 'unconfigured') {
      throw new CalendarUnconfiguredError();
    }

    statusText.value = trans('free.fetchingCalendar');
    await new Promise((r) => setTimeout(r, 2000));
  }
}

// ── Bootstrap ────────────────────────────────────────────────────────

/** computed_at of the result currently on screen — forceRefresh() waits for this to change. */
const appliedComputedAt = ref<string | null>(null);

/** Shared by boot() and the owner's forceRefresh() poll below — decrypts and applies a 'ready' response, without touching the loading/error UI state either of those two callers manage differently. */
async function applyReadyResponse(response: ApiResponse): Promise<void> {
  appliedComputedAt.value = response.computed_at ?? null;
  ownerTimezoneInfo.value = { timezone: response.timezone, timezoneConfigured: response.timezone_configured };

  const key = await resolveContentKey();
  const plaintext = await decryptString(key, response.ciphertext!);
  availability.value = JSON.parse(plaintext) as AvailabilityResponse;
  rangeEnd.value = response.computed_range_end ? new Date(response.computed_range_end) : null;

  // A bookmarked/hand-edited `at` past the computed range is pulled back to
  // the last period that has data (the one containing the range's final
  // instant) — same idea as parseAtParam's clamp at the start side.
  if (rangeEnd.value !== null) {
    const lastPeriod = snapToPeriodStart(new Date(rangeEnd.value.getTime() - 1), viewMode.value, props.weekStart);
    if (snapToPeriodStart(anchorDate.value, viewMode.value, props.weekStart) > lastPeriod) {
      anchorDate.value = lastPeriod;
      updateUrl();
    }
  }
}

async function boot(): Promise<void> {
  // No share link to fetch at all (a bare /free visit, or a token that
  // never resolved — see ShareLinkController::render()'s doc comment) —
  // show the expired state directly rather than round-tripping to
  // /api/share/{token}, which would only ever 404 for a token this app
  // never even looked up.
  if (!props.linkFound) {
    showExpired.value = true;
    return;
  }

  showCalendar.value = true;
  showStatus.value = true;
  statusText.value = trans('free.loading');

  try {
    const response = await fetchWithPolling();
    await applyReadyResponse(response);
    showStatus.value = false;
  } catch (error) {
    if (error instanceof LinkExpiredError) {
      showExpired.value = true;
      return;
    }

    showCalendar.value = false;
    showStatus.value = true;
    showError.value = true;
    statusText.value = error instanceof CalendarUnconfiguredError
      ? trans('free.unconfigured')
      : error instanceof DecryptionFailedError
        ? trans('free.decryptFailed')
        : trans('free.loadFailed');
  }
}

/**
 * Fire-and-forget page-view record — timestamp plus the viewer's own
 * browser-reported IANA timezone and locale, so the owner can eyeball
 * timezone/locale spread across a link's viewers from the dashboard. Never
 * blocks/affects the calendar view itself: swallows its own errors.
 *
 * When the response comes back 202 (see ShareLinkVisitController::store),
 * this *is* the owner previewing their own link — its body carries every
 * distinct real visitor timezone recorded for this link instead, which
 * comparisonTimezone/timezoneOffsetNote above react to directly. The
 * highest-viewed one is selected by default; the picker in the template
 * (v-model="selectedVisitorTimezone") lets the owner override that.
 */
/** Whether this browser still holds an owner marker — drives the "clear marker" button. */
const hasOwnerMarker = ref(getOwnerMarkers().length > 0);

function clearMarker(): void {
  clearOwnerMarkers();
  hasOwnerMarker.value = false;
}

async function recordVisit(): Promise<void> {
  if (!props.linkFound || !props.token) return;

  try {
    const response = await axios.post(`/api/share/${props.token}/visits`, {
      timezone: viewerBrowserTimezone,
      locale: Intl.DateTimeFormat().resolvedOptions().locale,
      owner_markers: getOwnerMarkers(),
    });

    if (response.status === 202) {
      isOwnerPreview.value = true;
      ownerConnectionId.value = response.data.connection_id ?? null;
      const options: VisitorTimezoneOption[] = response.data.visitor_timezones ?? [];
      visitorTimezoneOptions.value = options;
      selectedVisitorTimezone.value = options[0]?.timezone ?? null;
      visitorLocaleOptions.value = response.data.visitor_locales ?? [];
    }
  } catch (error) {
    console.error(error);
  }
}

// ── Owner-only: force a cache refresh ───────────────────────────────

/** True while a forceRefresh() dispatch is in flight and its poll loop below is waiting for the recompute to land. */
const refreshing = ref(false);
/** Set on a 429 (still within the cache window) or a poll timeout — cleared on the next attempt. */
const refreshMessage = ref('');

/** How long POST /refresh's own poll loop waits for the recomputed result before giving up — comfortably longer than a real ICS fetch+parse ever takes. */
const REFRESH_POLL_TIMEOUT_MS = 60_000;
const REFRESH_POLL_INTERVAL_MS = 2_000;

/**
 * Polls the ordinary GET endpoint until a non-stale result lands (the
 * recompute dispatched by show() or refresh() finished), applying it in
 * place. Returns false if REFRESH_POLL_TIMEOUT_MS elapses first.
 */
async function pollUntilFresh(previousComputedAt: string | null): Promise<boolean> {
  const deadline = Date.now() + REFRESH_POLL_TIMEOUT_MS;
  while (Date.now() < deadline) {
    await new Promise((r) => setTimeout(r, REFRESH_POLL_INTERVAL_MS));

    const res = await fetch(`/api/share/${encodeURIComponent(props.token!)}`, {
      headers: { Accept: 'application/json' },
      cache: 'no-store',
    });

    if (res.ok) {
      const data: ApiResponse = await res.json();
      // Not fresh-vs-stale alone: right after a manual refresh the OLD cache is
      // usually still within its TTL, so it must also differ from what's shown.
      if (data.status === 'ready' && !data.stale && data.computed_at !== previousComputedAt) {
        await applyReadyResponse(data);
        return true;
      }
    }
  }

  return false;
}

/**
 * Lets the owner force a recompute from their own preview instead of
 * waiting out the server's cache TTL — e.g. right after adding a calendar
 * event they want to see reflected immediately. The server itself rejects
 * this with 429 if it was already granted within the cache window (see
 * ShareLinkAvailabilityController::refresh()); this only ever dispatches
 * once per click, then polls the ordinary GET endpoint until the
 * recomputed (non-stale) result lands, applying it in place without
 * disturbing the rest of the page.
 */
async function forceRefresh(): Promise<void> {
  if (!props.token || refreshing.value) return;

  refreshing.value = true;
  refreshMessage.value = '';
  const previousComputedAt = appliedComputedAt.value;

  try {
    // validateStatus: true — 429 (still within the cache window) and 422
    // (calendar unconfigured) are expected, meaningful responses here, not
    // failures to throw past.
    const response = await axios.post(`/api/share/${props.token}/refresh`, undefined, {
      validateStatus: () => true,
    });

    if (response.status !== 200) {
      refreshMessage.value = response.status === 429
        ? `You can refresh again in about ${Math.max(1, Math.ceil((response.data.retry_after_seconds ?? 0) / 60))} minute(s).`
        : 'Couldn\'t refresh right now — please try again.';
      return;
    }

    if (await pollUntilFresh(previousComputedAt)) return;

    refreshMessage.value = 'This is taking longer than expected — check back in a bit.';
  } catch (error) {
    console.error(error);
    refreshMessage.value = 'Couldn\'t refresh right now — please try again.';
  } finally {
    refreshing.value = false;
  }
}

onMounted(() => {
  // /free vs /hu/free decides the whole page's language, not just pageTitle
  // — block labels, durations, date-fns weekday/month names all react to
  // this too (CalendarView.vue/AgendaView.vue/MonthView.vue already key off
  // laravel-vue-i18n's currentLocale). app.ts already installs i18nVue with
  // this exact page's own locale at boot, so loadLanguageAsync here is
  // normally a same-language no-op — kept as a defensive fire-and-forget in
  // case this component is ever reached without a full page load.
  if (props.locale !== 'en') {
    loadLanguageAsync(props.locale).catch((e) => console.error(e));
  }

  boot();
  recordVisit();
  const timer = setInterval(() => {
    now.value = new Date();
  }, 30_000);
  onUnmounted(() => clearInterval(timer));
});
</script>

<template>
  <Head :title="pageTitle ?? $t('free.linkExpiredTitle')" />

  <div class="wtf-backdrop" :style="rootStyle" :dir="effectiveTextDirection">
    <SiteHeader :identity="identity" @avatar-error="onAvatarError" :as-visitor="previewingAsVisitor" :locale-override="previewingAsVisitor ? effectiveLocale : undefined" />

    <div class="wtf-page-content container py-4">
      <div class="card mx-auto" style="max-width: 60rem;">
        <div class="card-body p-4">
          <template v-if="linkFound">
            <h1 class="mb-1 text-center">{{ pageTitle }}</h1>

            <OwnerOnlyAlert
              :is-owner-preview="isOwnerPreview"
              :has-owner-marker="hasOwnerMarker"
              v-model:owner-customizations-enabled="ownerCustomizationsEnabled"
              @clear-marker="clearMarker"
            />

            <p class="small text-center text-muted mt-n2 mb-3">
              <!-- Owner-only, purely informational — no picker, since there's
                   no "match" concept for locale the way there is for a
                   timezone offset. -->
              <template v-if="showOwnerCustomizations && visitorLocaleOptions.length">
                {{ 'Visitor locales seen:' }}
                {{ visitorLocaleOptions.map((o) => `${o.locale} (${o.count})`).join(', ') }}
              </template>
              <template v-else>
                {{ $t('free.timezoneLocalNote') }}
              </template>
              <span v-if="timezoneOffsetNote"> &bull; {{ timezoneOffsetNote }}</span>
            </p>

            <!-- Owner-only: shown when recordVisit()'s 202 response carries
                 more than one distinct recorded visitor timezone to choose
                 between — a single option is just used directly (see
                 recordVisit()), no picker needed. -->
            <div v-if="showOwnerCustomizations && visitorTimezoneOptions.length > 1" class="d-flex justify-content-center mb-3">
              <BFormSelect
                v-model="selectedVisitorTimezone"
                size="sm"
                style="max-width: 24rem;"
                :aria-label="'Compare against a real visitor\'s timezone'"
              >
                <template #first>
                  <option :value="null" disabled>{{ 'Compare against a real visitor\'s timezone' }}</option>
                </template>
                <option v-for="option in visitorTimezoneOptions" :key="option.timezone" :value="option.timezone">
                  {{ option.timezone }} ({{ option.count }} {{ option.count === 1 ? 'view' : 'views' }})
                </option>
              </BFormSelect>
            </div>

            <!-- Owner-only: same signal as the picker above. -->
            <div v-if="showOwnerCustomizations" class="d-flex flex-column align-items-center mb-3" style="gap: 0.25rem;">
              <BButton variant="outline-secondary" size="sm" :disabled="refreshing" @click="forceRefresh">
                <AppIcon :icon="RotateCwIcon" :spin="refreshing" class="me-2" />
                {{ refreshing ? 'Refreshing…' : 'Refresh now' }}
              </BButton>
              <span v-if="refreshMessage" class="small text-muted">{{ refreshMessage }}</span>
            </div>

            <p v-if="!showOwnerCustomizations" class="small text-center text-warning mb-3">
          <AppIcon :icon="LockIcon" class="me-2" />{{ $t('free.personalizedWarning') }}
            </p>
          </template>

          <div v-if="showExpired" class="text-center py-5">
            <h2 class="h4 mb-3">{{ $t('free.linkExpiredTitle') }}</h2>
            <p class="mb-0 text-muted">{{ $t('free.linkExpiredBody') }}</p>
          </div>

          <div v-else>
            <div
              class="d-flex flex-wrap align-items-center justify-content-between mb-3"
              style="gap: 0.5rem;"
            >
              <div class="d-flex flex-wrap align-items-center justify-content-center">
                <BButton
                  variant="outline-secondary"
                  size="sm"
                  :aria-label="viewMode === 'month' ? $t('free.prevMonth') : $t('free.prevWeek')"
                  :disabled="isAtStart"
                  @click="goPrev"
                ><AppIcon :icon="ChevronLeftIcon" /></BButton>
                <span class="fw-bold text-center" style="min-width: 12rem;">{{ navLabel }}</span>
                <BButton
                  variant="outline-secondary"
                  size="sm"
                  :aria-label="viewMode === 'month' ? $t('free.nextMonth') : $t('free.nextWeek')"
                  :disabled="isAtEnd"
                  @click="goNext"
                ><AppIcon :icon="ChevronRightIcon" /></BButton>
                <BButton variant="secondary" size="sm" class="ms-2" :disabled="isAtStart" @click="goToday">{{ $t('free.today') }}</BButton>
              </div>
              <div class="btn-group ms-2" role="group">
                <BButton
                  size="sm"
                  :variant="viewMode === 'month' ? 'secondary' : 'outline-secondary'"
                  @click="setViewMonth"
                >
                  {{ $t('free.monthView') }}
                </BButton>
                <BButton
                  size="sm"
                  :variant="viewMode === 'week' ? 'secondary' : 'outline-secondary'"
                  @click="setViewWeek"
                >
                  {{ $t('free.weekView') }}
                </BButton>
              </div>
            </div>

            <div v-if="!showCalendar" class="text-center text-muted py-5">
              <span>{{ statusText }}</span>
            </div>

            <template v-else>
              <p v-if="showStatus" class="small text-center text-muted mb-2">
                <span
                  class="spinner-border spinner-border-sm me-2"
                  role="status"
                  aria-hidden="true"
                ></span>{{ statusText }}
              </p>

              <div class="wtf-desktop-only">
                <ViewErrorBoundary label="calendar">
                <CalendarView
                  v-if="viewMode === 'week'"
                  :visible-days="visibleDays"
                  :events="availability.events"
                  :icons="resolvedIcons"
                  :pending="showStatus"
                  :has-error="showError"
                  :has-any-free-time="hasAnyFreeTime"
                  :timezone="timezone"
                  :show-blocks="true"
                  :show-current-time="true"
                  :current-time-pct="currentTimePct"
                  :hidden-from="rangeEnd"
                />
                <MonthView
                  v-else
                  :days="visibleDays"
                  :events="availability.events"
                  :pending="showStatus"
                  :has-error="showError"
                  :has-any-free-time="hasAnyFreeTime"
                  :timezone="timezone"
                  :show-blocks="true"
                  :show-current-time="true"
                  :current-time-pct="currentTimePct"
                  :hidden-from="rangeEnd"
                  :week-start="props.weekStart"
                  @week-click="onWeekClick"
                />
                </ViewErrorBoundary>
              </div>
              <ViewErrorBoundary label="agenda">
              <AgendaView
                :days="weekDays"
                :events="availability.events"
                :icons="resolvedIcons"
                :pending="showStatus"
                :has-error="showError"
                :timezone="timezone"
                :show-blocks="true"
                :show-current-time="true"
                :current-time-pct="currentTimePct"
                :hidden-from="rangeEnd"
              />
              </ViewErrorBoundary>
            </template>
          </div>
        </div>
      </div>
    </div>

    <SiteFooter/>
  </div>
</template>
