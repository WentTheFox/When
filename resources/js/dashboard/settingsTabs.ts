/**
 * Tabs of the Settings page and their URL, so a reload (or a link) reopens
 * the same one:
 *
 *   ?tab=external      the tab itself (Calendar is the default and is omitted)
 *   #share-links       an element id: the tab holding it opens and it scrolls into view
 *
 * The older `#tab=external` form is still understood, and so are the names of the four tabs that were merged
 * into External connections (`vrchat`, `discord`, `telegram`, `steam`: the OAuth callbacks still redirect to
 * `?tab=discord`), see LEGACY_TABS.
 *
 * Element-id links already exist (the "Choose one below" links between cards, a
 * link from the custom attributes panel), and a link into a card that sits in a
 * hidden tab needs the tab to open first, hence tabForAnchor.
 */

/** One tab per settings section (each is its own form with its own Save). */
export const SETTINGS_TABS = {
  calendar: 'settings-tab-calendar',
  availability: 'settings-tab-availability',
  sleep: 'settings-tab-sleep',
  matching: 'settings-tab-matching',
  activities: 'settings-tab-activities',
  sharing: 'settings-tab-sharing',
  connections: 'settings-tab-connections',
  external: 'settings-tab-external',
  public: 'settings-tab-public',
} as const;

export type SettingsTabName = keyof typeof SETTINGS_TABS;

const DEFAULT_TAB: SettingsTabName = 'calendar';

/** Element ids reachable by a link, and the tab that holds each. */
const ANCHOR_TABS: Record<string, SettingsTabName> = {
  calendar_url: 'calendar',
  calendar_parsing_mode: 'calendar',
  timezone: 'calendar',
  week_start: 'calendar',
  'share-links': 'sharing',
  'highlight-tokens': 'sharing',
  'bypass-dnd': 'sharing',
  connections: 'connections',
  'alternative-names': 'connections',
  vrchat: 'external',
  'vrchat-user-id': 'external',
  'vrchat-friends': 'external',
  discord: 'external',
  'discord-user-id': 'external',
  telegram: 'external',
  'telegram-user-id': 'external',
  steam: 'external',
  'steam-user-id': 'external',
  public_page_title: 'public',
};

/** Tab names that no longer exist on their own: they all open External connections now. */
const LEGACY_TABS = ['vrchat', 'discord', 'telegram', 'steam'];

/** Maps a legacy tab name to its current one; anything else is returned as is. */
function normalizeTab(value: string | null | undefined): string | null | undefined {
  return value && LEGACY_TABS.includes(value) ? 'external' : value;
}

export function isSettingsTab(value: string | null | undefined): value is SettingsTabName {
  return !!value && Object.prototype.hasOwnProperty.call(SETTINGS_TABS, value);
}

/** The tab holding an element id; the event title matching fields are all `*_pattern`. */
export function tabForAnchor(id: string): SettingsTabName | null {
  if (Object.prototype.hasOwnProperty.call(ANCHOR_TABS, id)) return ANCHOR_TABS[id];

  return id.endsWith('_pattern') ? 'matching' : null;
}

import { readTabParam, withTabParam } from './tabQuery';

export interface SettingsHashState {
  tab: SettingsTabName;
  /** An element to scroll to once its tab is open. */
  anchor?: string;
}

/** Reads `?tab=` first, then an element-id hash (or the older `#tab=` form). */
export function parseSettingsHash(hash: string, search = ''): SettingsHashState {
  const queryTab = normalizeTab(readTabParam(search));
  const raw = hash.startsWith('#') ? hash.slice(1) : hash;

  if (raw === '' || raw.includes('=')) {
    const tab = isSettingsTab(queryTab) ? queryTab : raw === '' ? null : normalizeTab(new URLSearchParams(raw).get('tab'));
    return { tab: isSettingsTab(tab) ? tab : DEFAULT_TAB };
  }

  let anchor = raw;
  try {
    anchor = decodeURIComponent(raw);
  } catch {
    // Not valid percent-encoding: use it as typed.
  }

  // An element-id link names its own tab; an explicit ?tab= only matters when the id is unknown.
  const tab = tabForAnchor(anchor);
  if (tab !== null) return { tab, anchor };

  return { tab: isSettingsTab(queryTab) ? queryTab : DEFAULT_TAB };
}

/** The query string for a tab, keeping other parameters; the default tab drops `tab`. */
export function buildSettingsSearch(tab: SettingsTabName, search = ''): string {
  return withTabParam(search, tab === DEFAULT_TAB ? null : tab);
}
