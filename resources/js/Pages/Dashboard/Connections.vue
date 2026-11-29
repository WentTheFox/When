<script setup lang="ts">
import { ArchiveIcon, LinkIcon, UserPlusIcon } from '@lucide/vue';
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { BAlert, BBadge, BButton, BCard, BFormGroup, BFormInput, BTab, BTabs } from 'bootstrap-vue-next';
import { computed, nextTick, onBeforeUnmount, onMounted, provide, type Ref, ref, watch } from 'vue';
import { decryptString, encryptString } from '../../crypto';
import { clearDecryptedValues } from '../../dashboard/clearDecryptedValues';
import { matchConnection, parseAlternativeNames } from '../../dashboard/alternativeNames';
import {
  BOOLEAN_CHOICES,
  choiceOfBoolean,
  convertedText,
  identifierEntriesOf,
  identifierOf,
  listTextOf,
  type MigrationPath,
  rulesFor,
} from '../../dashboard/fieldMigrations';
import { useResolvedTheme } from '../../composables/useTheme';
import { requestConfirm } from '../../dashboard/confirmModal';
import PageHeader from '../../Components/PageHeader.vue';
import AppIcon from '../../Components/AppIcon.vue';
import SearchableSelect from '../../Components/SearchableSelect.vue';
import ConnectionAvatar from '../../Components/ConnectionAvatar.vue';
import { identityPicture, identityProvider } from '../../dashboard/connectionIdentity';
import { syncOnBrokenAvatar } from '../../dashboard/useAvatarAutoSync';
import AttributesPanel from '../../dashboard/AttributesPanel.vue';
import CategoriesPanel from '../../dashboard/CategoriesPanel.vue';
import EncryptedText from '../../Components/EncryptedText.vue';
import { sourceLook } from '../../dashboard/sourceLook';
import { brandIconPath } from '../../dashboard/brandIcons';
import ConnectionCard, { type ConnectionRow, type PeerUpdate } from '../../dashboard/ConnectionCard.vue';
import SourcesPanel from '../../dashboard/SourcesPanel.vue';
import { discordMark, type MarkState, type ShareLinkMark, shareLinkMark, vrchatMark } from '../../dashboard/connectionMarks';
import PendingDiscordFriendsPanel from '../../dashboard/PendingDiscordFriendsPanel.vue';
import PendingTelegramContactsPanel from '../../dashboard/PendingTelegramContactsPanel.vue';
import PendingSteamFriendsPanel from '../../dashboard/PendingSteamFriendsPanel.vue';
import { emptySteamSummary, type PendingSteamFriend, type SteamProfile, type SteamSummary, steamFriendName } from '../../dashboard/steam';
import { emptyTelegramSummary, type PendingTelegramContact, type TelegramProfile, type TelegramSummary, telegramContactName } from '../../dashboard/telegram';
import PendingFriendsPanel from '../../dashboard/PendingFriendsPanel.vue';
import VrchatNotesPanel, { type NoteImportItem } from '../../dashboard/VrchatNotesPanel.vue';
import { appendNote } from '../../dashboard/vrchatNotes';
import { moveLegacyNotes, NOTES_FIELD_LABEL, notesTextOf, saveNotes } from '../../dashboard/notesField';
import type { NotesFieldDeps, NotesFieldResponse } from '../../dashboard/notesField';
import { moveLegacyRelationships, RELATIONSHIPS_FIELD_LABEL, VALUES_PER_CALL } from '../../dashboard/relationshipsField';
import type { LegacyEdge, RelationshipsDeps, RelationshipsResponse } from '../../dashboard/relationshipsField';
import { listEntries, paddedListText } from '../../dashboard/encryptedList';
import { floatUnsorted } from '../../dashboard/connectionTriage';
import { batchNeedsList, holdsOtherId, type MatchCandidate } from '../../dashboard/friendMatching';
import { type DiscordProfile, type DiscordSummary, emptyDiscordSummary, discordFriendName, type PendingDiscordFriend } from '../../dashboard/discord';
import type { FriendDecision, PendingFriend, VrchatSummary } from '../../dashboard/vrchat';
import {
  buildConnectionsHash,
  buildConnectionsSearch,
  hasRecord,
  PAGE_TABS,
  parseConnectionsHash,
  type PageTabName,
} from '../../dashboard/connectionsHash';
import { DATA_READY } from '../../dashboard/dataReady';
import ConnectionsMap from '../../dashboard/graph/ConnectionsMap.vue';
import type { LinkedProfiles } from '../../dashboard/connectionIdentity';
import { vWhenVisible } from '../../dashboard/whenVisible';
import LockedOverlay from '../../dashboard/LockedOverlay.vue';
import { alphabetical, type LabelOf, placeAlphabetically, sameOrder } from '../../dashboard/listOrder';
import { requestUnlock } from '../../dashboard/vaultModal';
import { useRuleIcons } from '../../dashboard/useRuleIcons';
import { useVault } from '../../dashboard/useVault';
import { swatchByKey } from '../../free/color-palette';
import RuleIcon from '../../Components/RuleIcon.vue';
import { flagIconCode } from '../../dashboard/countries';
import { paletteIconFor } from '../../free/icon-palette';
import { type IconRuleSet, serializeIconRules, type ResolvedIcon } from '../../dashboard/iconRules';
import { stagedLabel } from '../../dashboard/serverCreatedFields';
import DashboardLayout from '../../Layouts/DashboardLayout.vue';

defineOptions({ layout: DashboardLayout });

interface SourceRow { id: string; category_id: string | null; name_ciphertext: string; icon_ciphertext?: string | null; color_key?: string | null }
interface CategoryRow { id: string; color_key: string | null; name_ciphertext: string }
interface DefinitionRow { id: string; label_ciphertext: string | null; staged_label?: string | null; type: string; options_ciphertext: string | null; icon_rules_ciphertext: string | null }

const props = defineProps<{
  connections: ConnectionRow[];
  sources: SourceRow[];
  categories: CategoryRow[];
  attributeDefinitions: DefinitionRow[];
  /** The old plaintext "knows" edges, only until they have been moved into a relationship field (see relationshipsField.ts). */
  legacyEdges: LegacyEdge[];
  /** The field the old edges are moved into, once it exists. */
  relationshipsFieldId?: string | null;
  /** The relationship field chosen for the network graph: introducers are listed in it automatically. */
  /** The introducer field a source's "introduced to by" connections are kept in; null = that option is off. */
  primaryIntroducerFieldId?: string | null;
  /** The custom fields (Settings) whose icon-rule icons the map draws around a connection's circle. */
  mapIconFieldIds?: string[];
  /** The custom field (Settings) whose icon rules colour a connection's circle on the map; null = the default colour. */
  mapColorFieldId?: string | null;
  /** Fields that site features depend on (field id to feature labels); those can't be deleted. */
  fieldFeatures: Record<string, string[]>;
  /** Which field types each feature (by label) can use: a migration that leaves them unbinds the feature. */
  fieldFeatureTypes: Record<string, string[]>;
  /** Every type change a field may go through (the server's FieldMigrations). */
  fieldMigrations: MigrationPath[];
  /** Cached VRChat names, pictures and time together (§0.2 tier, not E2EE). */
  vrchat: VrchatSummary;
  /** The Discord connection and its friend count (§0.2 tier, not E2EE). Absent on a server without Discord. */
  discord?: DiscordSummary;
  /** The Telegram connection and its contact count (§0.2 tier, not E2EE). Absent on a server without Telegram. */
  telegram?: TelegramSummary;
  /** The Steam connection and its friend count (§0.2 tier, not E2EE). */
  steam?: SteamSummary;
  /** The multi-line custom field that holds the notes (they used to be built in); null until there is one. */
  notesFieldId?: string | null;
  /** The identifier-list or multi-line field holding each connection's other names; the search matches on it too. */
  alternativeNamesFieldId?: string | null;
}>();

const { createRecordKey, getRecordKey, vaultUnlocked } = useVault();

const connections = ref<ConnectionRow[]>(props.connections);
const vrchat = ref<VrchatSummary>(props.vrchat);
const discord = ref<DiscordSummary>(props.discord ?? emptyDiscordSummary);
const telegram = ref<TelegramSummary>(props.telegram ?? emptyTelegramSummary);
const steam = ref<SteamSummary>(props.steam ?? emptySteamSummary);
/**
 * The lists below are populated from the server's data right away, with every
 * name still as ciphertext (`label` undefined) — they show the raw blobs under
 * the locked overlay and fill in as the vault is unlocked and each item is
 * decrypted. The decrypted-only views further down are what the forms and
 * connection cards use.
 */
interface SourceItem { id: string; category_id: string | null; name_ciphertext: string; icon_ciphertext?: string | null; previous_names_ciphertext?: string | null; color_key?: string | null; label?: string; icon?: string | null; previous_names?: string[] }
interface CategoryItem { id: string; color_key: string | null; name_ciphertext: string; icon_ciphertext?: string | null; label?: string; icon?: string | null }
interface DefinitionItem { id: string; type: string; label_ciphertext: string | null; staged_label?: string | null; options_ciphertext: string | null; icon_rules_ciphertext: string | null; label?: string; options: string[] }

const sourceItems = ref<SourceItem[]>(props.sources.map((s) => ({ ...s })));
const categoryItems = ref<CategoryItem[]>(props.categories.map((c) => ({ ...c })));
// A field the server created has only a staged plaintext name until the vault is unlocked (nameStagedField): show that meanwhile.
const definitionItems = ref<DefinitionItem[]>(props.attributeDefinitions.map((d) => ({ ...d, options: [], ...(stagedLabel(d) !== null ? { label: stagedLabel(d)! } : {}) })));

/** The rule-driven icons (per-field icon rules, see iconRules.ts) shown after the fixed marks in each row. */
/**
 * Which account integration each ID field belongs to. The VRChat, Discord and Telegram marks that used to be
 * hardcoded in the list are icon rules now; these fields offer the "account is synced" conditions to write them with.
 */
const syncProviders = computed<Record<string, string>>(() => {
  const providers: Record<string, string[]> = {};
  const add = (id: string | null | undefined, label: string) => { if (id) (providers[id] ??= []).push(label); };
  add(vrchat.value.field?.id, 'VRChat');
  add(vrchat.value.discord_field_id, 'Discord');
  add(telegram.value.field?.id, 'Telegram');
  add(steam.value.field?.id, 'Steam');

  return Object.fromEntries(Object.entries(providers).map(([id, labels]) => [id, labels.join(' / ')]));
});

/** Whether each connection's account is confirmed by its sync, for those fields (a field bound to several counts as synced when any is). */
const syncStates = computed<Record<string, Record<string, boolean>>>(() => {
  const states: Record<string, Record<string, boolean>> = {};
  for (const connection of connections.value) {
    const perField: Record<string, boolean> = {};
    const mark = (id: string | null | undefined, synced: boolean) => { if (id) perField[id] = perField[id] === true || synced; };
    mark(vrchat.value.field?.id, vrchatState(connection) === 'active');
    mark(vrchat.value.discord_field_id, discordState(connection) === 'active');
    mark(telegram.value.field?.id, (telegram.value.profiles[connection.id] ?? []).some((p) => p.known));
    mark(steam.value.field?.id, (steam.value.profiles[connection.id] ?? []).some((p) => p.known));
    if (Object.keys(perField).length > 0) states[connection.id] = perField;
  }

  return states;
});

// A row's icons are computed when it first scrolls into view (v-when-visible below), not for the whole list up front.
const { ruleIcons, ruleSets, ready: ruleIconsReady, request: requestRuleIcons } = useRuleIcons(connections, definitionItems, vaultUnlocked, getRecordKey, syncStates, { lazy: true });
const resolvedTheme = useResolvedTheme();

// The map draws the icons of the fields chosen in Settings. Its own instance, for every connection (not lazy by scroll
// like the list's): a node can be anywhere on the map, and only the chosen fields' values are decrypted.
const mapIconDefinitions = computed(() => definitionItems.value.filter((d) => (props.mapIconFieldIds ?? []).includes(d.id)));
const { ruleIcons: mapRuleIconsAll } = useRuleIcons(connections, mapIconDefinitions, vaultUnlocked, getRecordKey, syncStates);

// The colour field is evaluated the same way: a connection's circle takes the colour of the first rule that applies to it and has one.
const mapColorDefinitions = computed(() => definitionItems.value.filter((d) => d.id === props.mapColorFieldId));
const { ruleIcons: mapColorIcons } = useRuleIcons(connections, mapColorDefinitions, vaultUnlocked, getRecordKey, syncStates);
const mapNodeColors = computed<Record<string, string>>(() => {
  const colors: Record<string, string> = {};
  for (const [id, icons] of Object.entries(mapColorIcons.value)) {
    const color = icons.find((icon) => icon.color)?.color;
    if (color) colors[id] = color;
  }

  return colors;
});

/** Whether a rule icon key is a palette icon or a country flag this client can draw. */
function ruleIconKnown(key: string): boolean {
  return flagIconCode(key) !== null || brandIconPath(key) !== null || paletteIconFor(key) !== undefined;
}

/** A rule icon's palette colour for the current theme; undefined (inherit) when it has none or the row is selected, where the inherited white stays readable. */
function ruleIconColor(icon: ResolvedIcon, selected: boolean): string | undefined {
  if (selected || !icon.color) return undefined;
  const swatch = swatchByKey(icon.color);

  return swatch ? swatch[resolvedTheme.value] : undefined;
}

/** What the map needs of each connection's rule icons: only the ones this client can draw, so no slot on the ring is left empty. */
const mapRuleIcons = computed(() => {
  const result: Record<string, { icon: string; color: string | null; label: string | null }[]> = {};
  for (const [id, icons] of Object.entries(mapRuleIconsAll.value)) {
    const known = icons.filter((i) => ruleIconKnown(i.icon)).map(({ icon, color, label }) => ({ icon, color, label }));
    if (known.length > 0) result[id] = known;
  }

  return result;
});

/** Each source with its look resolved: its own icon/color, else its category's (see sourceLook.ts). */
const sources = computed(() =>
  sourceItems.value
    .filter((s): s is SourceItem & { label: string } => s.label !== undefined)
    .map((source) => ({ id: source.id, category_id: source.category_id, label: source.label, keywords: source.previous_names ?? [], ...sourceLook(source, categoryItems.value) })),
);
const categories = computed(() =>
  categoryItems.value
    .filter((c): c is CategoryItem & { label: string } => c.label !== undefined)
    .map(({ id, color_key, label, icon }) => ({ id, color_key, label, icon: icon ?? null })),
);
const definitions = computed(() =>
  definitionItems.value
    .filter((d): d is DefinitionItem & { label: string } => d.label !== undefined)
    .map(({ id, label, type, options }) => ({ id, label, type, options })),
);
/** The edges still waiting to be moved; emptied once the move has finished. */
const legacyEdges = ref<LegacyEdge[]>(props.legacyEdges.map((edge) => ({ ...edge })));
const relationshipsFieldId = ref<string | null>(props.relationshipsFieldId ?? null);
/** Why the last attempt to delete a field was refused, if it was. */
const definitionError = ref<string | null>(null);

/** How many connections hold a value for each custom attribute (definition id to count). */
const definitionUsage = computed(() => {
  const counts: Record<string, number> = {};
  for (const connection of connections.value) {
    for (const value of connection.attribute_values) {
      counts[value.attribute_definition_id] = (counts[value.attribute_definition_id] ?? 0) + 1;
    }
  }
  return counts;
});

const showNewForm = ref(false);
const newName = ref('');
const newSourceIds = ref<string[]>([]);
const newConnectionError = ref('');

const decryptedNames = ref<Record<string, string>>({});
// Everything below keeps the lists' stored order (see listOrder.ts): names finishing their decryption must not re-sort anything.
const connectionOptions = computed(() =>
  // `keywords`: the connection's other names, so a picker finds it by them just like the connection list does.
  connections.value.map((c) => ({ id: c.id, label: decryptedNames.value[c.id] ?? '', avatar: avatarOf(c), keywords: alternativeNames.value[c.id] ?? [] })),
);

/**
 * Who introduced each connection: the connections whose introducer fields list it. Those lists are E2EE under
 * each introducer's own key, so this is worked out here once the vault is open; nothing is stored for the target.
 * Split by where the listing is: in the primary introducer field (editable from the introduced connection's Sources list) or in any other introducer field (locked there). */
const introducedByPrimary = ref<Record<string, string[]>>({});
const introducedByOther = ref<Record<string, string[]>>({});
/** The connections that have each source in their sources list, for the Sources tab. */
const sourceMembers = computed<Record<string, string[]>>(() => {
  const members: Record<string, string[]> = {};
  for (const connection of connections.value) for (const sourceId of connection.source_ids) (members[sourceId] ??= []).push(connection.id);

  return members;
});

/** The primary introducer field's own (decrypted) name, which labels the source's introducers. */
const primaryIntroducerLabel = computed(() => definitions.value.find((d) => d.id === props.primaryIntroducerFieldId)?.label ?? '');
/**
 * Every writing control on this page waits until all of this has been decrypted, not just until the vault is
 * unlocked: a save built from names, lists, other names or introducers that have not arrived yet would store the
 * wrong thing. Each flag is set once its first full pass has finished, and cleared again when the vault locks.
 */
const namesDecrypted = ref(false);
const alternativeNamesDecrypted = ref(false);
const introducersDecrypted = ref(false);
const dataReady = computed(() => vaultUnlocked.value && namesDecrypted.value && alternativeNamesDecrypted.value && introducersDecrypted.value && ruleIconsReady.value);
provide(DATA_READY, dataReady);

/** Who introduced each source: the connections listing it in the primary introducer field. */
const sourceIntroducers = ref<Record<string, string[]>>({});
let introducedByRun = 0;

watch(
  () => [
    vaultUnlocked.value,
    definitions.value.filter((d) => d.type === 'introducer').map((d) => d.id).join(','),
    connections.value.map((c) => `${c.id}:${c.attribute_values.map((v) => v.value_ciphertext ?? '').join('|')}`).join(';'),
    props.primaryIntroducerFieldId,
    sourceItems.value.map((s) => s.id).join(','),
  ],
  async () => {
    const run = ++introducedByRun;
    const fieldIds = new Set(definitions.value.filter((d) => d.type === 'introducer').map((d) => d.id));
    if (!vaultUnlocked.value || fieldIds.size === 0) {
      introducedByPrimary.value = {};
      introducedByOther.value = {};
      sourceIntroducers.value = {};
      introducersDecrypted.value = vaultUnlocked.value;
      return;
    }

    const known = new Set(connections.value.map((c) => c.id));
    const primary: Record<string, Set<string>> = {};
    const other: Record<string, Set<string>> = {};
    const forSources: Record<string, Set<string>> = {};
    const sourceIds = new Set(sourceItems.value.map((s) => s.id));
    for (const connection of connections.value) {
      for (const value of connection.attribute_values) {
        if (!fieldIds.has(value.attribute_definition_id) || !value.value_ciphertext) continue;
        try {
          for (const target of listEntries(await decryptString(await getRecordKey(connection.id), value.value_ciphertext))) {
            if (target !== connection.id && known.has(target)) {
              ((value.attribute_definition_id === props.primaryIntroducerFieldId ? primary : other)[target] ??= new Set()).add(connection.id);
            }
            if (value.attribute_definition_id === props.primaryIntroducerFieldId && sourceIds.has(target)) (forSources[target] ??= new Set()).add(connection.id);
          }
        } catch (error) {
          console.error(error);
        }
      }
    }

    if (run !== introducedByRun) return;
    const listed = (sets: Record<string, Set<string>>) => Object.fromEntries(Object.entries(sets).map(([id, ids]) => [id, [...ids]]));
    introducedByPrimary.value = listed(primary);
    introducedByOther.value = listed(other);
    sourceIntroducers.value = Object.fromEntries(Object.entries(forSources).map(([id, ids]) => [id, [...ids]]));
    introducersDecrypted.value = vaultUnlocked.value;
  },
  { immediate: true },
);

/**
 * Which choices of each choice / multiple choice field some connection holds, so a choice nobody uses can be deleted.
 * Values are E2EE, so this is worked out here; null for a field while its values are still being read (nothing is deletable then).
 */
const choiceUsage = ref<Record<string, string[] | null>>({});
let choiceUsageRun = 0;

watch(
  () => [
    vaultUnlocked.value,
    definitions.value.filter((d) => d.type === 'radio' || d.type === 'multi_choice').map((d) => d.id).join(','),
    connections.value.map((c) => c.attribute_values.map((v) => `${v.attribute_definition_id}:${v.value_ciphertext ?? ''}`).join('|')).join(';'),
  ],
  async () => {
    const run = ++choiceUsageRun;
    const fields = new Map(definitions.value.filter((d) => d.type === 'radio' || d.type === 'multi_choice').map((d) => [d.id, d.type]));
    choiceUsage.value = Object.fromEntries([...fields.keys()].map((id) => [id, null]));
    if (!vaultUnlocked.value || fields.size === 0) return;

    const used: Record<string, Set<string>> = Object.fromEntries([...fields.keys()].map((id) => [id, new Set<string>()]));
    let failed = false;
    for (const connection of connections.value) {
      for (const value of connection.attribute_values) {
        const type = fields.get(value.attribute_definition_id);
        if (!type || !value.value_ciphertext) continue;
        try {
          const plain = await decryptString(await getRecordKey(connection.id), value.value_ciphertext);
          for (const entry of type === 'radio' ? [plain] : listEntries(plain)) if (entry !== '') used[value.attribute_definition_id].add(entry);
        } catch (error) {
          console.error(error);
          failed = true;
        }
      }
    }

    if (run !== choiceUsageRun || failed) return;
    choiceUsage.value = Object.fromEntries(Object.entries(used).map(([id, set]) => [id, [...set]]));
  },
  { immediate: true },
);

function linkedProfilesOf(connection: ConnectionRow): LinkedProfiles {
  return {
    discord: discord.value.profiles[connection.id],
    vrchat: vrchat.value.profiles[connection.id],
    telegram: telegram.value.profiles[connection.id],
    steam: steam.value.profiles[connection.id],
  };
}

/** The picture of the linked account that stands for the connection (its preferred identity), or null. */
function avatarOf(connection: ConnectionRow): string | null {
  return identityPicture(connection.preferred_identity, linkedProfilesOf(connection));
}

/** A row's picture no longer loads: refresh that person (once per page load, silently, only when it can run unprompted). */
async function refreshBrokenAvatar(connection: ConnectionRow): Promise<void> {
  const result = await syncOnBrokenAvatar(connection.id, identityProvider(connection.preferred_identity, linkedProfilesOf(connection)));
  if (!result) return;

  if (result.provider === 'discord') onDiscordSynced(connection.id, result.profiles as DiscordProfile[]);
  else if (result.provider === 'steam') onSteamProfiles(connection.id, result.profiles as SteamProfile[]);
  else vrchat.value = result.summary as VrchatSummary;
}

/**
 * Master-detail instead of every connection rendering full-size, one after
 * another, down the page — a list that stayed readable at 5 connections
 * became an endless scroll at 200 (a real number, not hypothetical: see
 * the source-app import). The left list only ever needs a name to pick
 * from; ConnectionCard itself is unchanged and does the actual showing/
 * editing, just for one connection at a time now instead of all of them
 * simultaneously.
 */
const initialHash = typeof window === 'undefined' ? { tab: 'connections' as PageTabName } : parseConnectionsHash(window.location.hash, window.location.search);
/** An id from the hash only counts if that record exists, so a stale link just opens nothing. */
function known(list: { id: string }[], id?: string): string | null {
  return id && list.some((item) => item.id === id) ? id : null;
}
/** The id from the hash, if it names a record in the given tab. */
function initialIdFor(tab: PageTabName, list: { id: string }[]): string | null {
  return initialHash.tab === tab ? known(list, initialHash.id) : null;
}

/** Which of the page's tabs is showing (a PAGE_TABS id). */
const pageTab = ref<string>(PAGE_TABS[initialHash.tab]);
const selectedConnectionId = ref<string | null>(initialIdFor('connections', props.connections));
const selectedSourceId = ref<string | null>(initialIdFor('sources', props.sources));
/** The map has no record open in the URL (its focus is kept in the tab itself). */
const selectedMapId = ref<string | null>(null);

// ---- the Map tab ----

/** What the map needs of this page's own decrypted state, so it decrypts nothing itself. */
const mapSources = computed(() => sourceItems.value.map((s) => ({ id: s.id, category_id: s.category_id, icon: s.icon ?? null, color_key: s.color_key ?? null })));
const mapCategories = computed(() => categoryItems.value.map((c) => ({ id: c.id, icon: c.icon ?? null, color_key: c.color_key ?? null })));
const mapNames = computed<Record<string, string>>(() => {
  const names: Record<string, string> = { ...decryptedNames.value };
  for (const source of sourceItems.value) if (source.label !== undefined) names[source.id] = source.label;

  return names;
});
/** What the map's search matches besides the names: connections' other names and sources' previous names. */
const mapAlternatives = computed<Record<string, string[]>>(() => {
  const all: Record<string, string[]> = { ...alternativeNames.value };
  for (const source of sourceItems.value) if (source.previous_names?.length) all[source.id] = source.previous_names;

  return all;
});
const mapProfiles = computed<Record<string, LinkedProfiles>>(() =>
  Object.fromEntries(connections.value.map((c) => [c.id, {
    discord: discord.value.profiles[c.id],
    vrchat: vrchat.value.profiles[c.id],
    telegram: telegram.value.profiles[c.id],
    steam: steam.value.profiles[c.id],
  }])),
);
/** Changes when anything the graph is built from does (connections, their values and sources), so the map reloads it. */
const mapVersion = computed(() =>
  connections.value.map((c) => `${c.id}:${c.source_ids.join(',')}:${c.attribute_values.map((v) => v.value_ciphertext ?? '').join('|')}`).join(';') + `#${sourceItems.value.map((s) => s.id).join(',')}`,
);

function openFromMap(id: string, isSource: boolean): void {
  if (isSource) openSourceTab(id);
  else openConnectionTab(id);
}

/** Opens a connection on the Connections tab (from a source's introducers). */
function openConnectionTab(id: string): void {
  selectedConnectionId.value = id;
  pageTab.value = PAGE_TABS.connections;
}

/** Opens a source on the Sources tab (from an introducer field on a connection's card). */
function openSourceTab(id: string): void {
  selectedSourceId.value = id;
  pageTab.value = PAGE_TABS.sources;
}
const selectedCategoryId = ref<string | null>(initialIdFor('categories', props.categories));
const selectedDefinitionId = ref<string | null>(initialIdFor('attributes', props.attributeDefinitions));
const selectedConnection = computed(() => connections.value.find((c) => c.id === selectedConnectionId.value) ?? null);

const connectionFilter = ref('');
/**
 * Connections made from VRChat friends during this visit, newest first. They are
 * marked in the list and shown above the rest, so a pile of new people is easy to
 * find and review. Display only: the stored order stays alphabetical, so after a
 * reload they are back in their place and unmarked.
 */
const newConnectionIds = ref<string[]>([]);

/** The share-link mark: red when a highlight-tokens field is chosen and this connection has no tokens in it (see connectionMarks.ts). */
function shareLinkState(connection: ConnectionRow): ShareLinkMark {
  const fieldId = vrchat.value.highlight_field_id;
  const tokens = fieldId ? connection.attribute_values.find((v) => v.attribute_definition_id === fieldId)?.identifier_list_value : null;

  return shareLinkMark(!!connection.share_link?.last_visited_at, fieldId !== null, tokens);
}

const SHARE_LINK_TEXT: Record<ShareLinkMark, string> = {
  unhighlighted: 'Has a share link, but no highlight tokens, so it highlights nothing',
  visited: 'Has a share link',
  idle: 'Has a share link (never visited)',
};

/** The mark for a connection's VRChat ID: none, muted (set but unconfirmed) or active (VRCX knows the account). See connectionMarks.ts. */
function vrchatState(connection: ConnectionRow): MarkState {
  return vrchatMark(vrchatIdsOf(connection).length > 0, vrchat.value.profiles[connection.id]);
}

/** A connection's Discord card looked its IDs up: show what came back at once. */
function onDiscordSynced(connectionId: string, profiles: DiscordProfile[]): void {
  discord.value = { ...discord.value, profiles: { ...discord.value.profiles, [connectionId]: profiles } };
}

/** A save also reports the Telegram contacts on the connection: show them at once. */
function onTelegramProfiles(connectionId: string, profiles: TelegramProfile[]): void {
  telegram.value = { ...telegram.value, profiles: { ...telegram.value.profiles, [connectionId]: profiles } };
}

/** A save also reports the Steam friends on the connection: show them at once. */
function onSteamProfiles(connectionId: string, profiles: SteamProfile[]): void {
  steam.value = { ...steam.value, profiles: { ...steam.value.profiles, [connectionId]: profiles } };
}

/** The mark for a connection's Discord ID: from the chosen custom field, or reported by VRCX. */
function discordState(connection: ConnectionRow): MarkState {
  // A synced Discord friend is linked to it: the account is confirmed, whichever way the id got there.
  if (discord.value.profiles[connection.id]?.some((p) => p.known)) return 'active';

  const fieldId = vrchat.value.discord_field_id;
  const value = fieldId ? connection.attribute_values.find((v) => v.attribute_definition_id === fieldId) : undefined;
  const filled = !!value && ((value.identifier_value ?? '').trim() !== '' || (value.identifier_list_value ?? []).some((v) => v.trim() !== ''));

  return discordMark(filled, vrchat.value.profiles[connection.id]);
}

/**
 * Each connection's other names, from the field chosen in Settings. An identifier list arrives as plain
 * values; a multi-line field is E2EE, so it is decrypted here once the vault is open.
 */
const alternativeNames = ref<Record<string, string[]>>({});
let alternativeNamesRun = 0;

watch(
  () => [
    vaultUnlocked.value,
    props.alternativeNamesFieldId,
    connections.value
      .map((c) => {
        const value = c.attribute_values.find((v) => v.attribute_definition_id === props.alternativeNamesFieldId);
        return `${c.id}:${value?.value_ciphertext ?? ''}:${(value?.identifier_list_value ?? []).join('\n')}`;
      })
      .join('|'),
  ],
  async () => {
    const run = ++alternativeNamesRun;
    const fieldId = props.alternativeNamesFieldId ?? null;

    if (!fieldId) {
      alternativeNames.value = {};
      alternativeNamesDecrypted.value = vaultUnlocked.value;
      return;
    }

    const next: Record<string, string[]> = {};

    for (const connection of connections.value) {
      const value = connection.attribute_values.find((v) => v.attribute_definition_id === fieldId);
      if (!value) continue;

      if (value.identifier_list_value) {
        next[connection.id] = parseAlternativeNames(value.identifier_list_value);
      } else if (value.value_ciphertext && vaultUnlocked.value) {
        try {
          next[connection.id] = parseAlternativeNames(await decryptString(await getRecordKey(connection.id), value.value_ciphertext));
        } catch (error) {
          console.error(error);
        }
      }
    }

    // A newer change may have started while this one decrypted: only the latest result is kept.
    if (run === alternativeNamesRun) {
      alternativeNames.value = next;
      alternativeNamesDecrypted.value = vaultUnlocked.value;
    }
  },
  { immediate: true },
);

/** The search, applied to one connection: whether it matches and, if only an other name did, which one. */
function searchMatch(connection: ConnectionRow, query: string): { matches: boolean; via: string | null } {
  return matchConnection(decryptedNames.value[connection.id] ?? '', alternativeNames.value[connection.id] ?? [], query);
}

/** The other name that made a connection match the current search, if the real name didn't. */
function matchedAlternativeName(connection: ConnectionRow): string | null {
  const query = connectionFilter.value.trim().toLowerCase();

  return query ? searchMatch(connection, query).via : null;
}

const definitionTypes = computed(() => new Map(definitionItems.value.map((d) => [d.id, d.type])));

const filteredConnections = computed(() => {
  const query = connectionFilter.value.trim().toLowerCase();
  const matching = query ? connections.value.filter((c) => searchMatch(c, query).matches) : connections.value;

  // Connections that have only an identifier so far (a friend just turned into one) still need sorting out: they come first,
  // newest first, on every load. This is only how the list is shown; the saved alphabetical order is not touched.
  // Highlight tokens are not identifiers here: saving a connection adds them, which counts as having sorted it out.
  const highlightFieldId = vrchat.value.highlight_field_id;
  const ordered = floatUnsorted(matching, (id) => (id === highlightFieldId ? 'highlight_tokens' : definitionTypes.value.get(id)));

  if (newConnectionIds.value.length === 0) return ordered;

  // Ones made in this visit (even a bare name) stay above even those, most recent first.
  const rank = (id: string) => newConnectionIds.value.indexOf(id);
  const fresh = ordered.filter((c) => rank(c.id) !== -1).sort((a, b) => rank(b.id) - rank(a.id));

  return [...fresh, ...ordered.filter((c) => rank(c.id) === -1)];
});

type ListKind = 'connections' | 'sources' | 'categories' | 'attributes';

/** Saves a list's order (names are E2EE, so only this client can sort them). A failure just leaves the stored order as it was. */
async function persistOrder(kind: ListKind, items: readonly { id: string }[]): Promise<void> {
  try {
    await axios.post(`/dashboard/order/${kind}`, { ids: items.map((item) => item.id) });
  } catch (error) {
    console.error(error);
  }
}

/** Moves one new or renamed record to its alphabetical place and saves the order, if that moved anything. */
async function placeAndSave<T extends { id: string }>(list: Ref<T[]>, kind: ListKind, id: string, labelOf: LabelOf<T>): Promise<void> {
  const placed = placeAlphabetically(list.value, id, labelOf);
  if (sameOrder(placed, list.value)) return;

  list.value = placed;
  await persistOrder(kind, placed);
}

/**
 * Older data is stored in creation order. Once every name is known, sort each
 * list alphabetically in one go and save it — a single re-order, after which
 * the stored order is already alphabetical and later loads don't move at all.
 */
async function normalizeList<T extends { id: string }>(list: Ref<T[]>, kind: ListKind, labelOf: LabelOf<T>): Promise<void> {
  const target = alphabetical(list.value, labelOf);
  if (sameOrder(target, list.value)) return;

  list.value = target;
  await persistOrder(kind, target);
}

const labelOfConnection: LabelOf<ConnectionRow> = (c) => decryptedNames.value[c.id];
const labelOfItem: LabelOf<{ label?: string }> = (item) => item.label;

async function normalizeAllLists(): Promise<void> {
  await normalizeList(connections, 'connections', labelOfConnection);
  await normalizeList(sourceItems, 'sources', labelOfItem);
  await normalizeList(categoryItems, 'categories', labelOfItem);
  await normalizeList(definitionItems, 'attributes', labelOfItem);
}

/** Encrypts the name the server staged for a field it created, with the field's own record key, and writes it back (which clears the staged one). */
async function nameStagedField(definition: DefinitionItem): Promise<void> {
  const label = stagedLabel(definition);
  if (label === null) return;

  try {
    const key = await createRecordKey(definition.id);
    const labelCiphertext = await encryptString(key, label);
    await axios.patch(`/dashboard/connection-attribute-definitions/${definition.id}`, { label_ciphertext: labelCiphertext });
    definition.label_ciphertext = labelCiphertext;
    definition.staged_label = null;
    definition.label = label;
  } catch (error) {
    console.error(error);
  }
}

watch(vaultUnlocked, async (unlocked) => {
  if (!unlocked) {
    namesDecrypted.value = false;
    alternativeNamesDecrypted.value = false;
    introducersDecrypted.value = false;
    clearDecryptedValues({
      sources: sourceItems.value,
      categories: categoryItems.value,
      definitions: definitionItems.value,
      names: decryptedNames,
      alternativeNames,
    }, (definition) => stagedLabel(definition) !== null);
    return;
  }

  for (const source of sourceItems.value) {
    if (source.label !== undefined) continue;
    try {
      const key = await getRecordKey(source.id);
      const label = await decryptString(key, source.name_ciphertext);
      const icon = source.icon_ciphertext ? await decryptString(key, source.icon_ciphertext) : null;
      const previousNames = source.previous_names_ciphertext ? listEntries(await decryptString(key, source.previous_names_ciphertext)) : [];
      if (vaultUnlocked.value) { source.icon = icon; source.previous_names = previousNames; source.label = label; } // locked mid-way: don't write it back
    } catch (error) {
      console.error(error);
    }
  }

  for (const category of categoryItems.value) {
    if (category.label !== undefined) continue;
    try {
      const key = await getRecordKey(category.id);
      const label = await decryptString(key, category.name_ciphertext);
      const icon = category.icon_ciphertext ? await decryptString(key, category.icon_ciphertext) : null;
      if (vaultUnlocked.value) { category.icon = icon; category.label = label; }
    } catch (error) {
      console.error(error);
    }
  }

  for (const definition of definitionItems.value) {
    if (stagedLabel(definition) !== null) {
      await nameStagedField(definition);
      continue;
    }
    if (definition.label !== undefined) continue;
    try {
      const key = await getRecordKey(definition.id);
      if (definition.options_ciphertext) {
        try {
          const options = JSON.parse(await decryptString(key, definition.options_ciphertext)).choices ?? [];
          if (vaultUnlocked.value) definition.options = options; // locked mid-way: don't write it back
        } catch (error) {
          console.error(error);
        }
      }
      // Null only for a field still waiting for its staged name to be encrypted (handled above), never here.
      if (definition.label_ciphertext !== null) {
        const label = await decryptString(key, definition.label_ciphertext);
        if (vaultUnlocked.value) definition.label = label;
      }
    } catch (error) {
      console.error(error);
    }
  }

  for (const connection of connections.value) {
    try {
      const key = await getRecordKey(connection.id);
      const name = await decryptString(key, connection.name_ciphertext);
      if (vaultUnlocked.value) decryptedNames.value[connection.id] = name;
    } catch (error) {
      console.error(error);
    }
  }

  try {
    await normalizeAllLists();
  } finally {
    namesDecrypted.value = vaultUnlocked.value;
  }
}, { immediate: true });

/**
 * The active tab and the record open in it live in the URL (`?tab=` and `#id=`, see
 * connectionsHash.ts), so a reload — or a link — reopens the same view. It is
 * written with replaceState (keeping Inertia's history state), so selecting
 * things doesn't pile up history entries or jump the page.
 */
function activeTabName(): PageTabName {
  return (Object.keys(PAGE_TABS) as PageTabName[]).find((name) => PAGE_TABS[name] === pageTab.value) ?? 'connections';
}

/** The selection ref belonging to each tab. */
function selectionFor(tab: PageTabName) {
  return { connections: selectedConnectionId, sources: selectedSourceId, categories: selectedCategoryId, attributes: selectedDefinitionId, map: selectedMapId }[tab];
}

function writeHash(): void {
  const tab = activeTabName();
  const state = { tab, id: selectionFor(tab).value ?? undefined };
  const hash = buildConnectionsHash(state);
  const search = buildConnectionsSearch(state, window.location.search);

  if (window.location.hash === hash && window.location.search === search) return;

  window.history.replaceState(window.history.state, '', `${window.location.pathname}${search}${hash}`);
}

watch([pageTab, selectedConnectionId, selectedSourceId, selectedCategoryId, selectedDefinitionId], writeHash);
watch(selectedDefinitionId, () => { definitionError.value = null; });

/** Applies whatever the hash names (a hand-edited hash or an in-page link). */
function applyHash(): void {
  const state = parseConnectionsHash(window.location.hash, window.location.search);
  pageTab.value = PAGE_TABS[state.tab];

  if (!state.id) return;

  const lists = { connections: connections.value, sources: sourceItems.value, categories: categoryItems.value, attributes: definitionItems.value, map: [] };
  selectionFor(state.tab).value = known(lists[state.tab], state.id);
}

/**
 * A hash that names a record is an explicit request to look at it, so it asks
 * for the unlock straight away — its form is already on screen, undecrypted,
 * under the locked overlay. A hash with only a tab (or none) prompts nothing;
 * the lists only ask when clicked.
 */
function openFromHash(): void {
  if (!hasRecord(parseConnectionsHash(window.location.hash, window.location.search))) return;

  void requestUnlock();

  nextTick(() => {
    document.getElementById('connections-workspace')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });
}

function onHashChange(): void {
  applyHash();
  openFromHash();
}

onMounted(() => {
  writeHash(); // normalizes an older #connection-<id> link to the current form
  window.addEventListener('hashchange', onHashChange);
  openFromHash();
});

onBeforeUnmount(() => window.removeEventListener('hashchange', onHashChange));

function toggleNewForm(): void {
  showNewForm.value = !showNewForm.value;
  if (showNewForm.value && !newName.value) newName.value = connectionFilter.value.trim();
}

async function createConnection(): Promise<void> {
  if (!dataReady.value) return;
  newConnectionError.value = '';

  if (!newName.value) {
    newConnectionError.value = 'Name is required.';
    return;
  }

  try {
    const id = crypto.randomUUID();
    const key = await createRecordKey(id);

    const { data } = await axios.post('/dashboard/connections', {
      id,
      source_ids: newSourceIds.value,
      name_ciphertext: await encryptString(key, newName.value),
    });

    connections.value.push(data);
    applyVrchatProfiles(data);
    decryptedNames.value[id] = newName.value;
    selectedConnectionId.value = id;
    void placeAndSave(connections, 'connections', id, labelOfConnection);

    newName.value = '';
    newSourceIds.value = [];
    showNewForm.value = false;
    connectionFilter.value = '';
  } catch (error) {
    console.error(error);
    newConnectionError.value = 'Could not create that connection.';
  }
}

const friendNotice = ref('');

/** The friends waiting for the owner (persisted on the server, so they are listed again after every refresh until acted on). */
const pendingFriends = ref<PendingFriend[]>([]);
const friendsBusy = ref(false);
const friendCandidates = ref<MatchCandidate[]>([]);
const friendsReady = ref(false);

/** The connection's attribute values as the update endpoint wants them back: only the column each one actually uses. */
function valuePayload(v: ConnectionRow['attribute_values'][number]): Record<string, unknown> {
  const payload: Record<string, unknown> = { attribute_definition_id: v.attribute_definition_id };

  for (const column of ['value_ciphertext', 'identifier_value', 'identifier_list_value', 'boolean_value'] as const) {
    if (v[column] !== null && v[column] !== undefined) payload[column] = v[column];
  }

  // Sent back unchanged, so the server keeps anything it added to the list since this page loaded.
  if (v.identifier_list_value) payload.identifier_list_base = v.identifier_list_value;

  return payload;
}

/**
 * Adds a friend's VRChat id to an existing connection's VRChat user ID field.
 * 'conflict' when a single-identifier field already holds a different id (it can
 * only be one person): the caller converts the field to a list first, or asks.
 */
async function linkFriend(
  connection: ConnectionRow,
  vrchatId: string,
  field: { id: string; type: string },
): Promise<'linked' | 'conflict'> {
  const existing = connection.attribute_values.find((v) => v.attribute_definition_id === field.id);
  let next: Record<string, unknown>;

  if (field.type === 'identifier_list') {
    const list = existing?.identifier_list_value ?? [];
    if (list.some((entry) => entry.trim().toLowerCase() === vrchatId)) return 'linked';
    next = { attribute_definition_id: field.id, identifier_list_value: [...list, vrchatId], identifier_list_base: list };
  } else {
    if (holdsOtherId(existing?.identifier_value, vrchatId)) return 'conflict';
    if ((existing?.identifier_value ?? '').trim() !== '') return 'linked';
    next = { attribute_definition_id: field.id, identifier_value: vrchatId };
  }

  // The update replaces every value, so send the others back unchanged.
  const values = [...connection.attribute_values.filter((v) => v.attribute_definition_id !== field.id).map(valuePayload), next];
  const { data } = await axios.patch<ConnectionRow>(`/dashboard/connections/${connection.id}`, { attribute_values: values });

  const index = connections.value.findIndex((c) => c.id === connection.id);
  if (index !== -1) connections.value[index] = data;

  return 'linked';
}

/** Makes a connection for a friend: named after them, their id (VRChat or Discord) in the field, the Settings source tied to it. */
async function createFriendConnection(name: string, externalId: string, field: { id: string; type: string }, sourceId: string | null): Promise<string> {
  const id = crypto.randomUUID();
  const key = await createRecordKey(id);
  const { data: row } = await axios.post('/dashboard/connections', {
    id,
    name_ciphertext: await encryptString(key, name),
    // The source chosen in Settings (the server omits it once that source is gone).
    source_ids: sourceId ? [sourceId] : [],
    attribute_values: [field.type === 'identifier_list'
      ? { attribute_definition_id: field.id, identifier_list_value: [externalId] }
      : { attribute_definition_id: field.id, identifier_value: externalId }],
  });

  connections.value.push(row);
  applyVrchatProfiles(row);
  decryptedNames.value[id] = name;
  void placeAndSave(connections, 'connections', id, labelOfConnection);
  newConnectionIds.value.push(id);

  return id;
}

/** Every connection's decrypted name and highlight tokens: what a friend is matched against (see friendMatching.ts). */
async function matchCandidates(): Promise<MatchCandidate[]> {
  const highlightFieldId = vrchat.value.highlight_field_id;
  const candidates: MatchCandidate[] = [];

  for (const connection of connections.value) {
    let name = decryptedNames.value[connection.id];

    if (name === undefined) {
      try {
        name = await decryptString(await getRecordKey(connection.id), connection.name_ciphertext);
        decryptedNames.value[connection.id] = name;
      } catch (error) {
        console.error(error);
        name = '';
      }
    }

    const tokens = highlightFieldId
      ? (connection.attribute_values.find((v) => v.attribute_definition_id === highlightFieldId)?.identifier_list_value ?? [])
      : [];

    candidates.push({ id: connection.id, name, tokens, avatar: avatarOf(connection) });
  }

  return candidates;
}

function showFriendNotice(created: number, linked: number, dismissed: number, failed: number, label = 'VRChat friends'): void {
  const parts: string[] = [];
  if (created > 0) parts.push(`added ${created} connection${created === 1 ? '' : 's'}`);
  if (linked > 0) parts.push(`added ${linked} friend${linked === 1 ? '' : 's'} to existing connections`);
  if (dismissed > 0) parts.push(`dismissed ${dismissed}`);

  const sentences: string[] = [];
  if (parts.length > 0) sentences.push(`${label}: ${parts.join(', ')}.`);
  if (failed > 0) sentences.push(`${failed} could not be done and ${failed === 1 ? 'is' : 'are'} still waiting.`);

  friendNotice.value = sentences.join(' ');
}

/** The friends list is only worth fetching when the feature is on and there is a field to put the IDs in. */
const friendsEnabled = computed(() => vrchat.value.auto_create_friends && vrchat.value.field !== null);

async function loadPendingFriends(): Promise<void> {
  if (!friendsEnabled.value) {
    pendingFriends.value = [];
    return;
  }

  try {
    const { data } = await axios.get<{ friends: PendingFriend[] }>('/dashboard/vrchat/friends');
    pendingFriends.value = data.friends;
  } catch (error) {
    console.error(error);
  }
}

/** Matching needs every connection's name, so it only runs once the vault is open. */
async function prepareFriendMatching(): Promise<void> {
  friendsReady.value = false;
  if (!vaultUnlocked.value || (pendingFriends.value.length === 0 && pendingDiscord.value.length === 0 && pendingTelegram.value.length === 0 && pendingSteam.value.length === 0)) return;

  friendCandidates.value = await matchCandidates();
  friendsReady.value = true;
}

/**
 * The candidates are what the pending-friend lists match against and offer in their dropdowns, so they
 * have to follow the connections: one created by applying a friend (or by the New form) must be offered to
 * the friends still waiting, and match a later friend of the same name. Rebuilt whenever a connection is
 * added, removed or renamed; only once matching is ready (prepareFriendMatching does the first build).
 */
let candidateRun = 0;
watch(
  () => connections.value.map((c) => `${c.id}:${decryptedNames.value[c.id] ?? ''}:${avatarOf(c) ?? ''}`).join('|'),
  async () => {
    if (!friendsReady.value) return;

    const run = ++candidateRun;
    const next = await matchCandidates();

    // A newer change may have started a rebuild while this one waited: only the latest one is kept.
    if (run === candidateRun) friendCandidates.value = next;
  },
);

/** Would adding this VRChat id to that connection need the single identifier turned into a list? */
function friendNeedsConversion(connectionId: string, vrchatId: string): boolean {
  const field = vrchat.value.field;
  if (!field || field.type !== 'identifier') return false;

  const value = connections.value.find((c) => c.id === connectionId)?.attribute_values.find((v) => v.attribute_definition_id === field.id);

  return holdsOtherId(value?.identifier_value, vrchatId);
}

/** The VRChat ids a connection holds in the VRChat user ID field. */
function vrchatIdsOf(connection: ConnectionRow): string[] {
  const field = vrchat.value.field;
  if (!field) return [];

  const value = connection.attribute_values.find((v) => v.attribute_definition_id === field.id);
  const raw = [...(value?.identifier_list_value ?? []), value?.identifier_value ?? ''];

  return [...new Set(raw.map((id) => id.trim().toLowerCase()).filter((id) => /^usr_[0-9a-f-]+$/.test(id)))];
}

/**
 * Carries out the owner's choices for pending friends: a new connection, the friend's
 * ID added to an existing one, or a dismissal. If an existing connection already holds a
 * different ID in a single-identifier field, the owner confirms first and the field becomes
 * an identifier list. A friend whose request fails stays pending.
 */
async function applyFriendDecisions(decisions: FriendDecision[]): Promise<void> {
  if (!dataReady.value) return;
  let field = vrchat.value.field;
  if (friendsBusy.value || !field || decisions.length === 0) return;

  const friends = new Map(pendingFriends.value.map((f) => [f.id, f]));
  const chosen = decisions.filter((d) => friends.has(d.friendId));

  friendsBusy.value = true;
  let created = 0;
  let linked = 0;
  let dismissed = 0;
  let failed = 0;
  const done: string[] = [];
  const skipped: string[] = [];

  try {
    // Two ways to need a list: a chosen connection already holds a different ID, or this batch puts two different IDs on the same one.
    const conflicts = chosen.some((d) => d.choice !== 'new' && d.choice !== 'skip' && friendNeedsConversion(d.choice, friends.get(d.friendId)!.vrchat_user_id))
      || (field.type === 'identifier' && batchNeedsList(chosen.map((d) => ({ choice: d.choice, externalId: friends.get(d.friendId)!.vrchat_user_id }))));

    if (conflicts) {
      const confirmed = await requestConfirm({
        title: 'Turn the VRChat ID field into a list?',
        message: 'At least one connection you chose already has, or is about to get, a different VRChat ID, and the field holds only one. It becomes an identifier list first (every connection keeps its ID as a one-entry list). This cannot be undone.',
        confirmText: 'Convert and continue',
        variant: 'primary',
      });
      if (!confirmed) return;

      await migrateDefinition(field.id, 'identifier_list');

      if (definitionItems.value.find((d) => d.id === field!.id)?.type !== 'identifier_list') {
        friendNotice.value = definitionError.value ?? 'The VRChat ID field could not be turned into a list, so nothing was changed.';
        return;
      }

      field = { ...field, type: 'identifier_list' };
      vrchat.value = { ...vrchat.value, field };
    }

    for (const decision of chosen) {
      const friend = friends.get(decision.friendId)!;

      try {
        if (decision.choice === 'skip') {
          skipped.push(friend.id);
          dismissed++;
        } else if (decision.choice === 'new') {
          await createFriendConnection(friend.display_name || friend.vrchat_user_id, friend.vrchat_user_id, field, null);
          done.push(friend.id);
          created++;
        } else {
          const connection = connections.value.find((c) => c.id === decision.choice);

          if (connection && (await linkFriend(connection, friend.vrchat_user_id, field)) === 'linked') {
            done.push(friend.id);
            linked++;
          } else {
            failed++;
          }
        }
      } catch (error) {
        console.error(error);
        failed++;
      }
    }

    if (done.length || skipped.length) {
      await axios.post('/dashboard/vrchat/friends/complete', { ids: done, skipped });
    }
  } catch (error) {
    console.error(error);
  } finally {
    friendsBusy.value = false;
  }

  showFriendNotice(created, linked, dismissed, failed);

  const handled = new Set([...done, ...skipped]);
  pendingFriends.value = pendingFriends.value.filter((f) => !handled.has(f.id));

  try {
    vrchat.value = (await axios.get<VrchatSummary>('/dashboard/vrchat')).data;
  } catch (error) {
    console.error(error);
  }
}

/** Discord friends waiting for the owner (persisted on the server, listed again after every refresh until acted on). */
const pendingDiscord = ref<PendingDiscordFriend[]>([]);
const discordBusy = ref(false);

/** The list is only worth fetching once Discord is connected and there is a field to put the IDs in. */
const discordEnabled = computed(() => discord.value.configured && discord.value.field !== null);

async function loadPendingDiscord(): Promise<void> {
  if (!discordEnabled.value) {
    pendingDiscord.value = [];
    return;
  }

  try {
    const { data } = await axios.get<{ friends: PendingDiscordFriend[] }>('/dashboard/discord/friends');
    pendingDiscord.value = data.friends;
  } catch (error) {
    console.error(error);
  }
}

// An imported (unchecked) avatar that fails to load asks the server to check that person with Discord, once per page load.
const refreshedDiscord = new Set<string>();

async function refreshDiscordFriend(friend: PendingDiscordFriend): Promise<void> {
  if (refreshedDiscord.has(friend.id)) return;

  refreshedDiscord.add(friend.id);

  try {
    const { data } = await axios.post<{ friend: PendingDiscordFriend }>(`/dashboard/discord/friends/${friend.id}/refresh`);
    pendingDiscord.value = pendingDiscord.value.map((f) => (f.id === friend.id ? data.friend : f));
  } catch {
    // Not set up on this server, rate limited, or Discord no longer knows them: the row simply stays as imported.
  }
}

/** Would adding this Discord id to that connection need the single identifier turned into a list? */
function discordNeedsConversion(connectionId: string, discordId: string): boolean {
  const field = discord.value.field;
  if (!field || field.type !== 'identifier') return false;

  const value = connections.value.find((c) => c.id === connectionId)?.attribute_values.find((v) => v.attribute_definition_id === field.id);

  return holdsOtherId(value?.identifier_value, discordId);
}

/**
 * Carries out the owner's choices for pending Discord friends: a new connection (named after
 * your nickname for them, else their display name), the friend's ID added to an existing one,
 * or a dismissal. Same rules as the VRChat list: a single-identifier field that already holds a
 * different ID is turned into a list after confirming, and a friend whose request fails stays pending.
 */
async function applyDiscordDecisions(decisions: FriendDecision[]): Promise<void> {
  if (!dataReady.value) return;
  let field = discord.value.field;
  if (discordBusy.value || !field || decisions.length === 0) return;

  const friends = new Map(pendingDiscord.value.map((f) => [f.id, f]));
  const chosen = decisions.filter((d) => friends.has(d.friendId));

  discordBusy.value = true;
  let created = 0;
  let linked = 0;
  let dismissed = 0;
  let failed = 0;
  const done: string[] = [];
  const skipped: string[] = [];

  try {
    // Two ways to need a list: a chosen connection already holds a different ID, or this batch puts two different IDs on the same one.
    const conflicts = chosen.some((d) => d.choice !== 'new' && d.choice !== 'skip' && discordNeedsConversion(d.choice, friends.get(d.friendId)!.discord_user_id))
      || (field.type === 'identifier' && batchNeedsList(chosen.map((d) => ({ choice: d.choice, externalId: friends.get(d.friendId)!.discord_user_id }))));

    if (conflicts) {
      const confirmed = await requestConfirm({
        title: 'Turn the Discord ID field into a list?',
        message: 'At least one connection you chose already has, or is about to get, a different Discord ID, and the field holds only one. It becomes an identifier list first (every connection keeps its ID as a one-entry list). This cannot be undone.',
        confirmText: 'Convert and continue',
        variant: 'primary',
      });
      if (!confirmed) return;

      await migrateDefinition(field.id, 'identifier_list');

      if (definitionItems.value.find((d) => d.id === field!.id)?.type !== 'identifier_list') {
        friendNotice.value = definitionError.value ?? 'The Discord ID field could not be turned into a list, so nothing was changed.';
        return;
      }

      field = { ...field, type: 'identifier_list' };
      discord.value = { ...discord.value, field };
    }

    for (const decision of chosen) {
      const friend = friends.get(decision.friendId)!;

      try {
        if (decision.choice === 'skip') {
          skipped.push(friend.id);
          dismissed++;
        } else if (decision.choice === 'new') {
          await createFriendConnection(discordFriendName(friend), friend.discord_user_id, field, null);
          done.push(friend.id);
          created++;
        } else {
          const connection = connections.value.find((c) => c.id === decision.choice);

          if (connection && (await linkFriend(connection, friend.discord_user_id, field)) === 'linked') {
            done.push(friend.id);
            linked++;
          } else {
            failed++;
          }
        }
      } catch (error) {
        console.error(error);
        failed++;
      }
    }

    if (done.length || skipped.length) {
      await axios.post('/dashboard/discord/friends/complete', { ids: done, skipped });
    }
  } catch (error) {
    console.error(error);
  } finally {
    discordBusy.value = false;
  }

  showFriendNotice(created, linked, dismissed, failed, 'Discord friends');

  const handled = new Set([...done, ...skipped]);
  pendingDiscord.value = pendingDiscord.value.filter((f) => !handled.has(f.id));

  try {
    discord.value = (await axios.get<DiscordSummary>('/dashboard/discord')).data;
  } catch (error) {
    console.error(error);
  }
}

/** Telegram contacts waiting for the owner (persisted on the server, listed again after every refresh until acted on). */
const pendingTelegram = ref<PendingTelegramContact[]>([]);
const telegramBusy = ref(false);

/** The list is only worth fetching once Telegram is logged in and there is a field to put the IDs in. */
const telegramEnabled = computed(() => telegram.value.configured && telegram.value.field !== null);

async function loadPendingTelegram(): Promise<void> {
  if (!telegramEnabled.value) {
    pendingTelegram.value = [];
    return;
  }

  try {
    const { data } = await axios.get<{ friends: PendingTelegramContact[] }>('/dashboard/telegram/friends');
    pendingTelegram.value = data.friends;
  } catch (error) {
    console.error(error);
  }
}

/** Would adding this Telegram id to that connection need the single identifier turned into a list? */
function telegramNeedsConversion(connectionId: string, telegramId: string): boolean {
  const field = telegram.value.field;
  if (!field || field.type !== 'identifier') return false;

  const value = connections.value.find((c) => c.id === connectionId)?.attribute_values.find((v) => v.attribute_definition_id === field.id);

  return holdsOtherId(value?.identifier_value, telegramId);
}

/**
 * Carries out the owner's choices for pending Telegram contacts: a new connection (named after them),
 * the contact's ID added to an existing one, or a dismissal. Same rules as the Discord list: a
 * single-identifier field that already holds a different ID is turned into a list after confirming,
 * and a contact whose request fails stays pending.
 */
async function applyTelegramDecisions(decisions: FriendDecision[]): Promise<void> {
  if (!dataReady.value) return;
  let field = telegram.value.field;
  if (telegramBusy.value || !field || decisions.length === 0) return;

  const contacts = new Map(pendingTelegram.value.map((f) => [f.id, f]));
  const chosen = decisions.filter((d) => contacts.has(d.friendId));

  telegramBusy.value = true;
  let created = 0;
  let linked = 0;
  let dismissed = 0;
  let failed = 0;
  const done: string[] = [];
  const skipped: string[] = [];

  try {
    // Two ways to need a list: a chosen connection already holds a different ID, or this batch puts two different IDs on the same one.
    const conflicts = chosen.some((d) => d.choice !== 'new' && d.choice !== 'skip' && telegramNeedsConversion(d.choice, contacts.get(d.friendId)!.telegram_user_id))
      || (field.type === 'identifier' && batchNeedsList(chosen.map((d) => ({ choice: d.choice, externalId: contacts.get(d.friendId)!.telegram_user_id }))));

    if (conflicts) {
      const confirmed = await requestConfirm({
        title: 'Turn the Telegram ID field into a list?',
        message: 'At least one connection you chose already has, or is about to get, a different Telegram ID, and the field holds only one. It becomes an identifier list first (every connection keeps its ID as a one-entry list). This cannot be undone.',
        confirmText: 'Convert and continue',
        variant: 'primary',
      });
      if (!confirmed) return;

      await migrateDefinition(field.id, 'identifier_list');

      if (definitionItems.value.find((d) => d.id === field!.id)?.type !== 'identifier_list') {
        friendNotice.value = definitionError.value ?? 'The Telegram ID field could not be turned into a list, so nothing was changed.';
        return;
      }

      field = { ...field, type: 'identifier_list' };
      telegram.value = { ...telegram.value, field };
    }

    for (const decision of chosen) {
      const contact = contacts.get(decision.friendId)!;

      try {
        if (decision.choice === 'skip') {
          skipped.push(contact.id);
          dismissed++;
        } else if (decision.choice === 'new') {
          await createFriendConnection(telegramContactName(contact), contact.telegram_user_id, field, null);
          done.push(contact.id);
          created++;
        } else {
          const connection = connections.value.find((c) => c.id === decision.choice);

          if (connection && (await linkFriend(connection, contact.telegram_user_id, field)) === 'linked') {
            done.push(contact.id);
            linked++;
          } else {
            failed++;
          }
        }
      } catch (error) {
        console.error(error);
        failed++;
      }
    }

    if (done.length || skipped.length) {
      await axios.post('/dashboard/telegram/friends/complete', { ids: done, skipped });
    }
  } catch (error) {
    console.error(error);
  } finally {
    telegramBusy.value = false;
  }

  showFriendNotice(created, linked, dismissed, failed, 'Telegram contacts');

  const handled = new Set([...done, ...skipped]);
  pendingTelegram.value = pendingTelegram.value.filter((f) => !handled.has(f.id));

  try {
    telegram.value = (await axios.get<TelegramSummary>('/dashboard/telegram')).data;
  } catch (error) {
    console.error(error);
  }
}

/** Steam friends waiting for the owner (persisted on the server, listed again after every refresh until acted on). */
const pendingSteam = ref<PendingSteamFriend[]>([]);
const steamBusy = ref(false);

/** The list is only worth fetching once Steam is logged in and there is a field to put the IDs in. */
const steamEnabled = computed(() => steam.value.configured && steam.value.field !== null);

async function loadPendingSteam(): Promise<void> {
  if (!steamEnabled.value) {
    pendingSteam.value = [];
    return;
  }

  try {
    const { data } = await axios.get<{ friends: PendingSteamFriend[] }>('/dashboard/steam/friends');
    pendingSteam.value = data.friends;
  } catch (error) {
    console.error(error);
  }
}

/** Would adding this Steam id to that connection need the single identifier turned into a list? */
function steamNeedsConversion(connectionId: string, steamId: string): boolean {
  const field = steam.value.field;
  if (!field || field.type !== 'identifier') return false;

  const value = connections.value.find((c) => c.id === connectionId)?.attribute_values.find((v) => v.attribute_definition_id === field.id);

  return holdsOtherId(value?.identifier_value, steamId);
}

/**
 * Carries out the owner's choices for pending Steam friends: a new connection (named after them),
 * the contact's ID added to an existing one, or a dismissal. Same rules as the Discord list: a
 * single-identifier field that already holds a different ID is turned into a list after confirming,
 * and a contact whose request fails stays pending.
 */
async function applySteamDecisions(decisions: FriendDecision[]): Promise<void> {
  if (!dataReady.value) return;
  let field = steam.value.field;
  if (steamBusy.value || !field || decisions.length === 0) return;

  const contacts = new Map(pendingSteam.value.map((f) => [f.id, f]));
  const chosen = decisions.filter((d) => contacts.has(d.friendId));

  steamBusy.value = true;
  let created = 0;
  let linked = 0;
  let dismissed = 0;
  let failed = 0;
  const done: string[] = [];
  const skipped: string[] = [];

  try {
    // Two ways to need a list: a chosen connection already holds a different ID, or this batch puts two different IDs on the same one.
    const conflicts = chosen.some((d) => d.choice !== 'new' && d.choice !== 'skip' && steamNeedsConversion(d.choice, contacts.get(d.friendId)!.steam_user_id))
      || (field.type === 'identifier' && batchNeedsList(chosen.map((d) => ({ choice: d.choice, externalId: contacts.get(d.friendId)!.steam_user_id }))));

    if (conflicts) {
      const confirmed = await requestConfirm({
        title: 'Turn the Steam ID field into a list?',
        message: 'At least one connection you chose already has, or is about to get, a different Steam ID, and the field holds only one. It becomes an identifier list first (every connection keeps its ID as a one-entry list). This cannot be undone.',
        confirmText: 'Convert and continue',
        variant: 'primary',
      });
      if (!confirmed) return;

      await migrateDefinition(field.id, 'identifier_list');

      if (definitionItems.value.find((d) => d.id === field!.id)?.type !== 'identifier_list') {
        friendNotice.value = definitionError.value ?? 'The Steam ID field could not be turned into a list, so nothing was changed.';
        return;
      }

      field = { ...field, type: 'identifier_list' };
      steam.value = { ...steam.value, field };
    }

    for (const decision of chosen) {
      const contact = contacts.get(decision.friendId)!;

      try {
        if (decision.choice === 'skip') {
          skipped.push(contact.id);
          dismissed++;
        } else if (decision.choice === 'new') {
          await createFriendConnection(steamFriendName(contact), contact.steam_user_id, field, null);
          done.push(contact.id);
          created++;
        } else {
          const connection = connections.value.find((c) => c.id === decision.choice);

          if (connection && (await linkFriend(connection, contact.steam_user_id, field)) === 'linked') {
            done.push(contact.id);
            linked++;
          } else {
            failed++;
          }
        }
      } catch (error) {
        console.error(error);
        failed++;
      }
    }

    if (done.length || skipped.length) {
      await axios.post('/dashboard/steam/friends/complete', { ids: done, skipped });
    }
  } catch (error) {
    console.error(error);
  } finally {
    steamBusy.value = false;
  }

  showFriendNotice(created, linked, dismissed, failed, 'Steam friends');

  const handled = new Set([...done, ...skipped]);
  pendingSteam.value = pendingSteam.value.filter((f) => !handled.has(f.id));

  try {
    steam.value = (await axios.get<SteamSummary>('/dashboard/steam')).data;
  } catch (error) {
    console.error(error);
  }
}

/** Connections whose linked VRChat accounts have a note waiting to be carried over (see VrchatNotesPanel). */
const noteImports = computed<NoteImportItem[]>(() =>
  connections.value.flatMap((connection) => {
    const notes = (vrchat.value.profiles[connection.id] ?? [])
      .filter((p) => p.note)
      .map((p) => ({ vrchatId: p.vrchat_user_id, note: p.note as string }));

    return notes.length ? [{ connectionId: connection.id, name: decryptedNames.value[connection.id] ?? '', notes }] : [];
  }),
);
const notesBusy = ref(false);
const notesProgress = ref('');

/**
 * The notes field (notes used to be a built-in property of a connection; see notesField.ts). Its first
 * call creates it, so a user with no notes gets it the first time something needs it.
 */
const notesFieldId = ref<string | null>(props.notesFieldId ?? null);

const notesDeps: NotesFieldDeps<ConnectionRow> = {
  fieldId: () => notesFieldId.value,
  connections: () => connections.value,
  getRecordKey,
  createRecordKey,
  encrypt: encryptString,
  decrypt: decryptString,
  post: async (body) => (await axios.post<NotesFieldResponse<ConnectionRow>>('/dashboard/connections/notes-field', body)).data,
  apply: async (response) => {
    const { definition } = response;
    notesFieldId.value = definition.id;

    if (!definitionItems.value.some((d) => d.id === definition.id)) {
      let label: string | undefined = response.created ? NOTES_FIELD_LABEL : undefined;
      if (label === undefined) {
        try {
          label = await decryptString(await getRecordKey(definition.id), definition.label_ciphertext);
        } catch (error) {
          console.error(error);
        }
      }

      definitionItems.value.push({ ...definition, options: [], label });
      if (label !== undefined) await placeAndSave(definitionItems, 'attributes', definition.id, labelOfItem);
    }

    for (const updated of response.connections) onConnectionUpdated(updated);
  },
};

const movingNotes = ref(false);

/** One time per owner, as soon as the vault is unlocked: old built-in notes become values of the Notes field. */
async function moveOldNotes(): Promise<void> {
  if (movingNotes.value || !dataReady.value) return;

  movingNotes.value = true;
  try {
    await moveLegacyNotes(notesDeps);
  } catch (error) {
    console.error(error);
  } finally {
    movingNotes.value = false;
  }
}

watch(dataReady, (ready) => {
  if (ready) void moveOldNotes();
}, { immediate: true });

/** Another connection's stored ciphertext in a relationship field, so a save can rewrite that connection's side too. */
function peerCiphertext(connectionId: string, definitionId: string): string | null {
  return connections.value.find((c) => c.id === connectionId)?.attribute_values.find((v) => v.attribute_definition_id === definitionId)?.value_ciphertext ?? null;
}

/** A save rewrote these connections' sides of relationship fields: keep the page's copy of them current. */
function onPeersUpdated(updates: PeerUpdate[]): void {
  for (const update of updates) {
    const index = connections.value.findIndex((c) => c.id === update.connection_id);
    if (index === -1) continue;

    const connection = connections.value[index];
    const others = connection.attribute_values.filter((v) => v.attribute_definition_id !== update.attribute_definition_id);
    connections.value[index] = {
      ...connection,
      attribute_values: update.value_ciphertext === null
        ? others
        : [...others, { attribute_definition_id: update.attribute_definition_id, value_ciphertext: update.value_ciphertext }],
    };
  }
}

const relationshipsDeps: RelationshipsDeps<ConnectionRow> = {
  fieldId: () => relationshipsFieldId.value,
  edges: () => legacyEdges.value,
  connections: () => connections.value,
  getRecordKey,
  createRecordKey,
  encrypt: encryptString,
  decrypt: decryptString,
  post: async (body) => (await axios.post<RelationshipsResponse<ConnectionRow>>('/dashboard/connections/relationships-field', body)).data,
  apply: async (response) => {
    const { definition } = response;
    relationshipsFieldId.value = definition.id;

    if (!definitionItems.value.some((d) => d.id === definition.id)) {
      let label: string | undefined = response.created ? RELATIONSHIPS_FIELD_LABEL : undefined;
      if (label === undefined) {
        try {
          label = await decryptString(await getRecordKey(definition.id), definition.label_ciphertext);
        } catch (error) {
          console.error(error);
        }
      }

      definitionItems.value.push({ ...definition, options: [], label });
      if (label !== undefined) await placeAndSave(definitionItems, 'attributes', definition.id, labelOfItem);
    }

    for (const updated of response.connections) onConnectionUpdated(updated);
  },
  finished: () => {
    legacyEdges.value = [];
  },
};

const movingRelationships = ref(false);

/** One time per owner, on the first unlock after the change: the old plaintext edges become a Relationships field. */
async function moveOldRelationships(): Promise<void> {
  if (movingRelationships.value || !dataReady.value) return;

  movingRelationships.value = true;
  try {
    await moveLegacyRelationships(relationshipsDeps);
  } catch (error) {
    console.error(error);
  } finally {
    movingRelationships.value = false;
  }
}

watch(dataReady, (ready) => {
  if (ready) void moveOldRelationships();
}, { immediate: true });

/**
 * Appends each waiting VRChat note to the connection's Notes field, on a new line, in this
 * browser (the notes are end-to-end encrypted), then tells the server which ones are done
 * so it can forget the plaintext. A connection whose notes can't be read or saved is left
 * as it was and stays waiting.
 */
async function importVrchatNotes(): Promise<void> {
  if (!dataReady.value) return;
  if (notesBusy.value || !dataReady.value) return;

  const work = noteImports.value;
  notesBusy.value = true;
  let appended = 0;
  let failed = 0;
  const imported: { connection_id: string; vrchat_user_id: string; note: string }[] = [];

  try {
    // Any note still in the old built-in place goes into the field first, so nothing is overwritten below.
    await moveLegacyNotes(notesDeps);

    const updates: { connectionId: string; text: string; imports: typeof imported }[] = [];

    for (const [index, item] of work.entries()) {
      notesProgress.value = `${index + 1} of ${work.length}`;
      const connection = connections.value.find((c) => c.id === item.connectionId);

      try {
        if (!connection) continue;

        let text = await notesTextOf(notesDeps, connection);
        let changed = false;

        for (const n of item.notes) {
          const next = appendNote(text, n.note);
          text = next.text;
          changed ||= next.changed;
        }

        const entries = item.notes.map((n) => ({ connection_id: connection.id, vrchat_user_id: n.vrchatId, note: n.note }));

        if (changed) updates.push({ connectionId: connection.id, text, imports: entries });
        else imported.push(...entries);
      } catch (error) {
        console.error(error);
        failed++;
      }
    }

    // One save for all of them (creating the field first if this is the first note ever). If it fails
    // none of them are marked done, so they all stay waiting.
    if (updates.length > 0) {
      try {
        await saveNotes(notesDeps, updates.map(({ connectionId, text }) => ({ connectionId, text })));
        appended = updates.length;
        for (const update of updates) imported.push(...update.imports);
      } catch (error) {
        console.error(error);
        failed += updates.length;
      }
    }

    for (let i = 0; i < imported.length; i += 500) {
      await axios.post('/dashboard/vrchat/notes/imported', { imported: imported.slice(i, i + 500) });
    }
  } catch (error) {
    console.error(error);
  } finally {
    notesBusy.value = false;
    notesProgress.value = '';
  }

  friendNotice.value = `VRChat notes: added to ${appended} connection${appended === 1 ? '' : 's'}`
    + `${imported.length > appended ? `, ${imported.length - appended} already there` : ''}`
    + `${failed ? `; ${failed} could not be imported and ${failed === 1 ? 'is' : 'are'} still waiting` : ''}.`;

  try {
    vrchat.value = (await axios.get<VrchatSummary>('/dashboard/vrchat')).data;
  } catch (error) {
    console.error(error);
  }
}

watch(vaultUnlocked, prepareFriendMatching);
onMounted(async () => {
  await Promise.all([loadPendingFriends(), loadPendingDiscord(), loadPendingTelegram(), loadPendingSteam()]);
  await prepareFriendMatching();
});

/** A saved connection comes back with the VRChat accounts that were looked up as part of the save: show them at once. */
function applyVrchatProfiles(row: ConnectionRow): void {
  // The same save also reports the Discord accounts on it (placeholders, or looked up when the server can).
  if (row.discord_profiles) onDiscordSynced(row.id, row.discord_profiles);
  if (row.telegram_profiles) onTelegramProfiles(row.id, row.telegram_profiles);
  if (row.steam_profiles) onSteamProfiles(row.id, row.steam_profiles);
  if (!row.vrchat_profiles) return;

  vrchat.value = { ...vrchat.value, profiles: { ...vrchat.value.profiles, [row.id]: row.vrchat_profiles } };
}

function onConnectionUpdated(updated: ConnectionRow): void {
  const index = connections.value.findIndex((c) => c.id === updated.id);
  if (index !== -1) connections.value[index] = updated;
  applyVrchatProfiles(updated);
}

/** A saved connection whose name changed: show the new name in the list and move it to its alphabetical place. */
function onConnectionRenamed(id: string, name: string): void {
  decryptedNames.value[id] = name;
  void placeAndSave(connections, 'connections', id, labelOfConnection);
}

function onConnectionDeleted(id: string): void {
  connections.value = connections.value.filter((c) => c.id !== id);
  if (selectedConnectionId.value === id) selectedConnectionId.value = null;
  void clearOrphanedReferences();
}

/**
 * 'connection'-type values hold the target's id inside E2EE ciphertext, so the
 * server can't foreign-key or cascade them. This is the client-side stand-in:
 * decrypt every such value, and for those pointing at a connection that no
 * longer exists, ask the server to drop that row. Runs after every delete and
 * on demand; idempotent. Rendering also tolerates orphans, so a failure here
 * only leaves a "(deleted connection)" label behind.
 */
async function clearOrphanedReferences(): Promise<number> {
  const liveIds = new Set(connections.value.map((c) => c.id));
  let cleared = 0;
  for (const definition of definitions.value.filter((d) => d.type === 'connection')) {
    const orphaned: string[] = [];
    for (const connection of connections.value) {
      const row = connection.attribute_values.find((v) => v.attribute_definition_id === definition.id);
      if (!row?.value_ciphertext) continue;
      try {
        const target = await decryptString(await getRecordKey(connection.id), row.value_ciphertext);
        if (!liveIds.has(target)) orphaned.push(connection.id);
      } catch (error) {
        console.error(error);
      }
    }
    for (let i = 0; i < orphaned.length; i += 500) {
      const chunk = orphaned.slice(i, i + 500);
      try {
        await axios.post(`/dashboard/connection-attribute-definitions/${definition.id}/clear-values`, { connection_ids: chunk });
        const gone = new Set(chunk);
        connections.value = connections.value.map((c) => gone.has(c.id)
          ? { ...c, attribute_values: c.attribute_values.filter((v) => v.attribute_definition_id !== definition.id) }
          : c);
        cleared += chunk.length;
      } catch (error) {
        console.error(error);
      }
    }
  }
  cleared += await clearOrphanedRelationships(liveIds);
  return cleared;
}

/**
 * Relationship lists live inside E2EE ciphertext too, and a deleted connection's id lingers in the other
 * connections' lists. Rewrites each affected list without the dead ids (the server only checks that nothing
 * changed since, and reports a changed one as a conflict, which the next sweep sees again).
 */
async function clearOrphanedRelationships(liveIds: Set<string>): Promise<number> {
  let cleared = 0;
  for (const definition of definitions.value.filter((d) => d.type === 'relationship')) {
    const values: { connection_id: string; value_ciphertext: string | null; base_ciphertext: string }[] = [];
    for (const connection of connections.value) {
      const row = connection.attribute_values.find((v) => v.attribute_definition_id === definition.id);
      if (!row?.value_ciphertext) continue;
      try {
        const key = await getRecordKey(connection.id);
        const entries = listEntries(await decryptString(key, row.value_ciphertext));
        const live = entries.filter((id) => liveIds.has(id));
        if (live.length === entries.length) continue;

        values.push({
          connection_id: connection.id,
          value_ciphertext: live.length === 0 ? null : await encryptString(key, paddedListText(live.join('\n'))),
          base_ciphertext: row.value_ciphertext,
        });
      } catch (error) {
        console.error(error);
      }
    }
    for (let i = 0; i < values.length; i += VALUES_PER_CALL) {
      const chunk = values.slice(i, i + VALUES_PER_CALL);
      try {
        const { data } = await axios.post<{ conflicts: Record<string, string | null> }>(`/dashboard/connection-attribute-definitions/${definition.id}/rewrite-values`, { values: chunk });
        const written = chunk.filter((v) => !(v.connection_id in data.conflicts));
        onPeersUpdated(written.map((v) => ({ connection_id: v.connection_id, attribute_definition_id: definition.id, value_ciphertext: v.value_ciphertext })));
        cleared += written.length;
      } catch (error) {
        console.error(error);
      }
    }
  }
  return cleared;
}

async function sweepOrphans(): Promise<void> {
  if (!dataReady.value) return;
  copyBusy.value = true;
  copyStatus.value = 'Checking references…';
  try {
    const cleared = await clearOrphanedReferences();
    copyStatus.value = `Removed ${cleared} reference${cleared === 1 ? '' : 's'} to deleted connections.`;
  } finally {
    copyBusy.value = false;
  }
}

async function addSource(name: string): Promise<void> {
  if (!dataReady.value) return;
  try {
    const id = crypto.randomUUID();
    const key = await createRecordKey(id);
    const nameCiphertext = await encryptString(key, name);
    await axios.post('/dashboard/connection-sources', { id, name_ciphertext: nameCiphertext });
    sourceItems.value.push({ id, category_id: null, name_ciphertext: nameCiphertext, label: name, previous_names: [] });
    await placeAndSave(sourceItems, 'sources', id, labelOfItem);
  } catch (error) {
    console.error(error);
  }
}

/**
 * A source's introducers live in the connections' own primary introducer field, so changing them rewrites those
 * connections' values (each E2EE under that connection's own key): the source is added to or dropped from each list.
 */
async function introducerMirrors(sourceId: string, introducers: string[]): Promise<(PeerUpdate & { base_ciphertext: string | null })[]> {
  const fieldId = props.primaryIntroducerFieldId;
  if (!fieldId) return [];

  const before = new Set(sourceIntroducers.value[sourceId] ?? []);
  const after = new Set(introducers);
  const mirrors: (PeerUpdate & { base_ciphertext: string | null })[] = [];

  for (const connectionId of new Set([...before, ...after])) {
    if (before.has(connectionId) === after.has(connectionId)) continue;

    const connection = connections.value.find((c) => c.id === connectionId);
    if (!connection) continue;

    const base = connection.attribute_values.find((v) => v.attribute_definition_id === fieldId)?.value_ciphertext ?? null;
    const key = await getRecordKey(connectionId);
    const current = base ? listEntries(await decryptString(key, base)) : [];
    const next = after.has(connectionId) ? [...new Set([...current, sourceId])] : current.filter((entry) => entry !== sourceId);
    const padded = paddedListText(next.join('\n'));

    mirrors.push({
      connection_id: connectionId,
      attribute_definition_id: fieldId,
      value_ciphertext: padded === '' ? null : await encryptString(key, padded),
      base_ciphertext: base,
    });
  }

  return mirrors;
}

async function updateSource(id: string, name: string, categoryId: string | null, icon: string | null, colorKey: string | null, introducers: string[] | null, previousNames: string[]): Promise<void> {
  if (!dataReady.value) return;
  try {
    const mirrors = introducers ? await introducerMirrors(id, introducers) : [];
    const key = await getRecordKey(id);
    const nameCiphertext = await encryptString(key, name);
    const iconCiphertext = icon ? await encryptString(key, icon) : null;
    const previousNamesCiphertext = previousNames.length ? await encryptString(key, paddedListText(previousNames.join('\n'))) : null;
    await axios.patch(`/dashboard/connection-sources/${id}`, {
      name_ciphertext: nameCiphertext,
      icon_ciphertext: iconCiphertext,
      previous_names_ciphertext: previousNamesCiphertext,
      color_key: colorKey,
      category_id: categoryId,
      ...(mirrors.length ? { mirror_values: mirrors } : {}),
    });
    onPeersUpdated(mirrors.map(({ base_ciphertext: _base, ...update }) => update));
    const source = sourceItems.value.find((s) => s.id === id);
    if (source) {
      source.name_ciphertext = nameCiphertext;
      source.icon_ciphertext = iconCiphertext;
      source.icon = icon;
      source.previous_names_ciphertext = previousNamesCiphertext;
      source.previous_names = previousNames;
      source.color_key = colorKey;
      source.label = name;
      source.category_id = categoryId;
      await placeAndSave(sourceItems, 'sources', id, labelOfItem);
    }
  } catch (error) {
    console.error(error);
  }
}

async function removeSource(id: string): Promise<void> {
  if (!dataReady.value) return;
  try {
    await axios.delete(`/dashboard/connection-sources/${id}`);
    sourceItems.value = sourceItems.value.filter((s) => s.id !== id);
    // The server dropped the source from its connections; mirror that, or a later save would send the dead id along.
    for (const connection of connections.value) {
      if (connection.source_ids.includes(id)) connection.source_ids = connection.source_ids.filter((sourceId) => sourceId !== id);
    }
  } catch (error) {
    console.error(error);
  }
}

async function addCategory(name: string): Promise<void> {
  if (!dataReady.value) return;
  try {
    const id = crypto.randomUUID();
    const key = await createRecordKey(id);
    const nameCiphertext = await encryptString(key, name);
    await axios.post('/dashboard/connection-source-categories', { id, name_ciphertext: nameCiphertext });
    categoryItems.value.push({ id, color_key: null, name_ciphertext: nameCiphertext, icon_ciphertext: null, icon: null, label: name });
    await placeAndSave(categoryItems, 'categories', id, labelOfItem);
  } catch (error) {
    console.error(error);
  }
}

async function updateCategory(id: string, name: string, colorKey: string | null, icon: string | null): Promise<void> {
  if (!dataReady.value) return;
  try {
    const key = await getRecordKey(id);
    const nameCiphertext = await encryptString(key, name);
    const iconCiphertext = icon ? await encryptString(key, icon) : null;
    await axios.patch(`/dashboard/connection-source-categories/${id}`, {
      name_ciphertext: nameCiphertext,
      icon_ciphertext: iconCiphertext,
      color_key: colorKey,
    });
    const category = categoryItems.value.find((c) => c.id === id);
    if (category) {
      category.name_ciphertext = nameCiphertext;
      category.icon_ciphertext = iconCiphertext;
      category.icon = icon;
      category.label = name;
      category.color_key = colorKey;
      await placeAndSave(categoryItems, 'categories', id, labelOfItem);
    }
  } catch (error) {
    console.error(error);
  }
}

async function removeCategory(id: string): Promise<void> {
  if (!dataReady.value) return;
  try {
    await axios.delete(`/dashboard/connection-source-categories/${id}`);
    categoryItems.value = categoryItems.value.filter((c) => c.id !== id);
  } catch (error) {
    console.error(error);
  }
}

/** Returns the new field's id, or null when it could not be created. */
async function addDefinition(label: string, type: string, choices: string[]): Promise<string | null> {
  if (!dataReady.value) return null;
  try {
    const id = crypto.randomUUID();
    const key = await createRecordKey(id);
    const optionsCiphertext = type === 'radio' || type === 'multi_choice' ? await encryptString(key, JSON.stringify({ choices })) : null;
    const labelCiphertext = await encryptString(key, label);
    await axios.post('/dashboard/connection-attribute-definitions', {
      id,
      label_ciphertext: labelCiphertext,
      type,
      options_ciphertext: optionsCiphertext,
    });
    definitionItems.value.push({ id, type, label_ciphertext: labelCiphertext, options_ciphertext: optionsCiphertext, icon_rules_ciphertext: null, label, options: choices });
    await placeAndSave(definitionItems, 'attributes', id, labelOfItem);
    return id;
  } catch (error) {
    console.error(error);
    return null;
  }
}

/** The target field doesn't exist yet: make it, then run the usual (non-destructive) copy into it. */
async function createIdentifierAndCopy(sourceId: string, label: string): Promise<void> {
  if (!dataReady.value) return;
  const id = await addDefinition(label, 'identifier', []);

  if (id === null) {
    copyStatus.value = 'Could not create the identifier field.';
    return;
  }

  await copyToIdentifier(sourceId, id);
}

const copyStatus = ref<string | null>(null);
const copyBusy = ref(false);

/**
 * Decrypts every connection's value for the source text definition locally,
 * then sends the plaintext to the fill-identifiers endpoint (identifiers are
 * §0.2-tier, not E2EE). Only connections whose identifier is currently empty
 * are sent, and the server re-checks that, so re-running is a no-op.
 */
async function copyToIdentifier(sourceId: string, targetId: string): Promise<void> {
  if (!dataReady.value) return;
  copyBusy.value = true;
  copyStatus.value = 'Decrypting…';
  try {
    const pending: { connection_id: string; identifier_value: string }[] = [];
    for (const connection of connections.value) {
      const existing = connection.attribute_values.find((v) => v.attribute_definition_id === targetId);
      if (existing?.identifier_value) continue;
      const source = connection.attribute_values.find((v) => v.attribute_definition_id === sourceId);
      if (!source?.value_ciphertext) continue;
      try {
        const value = (await decryptString(await getRecordKey(connection.id), source.value_ciphertext)).trim();
        if (value) pending.push({ connection_id: connection.id, identifier_value: value });
      } catch (error) {
        console.error(error);
      }
    }

    const filled = new Map(pending.map((p) => [p.connection_id, p.identifier_value]));
    const written = new Set<string>();
    for (let i = 0; i < pending.length; i += 500) {
      copyStatus.value = `Copying ${Math.min(i + 500, pending.length)} of ${pending.length}…`;
      const { data } = await axios.post(`/dashboard/connection-attribute-definitions/${targetId}/fill-identifiers`, {
        values: pending.slice(i, i + 500),
      });
      for (const id of data.filled as string[]) written.add(id);
    }

    connections.value = connections.value.map((c) => {
      const value = filled.get(c.id);
      if (!written.has(c.id) || value === undefined) return c;
      return {
        ...c,
        attribute_values: [
          ...c.attribute_values.filter((v) => v.attribute_definition_id !== targetId),
          { attribute_definition_id: targetId, value_ciphertext: null, identifier_value: value },
        ],
      };
    });
    copyStatus.value = `Copied ${written.size} value${written.size === 1 ? '' : 's'}; ${connections.value.length - written.size} skipped (already set or no source value).`;
  } catch (error) {
    console.error(error);
    copyStatus.value = 'Copy failed — nothing already written was changed; you can safely retry.';
  } finally {
    copyBusy.value = false;
  }
}

async function renameDefinition(id: string, label: string): Promise<void> {
  if (!dataReady.value) return;
  try {
    const key = await getRecordKey(id);
    const labelCiphertext = await encryptString(key, label);
    await axios.patch(`/dashboard/connection-attribute-definitions/${id}`, { label_ciphertext: labelCiphertext });
    const definition = definitionItems.value.find((d) => d.id === id);
    if (definition) {
      definition.label_ciphertext = labelCiphertext;
      definition.label = label;
      await placeAndSave(definitionItems, 'attributes', id, labelOfItem);
    }
  } catch (error) {
    console.error(error);
  }
}

/** The panel passes the choices as they should be: the existing ones (possibly reordered), new ones, minus any it let the owner delete because no connection holds them. */
async function updateDefinitionOptions(id: string, choices: string[]): Promise<void> {
  if (!dataReady.value) return;
  try {
    const key = await getRecordKey(id);
    const optionsCiphertext = await encryptString(key, JSON.stringify({ choices }));
    const definition = definitionItems.value.find((d) => d.id === id);

    // Rules that name a deleted choice lose it in the same step; a rule left with none is removed.
    let rulesCiphertext: string | null = null;
    const parsed = ruleSets.value[id];
    if (parsed?.kind === 'ok') {
      const rules = parsed.set.rules.flatMap((rule) => {
        if (rule.condition.op !== 'choiceIn') return [rule];
        const kept = rule.condition.choices.filter((c) => choices.includes(c));
        if (kept.length === rule.condition.choices.length) return [rule];

        return kept.length === 0 ? [] : [{ ...rule, condition: { ...rule.condition, choices: kept } }];
      });
      if (rules.length !== parsed.set.rules.length || rules.some((rule, i) => rule !== parsed.set.rules[i])) {
        rulesCiphertext = await encryptString(key, serializeIconRules({ ...parsed.set, rules }));
      }
    }

    await axios.patch(`/dashboard/connection-attribute-definitions/${id}`, {
      options_ciphertext: optionsCiphertext,
      ...(rulesCiphertext ? { icon_rules_ciphertext: rulesCiphertext } : {}),
    });
    if (definition) {
      definition.options_ciphertext = optionsCiphertext;
      definition.options = choices;
      if (rulesCiphertext) definition.icon_rules_ciphertext = rulesCiphertext;
    }
  } catch (error) {
    console.error(error);
  }
}

/** Icon rules: the whole rule set is one E2EE blob under the field's own record key. */
async function saveIconRules(id: string, set: IconRuleSet): Promise<void> {
  if (!dataReady.value) return;
  try {
    const key = await getRecordKey(id);
    const ciphertext = await encryptString(key, serializeIconRules(set));
    await axios.patch(`/dashboard/connection-attribute-definitions/${id}`, { icon_rules_ciphertext: ciphertext });
    const definition = definitionItems.value.find((d) => d.id === id);
    if (definition) definition.icon_rules_ciphertext = ciphertext;
  } catch (error) {
    console.error(error);
  }
}

/** The panel has already asked for confirmation. The server still refuses a field a site feature depends on. */
async function removeDefinition(id: string): Promise<void> {
  if (!dataReady.value) return;
  definitionError.value = null;

  try {
    await axios.delete(`/dashboard/connection-attribute-definitions/${id}`);
    definitionItems.value = definitionItems.value.filter((d) => d.id !== id);

    // The server deleted every connection's value for it.
    connections.value = connections.value.map((c) => ({
      ...c,
      attribute_values: c.attribute_values.filter((v) => v.attribute_definition_id !== id),
    }));
  } catch (error) {
    console.error(error);
    if (axios.isAxiosError(error) && error.response?.status === 422) {
      definitionError.value = error.response.data?.errors?.definition?.[0] ?? 'This field cannot be deleted right now.';
    }
  }
}

interface MigrateOptions {
  /** identifier list to identifier: keep the first entry, or join them all. */
  strategy?: string;
  /** The owner agreed to unbind the features the new type can't serve. */
  releaseBindings?: boolean;
}

/** What a value of this field looks like once migrated; every other column is null, as the server writes it. */
type MigratedPatch = Partial<ConnectionRow['attribute_values'][number]>;

/** The plaintext-to-plaintext changes the server does alone; mirrored here so nothing needs a reload. */
function plainPatch(row: ConnectionRow['attribute_values'][number], to: string, strategy?: string): MigratedPatch | null {
  if (to === 'identifier_list') {
    const value = (row.identifier_value ?? '').trim();
    return value ? { identifier_list_value: [value] } : null;
  }

  const entries = (row.identifier_list_value ?? []).map((e) => e.trim()).filter((e) => e !== '');
  if (entries.length === 0) return null;

  return { identifier_value: (strategy === 'join' ? entries.join(', ') : entries[0]!).slice(0, 1000) };
}

/**
 * Changes a field's type in place (the Migrate field section; paths are the server's FieldMigrations). Values that
 * are E2EE can only be converted here: each is decrypted, converted (fieldMigrations.ts) and encrypted again, then the
 * server swaps them all in, flips the type and replaces the choices / icon rules in one all-or-nothing step. It
 * refuses (409) if any value changed since this page read it; a value that can't be decrypted aborts before anything is
 * sent. Returns whether the field was migrated.
 */
async function migrateDefinition(id: string, to: string, options: MigrateOptions = {}): Promise<boolean> {
  if (!dataReady.value) return false;
  definitionError.value = null;
  const definition = definitionItems.value.find((d) => d.id === id);
  const path = props.fieldMigrations.find((p) => p.from === definition?.type && p.to === to);
  if (!definition || !path) {
    definitionError.value = 'This field can\'t be migrated to that type.';
    return false;
  }

  copyBusy.value = true;

  try {
    const from = definition.type;
    const definitionKey = await getRecordKey(id);
    const values: Record<string, unknown>[] = [];
    const patches = new Map<string, MigratedPatch | null>();

    for (const connection of connections.value) {
      const row = connection.attribute_values.find((v) => v.attribute_definition_id === id);
      if (!row) continue;

      if (path.tier === 'plain') {
        patches.set(connection.id, plainPatch(row, to, options.strategy));
        continue;
      }

      const key = await getRecordKey(connection.id);
      // A value that can't be decrypted aborts everything: sending it as blank would delete it.
      const plain = row.value_ciphertext ? await decryptString(key, row.value_ciphertext) : '';

      if (path.tier === 'to_e2ee') {
        const text = from === 'boolean' ? choiceOfBoolean(row.boolean_value) : listTextOf(row.identifier_list_value ?? []);
        const entry: Record<string, unknown> = { connection_id: connection.id, value_ciphertext: text === '' ? null : await encryptString(key, text) };
        if (from === 'boolean') entry.base_boolean = row.boolean_value === true;
        else entry.base_identifier_list = row.identifier_list_value ?? [];
        values.push(entry);
        patches.set(connection.id, entry.value_ciphertext ? { value_ciphertext: entry.value_ciphertext as string } : null);
      } else if (path.tier === 'to_plain') {
        const entries = to === 'identifier_list' ? identifierEntriesOf(plain) : null;
        const identifier = entries === null ? identifierOf(plain) : null;
        values.push({
          connection_id: connection.id,
          base_ciphertext: row.value_ciphertext,
          ...(entries === null ? { identifier_value: identifier } : { identifier_list_value: entries }),
        });
        const filled = entries === null ? identifier !== '' : entries.length > 0;
        patches.set(connection.id, !filled ? null : entries === null ? { identifier_value: identifier } : { identifier_list_value: entries });
      } else {
        const text = convertedText(from, to, plain);
        const ciphertext = text === '' ? null : await encryptString(key, text);
        values.push({ connection_id: connection.id, base_ciphertext: row.value_ciphertext, value_ciphertext: ciphertext });
        patches.set(connection.id, ciphertext ? { value_ciphertext: ciphertext } : null);
      }
    }

    // A choice field becoming a multiple choice one keeps its choices (the server keeps the blob too).
    const keepChoices = to === 'multi_choice';
    const choices = keepChoices ? [...definition.options] : to === 'radio' ? [...BOOLEAN_CHOICES] : [];
    const optionsCiphertext = keepChoices ? definition.options_ciphertext : to === 'radio' ? await encryptString(definitionKey, JSON.stringify({ choices })) : null;

    // Rules that make no sense for the new type would be ignored silently; drop them in the same step.
    let iconRulesCiphertext: string | null = null;
    const parsedRules = ruleSets.value[id];
    if (parsedRules?.kind === 'ok') {
      const kept = rulesFor(parsedRules.set, to);
      if (kept.rules.length !== parsedRules.set.rules.length) iconRulesCiphertext = await encryptString(definitionKey, serializeIconRules(kept));
    }

    const { data } = await axios.post(`/dashboard/connection-attribute-definitions/${id}/migrate`, {
      to,
      strategy: options.strategy,
      ...(path.tier === 'plain' ? {} : { values }),
      options_ciphertext: optionsCiphertext,
      icon_rules_ciphertext: iconRulesCiphertext,
      release_bindings: options.releaseBindings === true,
    });

    definition.type = to;
    definition.options_ciphertext = optionsCiphertext;
    definition.options = choices;
    if (iconRulesCiphertext) definition.icon_rules_ciphertext = iconRulesCiphertext;

    connections.value = connections.value.map((c) => ({
      ...c,
      attribute_values: c.attribute_values.flatMap((v) => {
        if (v.attribute_definition_id !== id) return [v];
        const patch = patches.get(c.id);
        if (!patch) return [];
        return [{ attribute_definition_id: id, value_ciphertext: null, identifier_value: null, identifier_list_value: null, boolean_value: null, ...patch }];
      }),
    }));

    if ((data.released as string[]).length > 0) router.reload({ only: ['fieldFeatures'] });

    return true;
  } catch (error) {
    console.error(error);
    definitionError.value = axios.isAxiosError(error)
      ? (error.response?.data?.errors?.definition?.[0] ?? error.response?.data?.message ?? 'This field could not be migrated.')
      : 'A value could not be decrypted, so nothing was migrated.';

    return false;
  } finally {
    copyBusy.value = false;
  }
}

</script>

<template>
  <Head title="Connections" />

  <PageHeader title="Connections" subtitle="Your private CRM, end-to-end encrypted." />

  <BAlert :model-value="friendNotice !== ''" variant="success" dismissible @close="friendNotice = ''">
    {{ friendNotice }}
  </BAlert>
  <VrchatNotesPanel
    v-if="noteImports.length"
    :items="noteImports"
    :ready="dataReady"
    :busy="notesBusy"
    :progress="notesProgress"
    @import="importVrchatNotes"
  />
  <PendingFriendsPanel
    v-if="friendsEnabled && pendingFriends.length"
    :friends="pendingFriends"
    :candidates="friendCandidates"
    :ready="friendsReady && dataReady"
    :unlocked="vaultUnlocked"
    :single-field="vrchat.field?.type === 'identifier'"
    :needs-conversion="friendNeedsConversion"
    :busy="friendsBusy"
    @apply="applyFriendDecisions"
  />
  <PendingDiscordFriendsPanel
    v-if="discordEnabled && pendingDiscord.length"
    :friends="pendingDiscord"
    :candidates="friendCandidates"
    :ready="friendsReady && dataReady"
    :unlocked="vaultUnlocked"
    :single-field="discord.field?.type === 'identifier'"
    :needs-conversion="discordNeedsConversion"
    :busy="discordBusy"
    @apply="applyDiscordDecisions"
    @avatar-failed="refreshDiscordFriend"
  />
  <PendingTelegramContactsPanel
    v-if="telegramEnabled && pendingTelegram.length"
    :friends="pendingTelegram"
    :candidates="friendCandidates"
    :ready="friendsReady && dataReady"
    :unlocked="vaultUnlocked"
    :single-field="telegram.field?.type === 'identifier'"
    :needs-conversion="telegramNeedsConversion"
    :busy="telegramBusy"
    @apply="applyTelegramDecisions"
  />
  <PendingSteamFriendsPanel
    v-if="steamEnabled && pendingSteam.length"
    :friends="pendingSteam"
    :candidates="friendCandidates"
    :ready="friendsReady && dataReady"
    :unlocked="vaultUnlocked"
    :single-field="steam.field?.type === 'identifier'"
    :needs-conversion="steamNeedsConversion"
    :busy="steamBusy"
    @apply="applySteamDecisions"
  />
  <BCard id="connections-workspace" class="mb-4">
    <BTabs v-model="pageTab" pills no-fade content-class="pt-3">
      <BTab :id="PAGE_TABS.connections">
        <template #title>Connections <BBadge variant="secondary" pill class="ms-1">{{ connections.length }}</BBadge></template>
        <div class="row">
          <div class="col-md-4 wtf-master-column">
            <LockedOverlay>
              <div class="input-group input-group-sm mb-2">
                <BFormInput v-model="connectionFilter" type="text" placeholder="Search or new connection name" />
                <BButton variant="outline-secondary" @click="toggleNewForm">New</BButton>
              </div>

              <BCard v-if="showNewForm" class="mb-2" body-class="p-2">
                <BFormGroup label="Name" label-class="small" class="mb-2">
                  <BFormInput v-model="newName" type="text" size="sm" />
                </BFormGroup>
                <BFormGroup label="Sources" label-class="small" class="mb-2">
                  <SearchableSelect
                    v-model="newSourceIds"
                    multiple
                    placeholder="(none)"
                    :options="sources.map((source) => ({ value: source.id, text: source.label, swatch: source.color_key, sourceIcon: source.icon, keywords: source.keywords }))"
                  />
                </BFormGroup>
                <BButton size="sm" variant="primary" @click="createConnection">Create</BButton>
                <div class="text-danger small mt-2">{{ newConnectionError }}</div>
              </BCard>

              <p v-if="filteredConnections.length === 0" class="text-muted wtf-master-list">No connections found.</p>
              <div v-else class="list-group wtf-master-list">
                <button
                  v-for="connection in filteredConnections"
                  :key="connection.id"
                  type="button"
                  class="list-group-item list-group-item-action"
                  v-when-visible="() => requestRuleIcons(connection.id)"
                  :class="{ active: selectedConnectionId === connection.id }"
                  @click="selectedConnectionId = connection.id"
                >
                  <ConnectionAvatar :src="avatarOf(connection)" class="me-2" @error="refreshBrokenAvatar(connection)" />
                  <EncryptedText :value="decryptedNames[connection.id]" :ciphertext="connection.name_ciphertext" />
                  <!-- The search found this connection by another of its names. -->
                  <small v-if="matchedAlternativeName(connection)" class="ms-1 opacity-75">(also “{{ matchedAlternativeName(connection) }}”)</small>
                  <!-- Has a share link set up. The selected row is blue itself, so there it just inherits the white text. -->
                  <span
                    v-if="connection.share_link"
                    class="ms-1 connection-shared"
                    :class="selectedConnectionId === connection.id ? '' : { unhighlighted: 'text-danger', visited: 'text-info', idle: 'text-muted' }[shareLinkState(connection)]"
                    :style="selectedConnectionId === connection.id && shareLinkState(connection) === 'unhighlighted' ? 'color: #ff9e9e' : undefined"
                    :title="SHARE_LINK_TEXT[shareLinkState(connection)]"
                  >
                    <AppIcon :icon="LinkIcon" />
                    <span class="visually-hidden">{{ SHARE_LINK_TEXT[shareLinkState(connection)] }}</span>
                  </span>
                  <!-- Made from a VRChat friend during this visit (listed first). -->
                  <span
                    v-if="newConnectionIds.includes(connection.id)"
                    class="ms-1 connection-new"
                    :class="selectedConnectionId === connection.id ? '' : 'text-success'"
                    title="Added from your VRChat friends on this visit"
                  >
                    <AppIcon :icon="UserPlusIcon" />
                    <span class="visually-hidden">Added from your VRChat friends on this visit</span>
                  </span>
                  <!-- Archived. Muted, except on the selected row, where the inherited white stays readable. -->
                  <span
                    v-if="connection.archived"
                    class="ms-1 connection-archived"
                    :class="selectedConnectionId === connection.id ? '' : 'text-warning'"
                    title="Archived"
                  >
                    <AppIcon :icon="ArchiveIcon" />
                    <span class="visually-hidden">Archived</span>
                  </span>
                  <!-- Icons from the per-field icon rules (Fields tab). Evaluated in the browser against decrypted values. -->
                  <template v-for="icon in ruleIcons[connection.id] ?? []" :key="icon.ruleId">
                    <span
                      v-if="ruleIconKnown(icon.icon)"
                      class="ms-1 connection-rule-icon"
                      :class="selectedConnectionId === connection.id || icon.color ? '' : 'text-secondary'"
                      :style="{ color: ruleIconColor(icon, selectedConnectionId === connection.id) }"
                      :title="icon.label ?? undefined"
                    >
                      <RuleIcon :icon-key="icon.icon" />
                      <span v-if="icon.label" class="visually-hidden">{{ icon.label }}</span>
                    </span>
                  </template>
                </button>
              </div>
            </LockedOverlay>
          </div>

          <div id="connection-detail-pane" class="col-md-8">
            <LockedOverlay v-if="selectedConnection">
              <ConnectionCard
                :key="selectedConnection.id"
                :connection="selectedConnection"
                :sources="sources"
                :attribute-definitions="definitions"
                :peer-ciphertext="peerCiphertext"
                :connection-options="connectionOptions"
                :introduced-by-primary="introducedByPrimary[selectedConnection.id] ?? []"
                :introduced-by-other="introducedByOther[selectedConnection.id] ?? []"
                :primary-introducer-field-id="primaryIntroducerFieldId"
                :vrchat-profiles="vrchat.profiles[selectedConnection.id]"
                :vrchat-synced-at="vrchat.synced_at"
                :vrchat-configured="vrchat.configured"
                :vrchat-has-id="vrchatIdsOf(selectedConnection).length > 0"
                :discord-profiles="discord.profiles[selectedConnection.id]"
                :discord-synced-at="discord.synced_at"
                :discord-can-look-up="discord.lookup_available"
                :telegram-profiles="telegram.profiles[selectedConnection.id]"
                :telegram-synced-at="telegram.synced_at"
                :telegram-can-sync="telegramEnabled"
                @telegram-synced="telegram = $event"
                :steam-profiles="steam.profiles[selectedConnection.id]"
                :steam-can-sync="steamEnabled"
                @steam-synced="onSteamProfiles"
                @discord-synced="onDiscordSynced"
                @vrchat-synced="vrchat = $event"
                @updated="onConnectionUpdated"
                @renamed="onConnectionRenamed"
                @deleted="onConnectionDeleted"
                @peers-updated="onPeersUpdated"
                @open-connection="selectedConnectionId = $event"
                @open-source="openSourceTab"
              />
            </LockedOverlay>
            <p v-else class="text-muted">Select a connection on the left to view or edit it.</p>
          </div>
        </div>
      </BTab>

      <BTab :id="PAGE_TABS.sources">
        <template #title>Sources <BBadge variant="secondary" pill class="ms-1">{{ sourceItems.length }}</BBadge></template>
        <SourcesPanel v-model:selected-id="selectedSourceId" :sources="sourceItems" :categories="categories" :connection-options="connectionOptions" :introducers="sourceIntroducers" :members="sourceMembers" :introducers-enabled="!!primaryIntroducerFieldId" :introducers-label="primaryIntroducerLabel" @add="addSource" @update="updateSource" @remove="removeSource" @open-connection="openConnectionTab" />
      </BTab>

      <BTab :id="PAGE_TABS.categories">
        <template #title>Categories <BBadge variant="secondary" pill class="ms-1">{{ categoryItems.length }}</BBadge></template>
        <CategoriesPanel v-model:selected-id="selectedCategoryId" :categories="categoryItems" @add="addCategory" @update="updateCategory" @remove="removeCategory" />
      </BTab>

      <BTab :id="PAGE_TABS.attributes">
        <template #title>Custom attributes <BBadge variant="secondary" pill class="ms-1">{{ definitionItems.length }}</BBadge></template>
        <AttributesPanel
          v-model:selected-id="selectedDefinitionId"
          :definitions="definitionItems"
          :usage="definitionUsage"
          :choice-usage="choiceUsage"
          :field-features="fieldFeatures"
          :field-feature-types="fieldFeatureTypes"
          :migrations="fieldMigrations"
          :remove-error="definitionError"
          :icon-rule-sets="ruleSets"
          :sync-providers="syncProviders"
          :copy-status="copyStatus"
          :copy-busy="copyBusy"
          @add="addDefinition"
          @rename="renameDefinition"
          @update-options="updateDefinitionOptions"
          @save-icon-rules="saveIconRules"
          @remove="removeDefinition"
          @migrate="migrateDefinition"
          @copy-to-identifier="copyToIdentifier"
          @create-identifier-and-copy="createIdentifierAndCopy"
          @sweep-orphans="sweepOrphans"
        />
      </BTab>

      <!-- Mounted on first view (lazy) and kept: it reuses the names, icons and other names this page has decrypted. -->
      <BTab :id="PAGE_TABS.map" lazy title="Map">
        <ConnectionsMap
          :connections="connections"
          :sources="mapSources"
          :categories="mapCategories"
          :profiles="mapProfiles"
          :names="mapNames"
          :alternatives="mapAlternatives"
          :shown="pageTab === PAGE_TABS.map"
          :ready="dataReady"
          :rule-icons="mapRuleIcons"
          :node-colors="mapNodeColors"
          :version="mapVersion"
          @open="openFromMap"
        />
      </BTab>
    </BTabs>
  </BCard>
</template>
