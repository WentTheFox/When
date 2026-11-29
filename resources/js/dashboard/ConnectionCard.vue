<script setup lang="ts">
import { ArchiveIcon, ArrowRightIcon, ArchiveRestoreIcon, ExternalLinkIcon, Trash2Icon } from '@lucide/vue';
import AppIcon from '../Components/AppIcon.vue';
import axios from 'axios';
import {
  BBadge,
  BButton,
  BCard,
  BFormGroup,
  BFormSelect,
  BFormInvalidFeedback,
  BInputGroup,
  type InputType,
} from 'bootstrap-vue-next';
import { computed, nextTick, ref, watch } from 'vue';
import { decryptString, encryptString } from '../crypto';
import { existingCredentialKey, withCredentialKey } from './sealedCredentials';
import LanguageSelect from '../Components/LanguageSelect.vue';
import TimezoneSelect from '../Components/TimezoneSelect.vue';
import CountrySelect from '../Components/CountrySelect.vue';
import SearchableSelect from '../Components/SearchableSelect.vue';
import EncryptedInput from '../Components/EncryptedInput.vue';
import RadioChoices from '../Components/RadioChoices.vue';
import EncryptedText from '../Components/EncryptedText.vue';
import ConnectionSharing, { type ShareLinkInfo } from './ConnectionSharing.vue';
import SourceBadge from '../Components/SourceBadge.vue';
import ConnectionAvatar from '../Components/ConnectionAvatar.vue';
import { identityOptions, NO_IDENTITY } from './connectionIdentity';
import ConnectionDiscord from './ConnectionDiscord.vue';
import { listEntries, listText, paddedListText } from './encryptedList';
import { invalidLinkLines, isValidWebUrl, parseWebUrl, validLinks } from './urlField';
import ConnectionVrchat from './ConnectionVrchat.vue';
import type { DiscordProfile } from './discord';
import ConnectionSteam from './ConnectionSteam.vue';
import ConnectionTelegram from './ConnectionTelegram.vue';
import type { SteamProfile } from './steam';
import type { TelegramProfile, TelegramSummary } from './telegram';
import type { VrchatProfile, VrchatSummary } from './vrchat';
import { requestConfirm } from './confirmModal';
import { bindField } from './fieldBinding';
import { onVaultLockChange } from './onVaultLockChange';
import { ATTRIBUTE_TYPE_ICONS } from './attributeTypeIcons';
import { VaultLockedError } from './vault';
import { useVault } from './useVault';

interface AttributeValue {
  attribute_definition_id: string;
  /** Null for identifier-type definitions — those use identifier_value instead. */
  value_ciphertext: string | null;
  /** Server-decrypted (§0.2 tier), not E2EE; only set for identifier-type definitions. */
  identifier_value?: string | null;
  /** Server-decrypted (§0.2 tier), not E2EE; only set for identifier_list-type definitions. */
  identifier_list_value?: string[] | null;
  /** Server-decrypted (§0.2 tier), not E2EE; only set for boolean-type definitions. */
  boolean_value?: boolean | null;
}

export interface ConnectionRow {
  id: string;
  source_ids: string[];
  name_ciphertext: string;
  /** Only ever set on a connection from before notes became a custom field; the page moves it into the Notes field on load (see notesField.ts). Never edited here. */
  notes_ciphertext: string | null;
  /** The connection's one optional share link; its name is this connection's name. */
  share_link: ShareLinkInfo | null;
  /** Which linked account stands for it: 'discord:<id>' etc., 'none', or null for automatic (see connectionIdentity.ts). */
  preferred_identity?: string | null;
  archived: boolean;
  /** When it was added (ISO 8601); connections that still need sorting out are listed newest first. */
  created_at?: string | null;
  attribute_values: AttributeValue[];
  /** Present on the response to a save: the VRChat accounts fetched as part of it. */
  vrchat_profiles?: VrchatProfile[];
  /** The Discord accounts on it as of this save: placeholders, or looked up (§0.2 tier). */
  discord_profiles?: DiscordProfile[];
  /** The Telegram contacts on it as of this save (§0.2 tier). */
  telegram_profiles?: TelegramProfile[];
  /** The Steam friends on it as of this save (§0.2 tier). */
  steam_profiles?: SteamProfile[];
}

/** One other connection's side of a relationship field, as this save rewrote it (null = the value is gone). */
export interface PeerUpdate {
  connection_id: string;
  attribute_definition_id: string;
  value_ciphertext: string | null;
}

const props = defineProps<{
  connection: ConnectionRow;
  sources: { id: string; label: string; color_key?: string | null; icon?: string | null; keywords?: string[] }[];
  attributeDefinitions: { id: string; label: string; type: string; options: string[] }[];
  connectionOptions: { id: string; label: string; avatar?: string | null; keywords?: string[] }[];
  /** Another connection's stored ciphertext for a relationship field (null = none), so a save can rewrite its side too. */
  peerCiphertext?: (connectionId: string, definitionId: string) => string | null;
  /** The connections whose introducer fields list this one, split by where: the ones listing this connection in the primary introducer field, which the Sources list can add and remove. */
  introducedByPrimary?: string[];
  /** The ones listing it in any other introducer field: shown in the Sources list, but only changeable from their own card. */
  introducedByOther?: string[];
  /** Where a connection picked in the Sources list is written (on that connection's side); without it only sources can be picked. */
  primaryIntroducerFieldId?: string | null;
  /** Linked VRChat accounts with cached profile and time together (§0.2 tier, not E2EE). */
  vrchatProfiles?: VrchatProfile[];
  vrchatSyncedAt?: string | null;
  /** VRCX is set up with a VRChat ID field chosen, so the VRChat section can sync. */
  vrchatConfigured?: boolean;
  /** This connection holds a VRChat ID: with VRCX set up, the section shows (and can sync) before anything is cached. */
  vrchatHasId?: boolean;
  /** Linked Discord friends with their avatar and names (§0.2 tier, not E2EE). */
  discordProfiles?: DiscordProfile[];
  discordSyncedAt?: string | null;
  /** The server can look a Discord ID up by itself, so the Discord card offers a Sync button. */
  discordCanLookUp?: boolean;
  /** Linked Telegram contacts with their photo and names (§0.2 tier, not E2EE). */
  telegramProfiles?: TelegramProfile[];
  telegramSyncedAt?: string | null;
  /** Logged in to Telegram with an ID field chosen: the Telegram card offers a Sync button. */
  telegramCanSync?: boolean;
  /** Linked Steam friends with their avatar and name (§0.2 tier, not E2EE). */
  steamProfiles?: SteamProfile[];
  /** Connected to Steam with an ID field chosen: the Steam card offers a Sync button. */
  steamCanSync?: boolean;
}>();
const emit = defineEmits<{
  updated: [ConnectionRow];
  /** The connection's name changed (id, new name), so the list can show it and re-place it. */
  renamed: [string, string];
  deleted: [string];
  /** Open another connection's card (its id), e.g. from a relationship field. */
  openConnection: [string];
  /** Open a source on the Sources tab (its id), e.g. from an introducer field. */
  openSource: [string];
  /** A save also rewrote these connections' sides of relationship fields; the page keeps its copy current. */
  peersUpdated: [PeerUpdate[]];
  vrchatSynced: [VrchatSummary];
  /** The Discord card looked this connection's IDs up: its connection id and the new profiles. */
  discordSynced: [string, DiscordProfile[]];
  /** The Telegram card ran a sync: the whole new summary. */
  telegramSynced: [TelegramSummary];
  /** The Steam card looked this connection's IDs up: its connection id and the new profiles. */
  steamSynced: [string, SteamProfile[]];
}>();

const { getRecordKey, vaultUnlocked } = useVault();

const name = ref('');
/**
 * Until the first decryption settles, the card shows the raw ciphertext (see
 * EncryptedText) — display only. `name`/`attributeValues` stay empty
 * until then, and editing is disabled, so the raw blob can never end up in the
 * edit form and be re-encrypted as if it were plaintext.
 */
const decrypted = ref(false);
const decryptFailed = ref(false);
const settled = computed(() => decrypted.value || decryptFailed.value);
const attributeValues = ref<Record<string, string>>({});

const editName = ref('');
const editSourceIds = ref<string[]>([...props.connection.source_ids]);
const editAttributeValues = ref<Record<string, string>>({});

// The page hands the sources over in their stored order; keep it.
const sortedSources = computed(() => props.sources);

/** Introducers added to / removed from the Sources list since the card was filled in (against what the primary introducer field holds). */
const addedIntroducers = ref<string[]>([]);
const removedIntroducers = ref<string[]>([]);

const liveConnection = (id: string) => id !== props.connection.id && connectionRefLabel(id) !== null;
const otherIntroducers = computed(() => new Set((props.introducedByOther ?? []).filter(liveConnection)));
/** The connections the Sources list shows as having introduced this one. */
const shownIntroducers = computed(() => {
  const removed = new Set(removedIntroducers.value);
  const own = [...(props.introducedByPrimary ?? []), ...addedIntroducers.value].filter((id) => liveConnection(id) && !removed.has(id));

  return [...new Set([...own, ...otherIntroducers.value])];
});

/** The chosen sources that still exist: one deleted while this card was open must not be shown, saved, or mistaken for an introducer. */
const liveSourceIds = () => editSourceIds.value.filter((id) => props.sources.some((s) => s.id === id));

/** The Sources list holds sources (stored on the connection) and introducing connections (stored on theirs). */
const sourcesAndIntroducers = computed({
  get: () => [...liveSourceIds(), ...shownIntroducers.value],
  set: (ids: string[]) => {
    const sourceIds = new Set(props.sources.map((s) => s.id));
    editSourceIds.value = ids.filter((id) => sourceIds.has(id));
    const chosen = new Set(ids.filter((id) => !sourceIds.has(id)));
    const stored = new Set((props.introducedByPrimary ?? []).filter(liveConnection));
    addedIntroducers.value = [...chosen].filter((id) => !stored.has(id));
    removedIntroducers.value = [...stored].filter((id) => !chosen.has(id) && !otherIntroducers.value.has(id));
  },
});

const sourceListOptions = computed(() => [
  ...sortedSources.value.map((s) => ({ value: s.id, text: s.label, swatch: s.color_key, sourceIcon: s.icon, keywords: s.keywords })),
  ...relatableConnections.value
    .filter((c) => props.primaryIntroducerFieldId || otherIntroducers.value.has(c.id))
    .map((c) => ({ value: c.id, text: c.label, avatar: c.avatar, keywords: c.keywords, disabled: otherIntroducers.value.has(c.id) })),
]);

function otherConnectionName(id: string): string {
  return props.connectionOptions.find((c) => c.id === id)?.label ?? '?';
}

/** What an introducer field can point at: any other connection, or any source. */
const introducerTargets = computed(() => [
  ...relatableConnections.value.map((c) => ({ id: c.id, label: c.label, avatar: c.avatar ?? null, keywords: c.keywords ?? [], sourceIcon: null as string | null, swatch: null as string | null | undefined })),
  ...props.sources.map((s) => ({ id: s.id, label: s.label, avatar: null, keywords: s.keywords ?? [], sourceIcon: s.icon ?? null, swatch: s.color_key })),
]);

function sourceById(id: string) {
  return props.sources.find((s) => s.id === id) ?? null;
}

/** Whether an introducer entry is a source (opened on the Sources tab) rather than a connection. */
function isSourceTarget(id: string): boolean {
  return props.sources.some((s) => s.id === id);
}

function introducerTarget(id: string) {
  return introducerTargets.value.find((t) => t.id === id) ?? null;
}

/** Picker options for connection-type fields — every other connection, self excluded. */
const relatableConnections = computed(() =>
  props.connectionOptions.filter((c) => c.id !== props.connection.id),
);

/** Custom fields the owner asked to fill in on this card although they have no value yet (it remounts per connection, so this starts empty). */
const addedFieldIds = ref<string[]>([]);

/** A custom field shows once it has a value (saved or being typed); the rest wait behind the "add a field" picker. */
function hasValue(id: string): boolean {
  // Judged from the stored row, not the decrypted text, so a filled field is there from the first paint.
  const stored = props.connection.attribute_values.some(
    (v) => v.attribute_definition_id === id
      && (v.value_ciphertext || v.boolean_value != null || v.identifier_list_value?.length || v.identifier_value),
  );
  return stored || (editAttributeValues.value[id] ?? '') !== '';
}
const shownDefinitions = computed(() =>
  props.attributeDefinitions.filter((d) => addedFieldIds.value.includes(d.id) || hasValue(d.id)),
);
const addableFieldOptions = computed(() =>
  props.attributeDefinitions
    .filter((d) => !shownDefinitions.value.some((shown) => shown.id === d.id))
    .map((d) => ({ value: d.id, text: d.label, icon: ATTRIBUTE_TYPE_ICONS[d.type] })),
);

/** Picking a field adds it right away; the picker itself always stays empty. */
function addField(id: string | null | undefined): void {
  if (!id || addedFieldIds.value.includes(id)) return;
  addedFieldIds.value.push(id);
  void revealField(id);
}

/** The field just added: scrolled into the middle of the view, briefly highlighted, and its first control focused, so typing can start at once. */
async function revealField(id: string): Promise<void> {
  await nextTick();
  const el = document.querySelector<HTMLElement>(`#connection-${CSS.escape(props.connection.id)} [data-field-id="${CSS.escape(id)}"]`);
  if (!el) return;

  const calm = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
  el.scrollIntoView({ block: 'center', behavior: calm ? 'auto' : 'smooth' });
  el.classList.add('field-just-added');
  window.setTimeout(() => el.classList.remove('field-just-added'), 2200);
  // preventScroll: the smooth scroll above is already on its way.
  el.querySelector<HTMLElement>('input:not([type=hidden]):not(:disabled), textarea:not(:disabled), button.form-select:not(:disabled)')?.focus({ preventScroll: true });
}

/** Linked accounts with a name that can stand for this connection (keys match ConnectionIdentity). */
const linkedIdentities = computed(() =>
  identityOptions({ discord: props.discordProfiles, vrchat: props.vrchatProfiles, telegram: props.telegramProfiles, steam: props.steamProfiles }),
);
const identityChoices = computed(() => [
  { value: '', text: 'Automatic (first linked account)' },
  { value: NO_IDENTITY, text: 'Nobody' },
  ...linkedIdentities.value.map((o) => ({ value: o.key, text: o.label })),
]);

async function setPreferredIdentity(value: string): Promise<void> {
  try {
    const { data } = await axios.put<{ preferred_identity: string | null }>(
      `/dashboard/connections/${props.connection.id}/identity`,
      { identity: value === '' ? null : value },
    );
    emit('updated', { ...props.connection, preferred_identity: data.preferred_identity });
  } catch (error) {
    console.error(error);
  }
}

function onShareLinkChanged(shareLink: ShareLinkInfo | null): void {
  emit('updated', { ...props.connection, share_link: shareLink });
}

/** Switches the page to the other connection's card; asks first if this one has unsaved edits, since they'd be dropped. */
async function openRelationship(edge: { otherId: string; otherName: string; source?: boolean }): Promise<void> {
  if (
    isDirty.value &&
    !(await requestConfirm({
      title: 'Discard unsaved changes?',
      message: `You have unsaved changes to “${name.value}”. Opening “${edge.otherName}” will discard them.`,
      confirmText: 'Discard',
      variant: 'danger',
    }))
  ) {
    return;
  }

  if (edge.source) emit('openSource', edge.otherId);
  else emit('openConnection', edge.otherId);
}

/** Everything the owner can edit on this card, as one comparable string. */
function formSnapshot(): string {
  return JSON.stringify([editName.value, editSourceIds.value, editAttributeValues.value, addedIntroducers.value, removedIntroducers.value]);
}

/** The form as populateEditForm last filled it; null until it has. Whatever differs from this was typed by the owner. */
let populatedSnapshot: string | null = null;

function resetDecryptState() {
  populatedSnapshot = null;
  name.value = '';
  attributeValues.value = {};
  editName.value = '';
  editAttributeValues.value = {};

  decrypted.value = false;
  decryptFailed.value = false;
}

async function decryptAll(): Promise<void> {
  // The card can be on screen before the unlock (a reload with this record in the URL). Not being able to
  // decrypt *yet* is not a failure: stay pending, and onVaultUnlocked below runs this again once the keys exist.
  if (!vaultUnlocked.value) return;

  // Whether the owner has left the form alone since it was last filled in (or it never was) before this decryption
  // changes the saved state under it. Not isDirty: filling the form itself can leave it differing from the saved state
  // (dangling references are dropped, see populateEditForm), and then a later, fuller decryption would never refill it.
  const formWasClean = populatedSnapshot === null ? !isDirty.value : formSnapshot() === populatedSnapshot;
  const formAtStart = formSnapshot();

  try {
    const key = await getRecordKey(props.connection.id);
    name.value = await decryptString(key, props.connection.name_ciphertext);

    const values: Record<string, string> = {};
    const listIds = new Set(props.attributeDefinitions.filter((d) => d.type === 'list' || d.type === 'link_list' || d.type === 'multi_choice' || d.type === 'relationship' || d.type === 'introducer' || d.type === 'source').map((d) => d.id));
    for (const attributeValue of props.connection.attribute_values) {
      // Lists are edited as one entry per line, so they ride in the same string map as every other value.
      // Booleans ride in the same string map as 'true'/'false' ('' = unset).
      // A list's text carries blank padding (see encryptedList.ts); the form shows just the entries.
      values[attributeValue.attribute_definition_id] = attributeValue.value_ciphertext
        ? (listIds.has(attributeValue.attribute_definition_id)
          ? listText(await decryptString(key, attributeValue.value_ciphertext))
          : await decryptString(key, attributeValue.value_ciphertext))
        : attributeValue.boolean_value != null
          ? String(attributeValue.boolean_value)
          : attributeValue.identifier_list_value
          ? attributeValue.identifier_list_value.join('\n')
          : (attributeValue.identifier_value ?? '');
    }
    attributeValues.value = values;
    decrypted.value = true;
    decryptFailed.value = false;
    // Also not while the owner typed in the meantime (this awaits).
    if (formWasClean && formSnapshot() === formAtStart) populateEditForm();
  } catch (error) {
    // Locked mid-way is "not yet", not "broken": the next unlock decrypts again.
    if (error instanceof VaultLockedError) return;

    console.error(error);
    name.value = '(could not decrypt)';
    decryptFailed.value = true;
  }
}

/** A connection-type value is the referenced connection's id; null when it points at a connection that no longer exists. */
function connectionRefLabel(id: string): string | null {
  return props.connectionOptions.find((c) => c.id === id)?.label ?? null;
}

function connectionRefAvatar(id: string): string | null {
  return props.connectionOptions.find((c) => c.id === id)?.avatar ?? null;
}

// Dates use a plain text field (ISO YYYY-MM-DD) — the native date picker is awkward to type into.
const INPUT_TYPE: Record<string, InputType> = { phone: 'tel', date: 'text' };
function inputType(type: string): InputType {
  return INPUT_TYPE[type] ?? (type as InputType);
}

/**
 * Copies the saved state into the form. If decryption hasn't finished yet the
 * encrypted values are still empty, and the EncryptedInput fields show the raw
 * ciphertext (disabled) in the meantime; they are filled in as soon as
 * decryption completes (see decryptAll).
 */
function populateEditForm(): void {
  editSourceIds.value = [...props.connection.source_ids];
  addedIntroducers.value = [];
  removedIntroducers.value = [];
  editName.value = name.value;
  editAttributeValues.value = { ...attributeValues.value };
  // Drop dangling connection references so saving clears them instead of resurrecting them.
  for (const definition of props.attributeDefinitions) {
    const value = editAttributeValues.value[definition.id];
    if (definition.type === 'connection' && value && !connectionRefLabel(value)) {
      editAttributeValues.value[definition.id] = '';
    }
    if (definition.type === 'relationship' && value) {
      editAttributeValues.value[definition.id] = splitLines(value).filter((id) => connectionRefLabel(id) !== null).join('\n');
    }
    if (definition.type === 'source' && value) {
      editAttributeValues.value[definition.id] = splitLines(value).filter((id) => sourceById(id) !== null).join('\n');
    }
    if (definition.type === 'introducer' && value) {
      editAttributeValues.value[definition.id] = splitLines(value).filter((id) => introducerTarget(id) !== null).join('\n');
    }
  }
  populatedSnapshot = formSnapshot();
}

/** True when the form holds changes that haven't been saved. */
const isDirty = computed(() => {
  if (editName.value !== name.value) return true;

  const savedSources = [...props.connection.source_ids].sort();
  const draftSources = [...editSourceIds.value].sort();
  if (savedSources.length !== draftSources.length || savedSources.some((id, k) => id !== draftSources[k])) return true;

  if (addedIntroducers.value.length > 0 || removedIntroducers.value.length > 0) return true;

  const ids = new Set([...Object.keys(attributeValues.value), ...Object.keys(editAttributeValues.value)]);
  return [...ids].some((id) => (editAttributeValues.value[id] ?? '') !== (attributeValues.value[id] ?? ''));
});

// These must come AFTER everything decryptAll reads (isDirty above in particular): with the vault already
// unlocked — switching from one connection to another — onVaultUnlocked runs decryptAll immediately, during
// setup, and reading a const that is declared further down throws "can't access lexical declaration".
onVaultLockChange({
  unlocked: vaultUnlocked,
  run: decryptAll,
  cleanup: resetDecryptState,
});
// The parent can replace this row from outside (e.g. the bulk identifier copy).
watch(() => props.connection.attribute_values, decryptAll);
// The definitions can arrive after the first decryption (their labels decrypt after the unlock), and how a value is read depends on its field's type (a list's padding is stripped), so read again once they are known.
watch(() => props.attributeDefinitions.map((d) => `${d.id}:${d.type}`).join(','), decryptAll);

/** v-model for a relationship field's picker: the related connections' ids. */
function relationshipBinding(definitionId: string) {
  return {
    modelValue: splitLines(editAttributeValues.value[definitionId]),
    'onUpdate:modelValue': (ids: string | string[]) => {
      editAttributeValues.value[definitionId] = (Array.isArray(ids) ? ids : [ids]).join('\n');
    },
  };
}

/** v-model for the Connection dropdown: an unset field reads as '' so "(none)" is selected (see bindField). */
function fieldBinding(definitionId: string) {
  return bindField(editAttributeValues.value, definitionId);
}

/** A choice field's options, led by "(unset)" (the empty value). */
/** The picks of a multiple choice field: its choices, plus any stored pick that is no longer one of them (so it can still be unticked). */
function multiChoiceOptions(definitionId: string, options: readonly string[]) {
  const stale = splitLines(editAttributeValues.value[definitionId]).filter((v) => !options.includes(v));

  return [...options, ...stale].map((option) => ({ value: option, text: option }));
}

function radioChoices(options: readonly string[]) {
  return [{ value: '', text: '(unset)' }, ...options.map((option) => ({ value: option, text: option }))];
}

/** Country names are shown in the page language. */
const pageLocale = typeof document === 'undefined' ? undefined : document.documentElement.lang || undefined;

/** Yes/No is three radios, not a dropdown: fewer clicks for three options. */
const BOOLEAN_CHOICES = [
  { value: '', text: '(unset)' },
  { value: 'true', text: 'Yes' },
  { value: 'false', text: 'No' },
] as const;

/** The raw ciphertext of a field's stored value, shown (disabled) until it has been decrypted. */
function rawCiphertext(definitionId: string): string | null {
  return props.connection.attribute_values.find((v) => v.attribute_definition_id === definitionId)?.value_ciphertext ?? null;
}

/** True when every url-type field is empty or an http(s) link, and every line of a link list is one; Save is held back until then. */
const urlFieldsValid = computed(() =>
  props.attributeDefinitions.every((d) => {
    if (d.type === 'url') return isValidWebUrl(editAttributeValues.value[d.id]);
    if (d.type === 'link_list') return invalidLinkLines(editAttributeValues.value[d.id]).length === 0;

    return true;
  }),
);

/** A list field is edited as one entry per line. */
function splitLines(value: string | undefined): string[] {
  return (value ?? '').split('\n').map((v) => v.trim()).filter(Boolean);
}

const saveError = ref('');

/**
 * A Steam profile link or custom name typed into the Steam ID field is looked up by the server with the owner's own Steam
 * key, which is sealed with the vault: the key that opens it travels with the save. Only when Steam is connected with an
 * ID field chosen (otherwise there is nothing to look a name up with, and no vault key to create just for this).
 */
/**
 * A VRChat ID entered on this save is looked up by the server as part of the save. The VRCX address and key are sealed with
 * the vault, so the key that opens them travels with the save, only when VRCX is set up and the vault is open (it never
 * creates a key just for this). It has its own name because the Steam key rides on the same request.
 */
async function vrcxCredential(): Promise<{ vrcx_credential_key?: string }> {
  if (!props.vrchatConfigured) return {};

  const key = await existingCredentialKey('vrcx');
  return key === null ? {} : { vrcx_credential_key: key };
}

async function steamCredential(): Promise<{ credential_key?: string }> {
  if (!props.steamCanSync) return {};

  try {
    return await withCredentialKey('steam');
  } catch {
    return {};
  }
}

/**
 * Relationships are mirrored: whoever this save added to (or removed from) a relationship field gets this
 * connection added to (or removed from) the same field on their side. Their lists are E2EE under their own
 * keys, so the browser rewrites them and the server only checks that nothing changed in between.
 */
async function mirrorRelationships(): Promise<(PeerUpdate & { base_ciphertext: string | null })[]> {
  const mirrors: (PeerUpdate & { base_ciphertext: string | null })[] = [];

  for (const definition of props.attributeDefinitions.filter((d) => d.type === 'relationship')) {
    const before = new Set(splitLines(attributeValues.value[definition.id]));
    const after = new Set(splitLines(editAttributeValues.value[definition.id]).filter((id) => id !== props.connection.id));
    const added = [...after].filter((id) => !before.has(id));
    // A connection that no longer exists has nothing to rewrite.
    const removed = [...before].filter((id) => !after.has(id) && connectionRefLabel(id) !== null);

    for (const peerId of [...added, ...removed]) {
      const base = props.peerCiphertext?.(peerId, definition.id) ?? null;
      const peerKey = await getRecordKey(peerId);
      const current = base ? listEntries(await decryptString(peerKey, base)) : [];
      const next = added.includes(peerId)
        ? [...new Set([...current, props.connection.id])]
        : current.filter((id) => id !== props.connection.id);
      const padded = paddedListText(next.join('\n'));

      mirrors.push({
        connection_id: peerId,
        attribute_definition_id: definition.id,
        value_ciphertext: padded === '' ? null : await encryptString(peerKey, padded),
        base_ciphertext: base,
      });
    }
  }

  return mirrors;
}

/**
 * A connection picked as an introducer in the Sources list lists this one in its own primary introducer field (E2EE
 * under its key, so rewritten here, like a relationship).
 */
async function mirrorIntroducers(): Promise<(PeerUpdate & { base_ciphertext: string | null })[]> {
  const fieldId = props.primaryIntroducerFieldId;
  if (!fieldId) return [];

  const mirrors: (PeerUpdate & { base_ciphertext: string | null })[] = [];
  const added = new Set(addedIntroducers.value);
  for (const peerId of [...addedIntroducers.value, ...removedIntroducers.value]) {
    const base = props.peerCiphertext?.(peerId, fieldId) ?? null;
    const peerKey = await getRecordKey(peerId);
    const current = base ? listEntries(await decryptString(peerKey, base)) : [];
    const next = added.has(peerId) ? [...new Set([...current, props.connection.id])] : current.filter((id) => id !== props.connection.id);
    const padded = paddedListText(next.join('\n'));

    mirrors.push({
      connection_id: peerId,
      attribute_definition_id: fieldId,
      value_ciphertext: padded === '' ? null : await encryptString(peerKey, padded),
      base_ciphertext: base,
    });
  }

  return mirrors;
}

async function save(): Promise<void> {
  // Belt and braces: the encrypted fields are disabled until decrypted anyway.
  if (!decrypted.value || !urlFieldsValid.value) return;

  saveError.value = '';

  try {
    const key = await getRecordKey(props.connection.id);

    const values: {
      attribute_definition_id: string;
      value_ciphertext?: string;
      identifier_value?: string;
      identifier_list_value?: string[];
      /** The list as this form loaded it: lets the server keep whatever it added since (see ListMerge). */
      identifier_list_base?: string[];
      boolean_value?: boolean;
    }[] = [];
    for (const definition of props.attributeDefinitions) {
      if (definition.type === 'identifier_list' || definition.type === 'language' || definition.type === 'timezone') {
        // §0.2 tier on purpose (languages and time zones are stored like an identifier list), same as identifier: plaintext on the wire, app-key encrypted at rest.
        // Always sent, even empty: the server merges against what it holds now, so tokens it added after
        // this page loaded (a VRChat name) aren't wiped by a save from a stale page.
        values.push({
          attribute_definition_id: definition.id,
          identifier_list_value: splitLines(editAttributeValues.value[definition.id]),
          identifier_list_base: splitLines(attributeValues.value[definition.id]),
        });
        continue;
      }

      const value = definition.type === 'url' ? editAttributeValues.value[definition.id]?.trim() : editAttributeValues.value[definition.id];
      if (!value) continue;
      if (definition.type === 'boolean') {
        // §0.2 tier on purpose, like identifier: plaintext on the wire, app-key encrypted at rest.
        values.push({ attribute_definition_id: definition.id, boolean_value: value === 'true' });
        continue;
      }
      if (definition.type === 'list' || definition.type === 'link_list' || definition.type === 'multi_choice' || definition.type === 'relationship' || definition.type === 'introducer' || definition.type === 'source') {
        // One ciphertext for the whole list, padded: the server learns neither the entries nor how many.
        const padded = paddedListText(value);
        if (padded !== '') values.push({ attribute_definition_id: definition.id, value_ciphertext: await encryptString(key, padded) });
        continue;
      }
      values.push(
        definition.type === 'identifier'
          ? { attribute_definition_id: definition.id, identifier_value: value }
          : { attribute_definition_id: definition.id, value_ciphertext: await encryptString(key, value) },
      );
    }

    const mirrors = [...await mirrorRelationships(), ...await mirrorIntroducers()];

    const { data } = await axios.patch(`/dashboard/connections/${props.connection.id}`, {
      source_ids: liveSourceIds(),
      name_ciphertext: await encryptString(key, editName.value),
      attribute_values: values,
      ...(mirrors.length ? { mirror_values: mirrors } : {}),
      ...await steamCredential(),
      ...await vrcxCredential(),
    });

    const renamed = editName.value !== name.value;
    name.value = editName.value;
    attributeValues.value = { ...editAttributeValues.value };
    // The form now is what is saved, so the re-decryption the updated row triggers may refill it (see decryptAll).
    populatedSnapshot = formSnapshot();
    emit('updated', data);
    if (mirrors.length) emit('peersUpdated', mirrors.map(({ base_ciphertext: _base, ...update }) => update));
    if (renamed) emit('renamed', props.connection.id, editName.value);
  } catch (error) {
    console.error(error);
    if (axios.isAxiosError(error) && error.response?.status === 409) {
      saveError.value = 'A related connection was changed somewhere else. Reload the page and try again.';
    } else if (axios.isAxiosError(error) && error.response?.status === 422) {
      // The server refused a value (say, a Steam name that does not exist): say which, instead of failing silently.
      const errors = error.response.data?.errors as Record<string, string[]> | undefined;
      saveError.value = (errors ? Object.values(errors).flat()[0] : undefined) ?? error.response.data?.message ?? 'The server refused this save.';
    }
  }
}

const archiving = ref(false);

/**
 * Archiving applies immediately (it only hides the connection from the stats,
 * and archives its share link with it), so it is a button, not a form field
 * waiting on Save. The form never sends `archived`, so saving it can't undo this.
 */
async function toggleArchived(): Promise<void> {
  archiving.value = true;

  try {
    const { data } = await axios.patch(`/dashboard/connections/${props.connection.id}`, {
      archived: !props.connection.archived,
    });
    emit('updated', data);
  } catch (error) {
    console.error(error);
  } finally {
    archiving.value = false;
  }
}

async function remove(): Promise<void> {
  const confirmed = await requestConfirm({
    title: 'Delete this connection?',
    confirmText: 'Delete',
    variant: 'danger',
  });
  if (!confirmed) return;

  try {
    await axios.delete(`/dashboard/connections/${props.connection.id}`);
    emit('deleted', props.connection.id);
  } catch (error) {
    console.error(error);
  }
}
</script>

<template>
  <BCard :id="`connection-${connection.id}`" class="mb-3">
    <div class="d-flex justify-content-between align-items-start mb-3">
      <h3 class="h5 mb-0">
        <EncryptedText :value="settled ? name : undefined" :ciphertext="connection.name_ciphertext" />
        <BBadge v-if="connection.archived" variant="secondary" class="ms-1">Archived</BBadge>
      </h3>
      <div class="d-flex gap-2">
        <BButton
          variant="outline-secondary"
          size="sm"
          :disabled="archiving"
          :title="connection.archived ? 'Show this connection in the stats again' : 'Hide this connection from the stats'"
          @click="toggleArchived"
        >
          <AppIcon :icon="connection.archived ? ArchiveRestoreIcon : ArchiveIcon" />
          {{ connection.archived ? 'Unarchive' : 'Archive' }}
        </BButton>
        <BButton variant="outline-danger" size="sm" aria-label="Delete this connection" title="Delete" @click="remove">
          <AppIcon :icon="Trash2Icon" />
        </BButton>
      </div>
    </div>

    <BFormGroup label="Name" class="mb-3">
      <EncryptedInput v-model="editName" :ciphertext="connection.name_ciphertext" :pending="!decrypted" type="text" size="sm" />
    </BFormGroup>
    <BFormGroup label="Sources" class="mb-3">
      <SearchableSelect
        v-model="sourcesAndIntroducers"
        multiple
        placeholder="(none)"
        aria-label="Sources and introducers"
        :options="sourceListOptions"
      />
      <ul v-if="sourcesAndIntroducers.length" class="list-unstyled mt-2 mb-0">
        <li v-for="id in sourcesAndIntroducers" :key="id" class="d-flex align-items-center gap-2 mb-1">
          <SourceBadge v-if="introducerTarget(id)?.sourceIcon" :icon-key="introducerTarget(id)?.sourceIcon ?? ''" :color-key="introducerTarget(id)?.swatch ?? null" size="1.5rem" />
          <ConnectionAvatar v-else :src="introducerTarget(id)?.avatar ?? null" />
          <span>{{ introducerTarget(id)?.label ?? '?' }}</span>
          <BButton
            v-if="introducerTarget(id)"
            size="sm"
            variant="outline-secondary"
            :aria-label="`Open ${introducerTarget(id)?.label}`"
            :title="`Open ${introducerTarget(id)?.label}`"
            @click="openRelationship({ otherId: id, otherName: introducerTarget(id)?.label ?? '', source: isSourceTarget(id) })"
          >
            <AppIcon :icon="ArrowRightIcon" /> Open
          </BButton>
        </li>
      </ul>
      <div v-if="primaryIntroducerFieldId" class="form-text">Sources this connection was met through, and connections that introduced it.</div>
    </BFormGroup>
    <BFormGroup v-if="linkedIdentities.length" label="Preferred identity" label-for="preferred-identity" class="mb-3">
      <BFormSelect
        id="preferred-identity"
        size="sm"
        :model-value="connection.preferred_identity ?? ''"
        :options="identityChoices"
        @update:model-value="setPreferredIdentity(String($event))"
      />
      <div class="form-text">
        Whose picture shows next to this connection in every list, and whose name and picture appear in the header of its shared page.
        Not end-to-end encrypted.
      </div>
    </BFormGroup>
    <BFormGroup label="Sharing" class="mb-3">
      <ConnectionSharing
        :connection-id="connection.id"
        :share-link="connection.share_link"
        @changed="onShareLinkChanged"
      />
    </BFormGroup>
    <BFormGroup v-if="vrchatProfiles?.length || (vrchatConfigured && vrchatHasId)" label="VRChat" class="mb-3">
      <ConnectionVrchat
        :connection-id="connection.id"
        :profiles="vrchatProfiles ?? []"
        :can-sync="vrchatConfigured ?? false"
        :synced-at="vrchatSyncedAt ?? null"
        @synced="emit('vrchatSynced', $event)"
      />
    </BFormGroup>
    <BFormGroup v-if="discordProfiles?.length" label="Discord" class="mb-3">
      <ConnectionDiscord
        :connection-id="connection.id"
        :profiles="discordProfiles"
        :synced-at="discordSyncedAt ?? null"
        :can-look-up="discordCanLookUp ?? false"
        @synced="emit('discordSynced', connection.id, $event)"
      />
    </BFormGroup>
    <BFormGroup v-if="telegramProfiles?.length" label="Telegram" class="mb-3">
      <ConnectionTelegram
        :profiles="telegramProfiles"
        :synced-at="telegramSyncedAt ?? null"
        :can-sync="telegramCanSync ?? false"
        @synced="emit('telegramSynced', $event)"
      />
    </BFormGroup>
    <BFormGroup v-if="steamProfiles?.length" label="Steam" class="mb-3">
      <ConnectionSteam
        :connection-id="connection.id"
        :profiles="steamProfiles"
        :can-sync="steamCanSync ?? false"
        @synced="emit('steamSynced', connection.id, $event)"
      />
    </BFormGroup>
    <!-- Everything above is built in; the fields below are the owner's own, so they get their own heading. -->
    <div v-if="attributeDefinitions.length" class="border-top pt-3 mt-4 mb-3">
      <h4 class="h6 text-uppercase text-body-secondary mb-0">Custom fields</h4>
    </div>
    <BFormGroup v-for="definition in shownDefinitions" :key="definition.id" :label="definition.label" class="mb-3" :data-field-id="definition.id" :data-field-type="definition.type" :data-field-label="definition.label">
      <EncryptedInput
        v-if="definition.type === 'textarea'"
        v-model="editAttributeValues[definition.id]"
        :ciphertext="rawCiphertext(definition.id)"
        :pending="!decrypted"
        multiline
        size="sm"
        rows="2"
      />
      <RadioChoices
        v-else-if="definition.type === 'radio'"
        v-model="editAttributeValues[definition.id]"
        :choices="radioChoices(definition.options)"
        :name="`field-${definition.id}`"
        :disabled="!decrypted"
      />
      <CountrySelect
        v-else-if="definition.type === 'country'"
        v-model="editAttributeValues[definition.id]"
        :locale="pageLocale"
        :disabled="!decrypted"
      />
      <div v-else-if="definition.type === 'language'">
        <LanguageSelect v-bind="relationshipBinding(definition.id)" :locale="pageLocale" :aria-label="`Languages for ${definition.label}`" :disabled="!decrypted" />
        <div class="form-text">Not end-to-end encrypted — pick as many as apply.</div>
      </div>
      <div v-else-if="definition.type === 'timezone'">
        <TimezoneSelect v-bind="relationshipBinding(definition.id)" :aria-label="`Time zones for ${definition.label}`" :disabled="!decrypted" />
        <div class="form-text">Not end-to-end encrypted — pick as many as apply.</div>
      </div>
      <SearchableSelect
        v-else-if="definition.type === 'connection'"
        v-bind="fieldBinding(definition.id)"
        :options="[{ value: '', text: '(none)' }, ...relatableConnections.map((c) => ({ value: c.id, text: c.label, avatar: c.avatar, keywords: c.keywords }))]"
        :disabled="!decrypted"
      />
      <div v-else-if="definition.type === 'relationship'">
        <SearchableSelect
          v-bind="relationshipBinding(definition.id)"
          multiple
          placeholder="Add a connection…"
          :aria-label="`Connections for ${definition.label}`"
          :options="relatableConnections.map((c) => ({ value: c.id, text: c.label, avatar: c.avatar, keywords: c.keywords }))"
          :disabled="!decrypted"
        />
        <ul v-if="splitLines(editAttributeValues[definition.id]).length" class="list-unstyled mt-2 mb-0">
          <li v-for="id in splitLines(editAttributeValues[definition.id])" :key="id" class="d-flex align-items-center gap-2 mb-1">
            <ConnectionAvatar :src="connectionRefAvatar(id)" />
            <span>{{ connectionRefLabel(id) ?? '?' }}</span>
            <BButton
              v-if="connectionRefLabel(id) !== null"
              size="sm"
              variant="outline-secondary"
              :aria-label="`Open ${connectionRefLabel(id)}`"
              :title="`Open ${connectionRefLabel(id)}`"
              @click="openRelationship({ otherId: id, otherName: connectionRefLabel(id) ?? '' })"
            >
              <AppIcon :icon="ArrowRightIcon" /> Open
            </BButton>
          </li>
        </ul>
        <div class="form-text">End-to-end encrypted. Related connections list each other; changes save with Save.</div>
      </div>
      <div v-else-if="definition.type === 'source'">
        <SearchableSelect
          v-bind="relationshipBinding(definition.id)"
          multiple
          placeholder="Add a source…"
          :aria-label="`Sources for ${definition.label}`"
          :options="sortedSources.map((s) => ({ value: s.id, text: s.label, swatch: s.color_key, sourceIcon: s.icon, keywords: s.keywords }))"
          :disabled="!decrypted"
        />
        <ul v-if="splitLines(editAttributeValues[definition.id]).length" class="list-unstyled mt-2 mb-0">
          <li v-for="id in splitLines(editAttributeValues[definition.id])" :key="id" class="d-flex align-items-center gap-2 mb-1">
            <SourceBadge v-if="sourceById(id)?.icon" :icon-key="sourceById(id)?.icon ?? ''" :color-key="sourceById(id)?.color_key ?? null" size="1.5rem" />
            <span>{{ sourceById(id)?.label ?? '?' }}</span>
            <BButton
              v-if="sourceById(id)"
              size="sm"
              variant="outline-secondary"
              :aria-label="`Open ${sourceById(id)?.label}`"
              :title="`Open ${sourceById(id)?.label}`"
              @click="openRelationship({ otherId: id, otherName: sourceById(id)?.label ?? '', source: true })"
            >
              <AppIcon :icon="ArrowRightIcon" /> Open
            </BButton>
          </li>
        </ul>
        <div class="form-text">End-to-end encrypted. Sources this connection is part of, besides the ones it was met through (the Sources list above). Shown as plain lines on the map.</div>
      </div>
      <div v-else-if="definition.type === 'introducer'">
        <SearchableSelect
          v-bind="relationshipBinding(definition.id)"
          multiple
          placeholder="Add a connection or source…"
          :aria-label="`Connections and sources for ${definition.label}`"
          :options="introducerTargets.map((t) => ({ value: t.id, text: t.label, avatar: t.avatar, keywords: t.keywords, sourceIcon: t.sourceIcon, swatch: t.swatch }))"
          :disabled="!decrypted"
        />
        <ul v-if="splitLines(editAttributeValues[definition.id]).length" class="list-unstyled mt-2 mb-0">
          <li v-for="id in splitLines(editAttributeValues[definition.id])" :key="id" class="d-flex align-items-center gap-2 mb-1">
            <AppIcon :icon="ArrowRightIcon" />
            <SourceBadge v-if="introducerTarget(id)?.sourceIcon" :icon-key="introducerTarget(id)?.sourceIcon ?? ''" :color-key="introducerTarget(id)?.swatch ?? null" size="1.5rem" />
            <ConnectionAvatar v-else :src="introducerTarget(id)?.avatar ?? null" />
            <span>{{ introducerTarget(id)?.label ?? '?' }}</span>
            <BButton
              v-if="introducerTarget(id)"
              size="sm"
              variant="outline-secondary"
              :aria-label="`Open ${introducerTarget(id)?.label}`"
              :title="`Open ${introducerTarget(id)?.label}`"
              @click="openRelationship({ otherId: id, otherName: introducerTarget(id)?.label ?? '', source: isSourceTarget(id) })"
            >
              <AppIcon :icon="ArrowRightIcon" /> Open
            </BButton>
          </li>
        </ul>
        <div class="form-text">End-to-end encrypted. One way: this connection led to meeting or discovering these; nothing is added on their side. Shown as arrows on the map.</div>
      </div>
      <RadioChoices
        v-else-if="definition.type === 'boolean'"
        v-model="editAttributeValues[definition.id]"
        :choices="BOOLEAN_CHOICES"
        :name="`field-${definition.id}`"
        :disabled="!decrypted"
      />
      <div v-else-if="definition.type === 'multi_choice'">
        <SearchableSelect
          v-bind="relationshipBinding(definition.id)"
          multiple
          placeholder="Pick one or more…"
          :aria-label="`Choices for ${definition.label}`"
          :options="multiChoiceOptions(definition.id, definition.options)"
          :disabled="!decrypted"
        />
        <div class="form-text">End-to-end encrypted. Pick as many as apply.</div>
      </div>
      <div v-else-if="definition.type === 'list'">
        <EncryptedInput
          v-model="editAttributeValues[definition.id]"
          :ciphertext="rawCiphertext(definition.id)"
          :pending="!decrypted"
          multiline
          size="sm"
          rows="3"
          placeholder="One entry per line"
          autocomplete="off"
        />
        <div class="form-text">End-to-end encrypted — one entry per line.</div>
      </div>
      <div v-else-if="definition.type === 'link_list'">
        <EncryptedInput
          v-model="editAttributeValues[definition.id]"
          :ciphertext="rawCiphertext(definition.id)"
          :pending="!decrypted"
          multiline
          size="sm"
          rows="3"
          placeholder="One https:// link per line"
          autocomplete="off"
          :state="invalidLinkLines(editAttributeValues[definition.id]).length === 0 ? null : false"
        />
        <div v-if="invalidLinkLines(editAttributeValues[definition.id]).length" class="text-danger small mt-1">
          Every line must be a full http:// or https:// link. Not a link: {{ invalidLinkLines(editAttributeValues[definition.id]).join(', ') }}
        </div>
        <ul v-if="validLinks(editAttributeValues[definition.id]).length" class="list-unstyled small mt-1 mb-0">
          <li v-for="href in validLinks(editAttributeValues[definition.id])" :key="href" class="text-truncate">
            <a :href="href" target="_blank" rel="noopener noreferrer" title="Open in a new tab">
              <AppIcon :icon="ExternalLinkIcon" /> {{ href }}
            </a>
          </li>
        </ul>
        <div class="form-text">End-to-end encrypted — one link per line.</div>
      </div>
      <div v-else-if="definition.type === 'identifier_list'">
        <EncryptedInput
          v-model="editAttributeValues[definition.id]"
          :ciphertext="rawCiphertext(definition.id)"
          :pending="!decrypted"
          multiline
          size="sm"
          rows="3"
          placeholder="One entry per line"
          autocomplete="off"
        />
        <div class="form-text">Not end-to-end encrypted — one entry per line.</div>
      </div>
      <BInputGroup v-else-if="definition.type === 'url'" size="sm">
        <EncryptedInput
          v-model="editAttributeValues[definition.id]"
          :ciphertext="rawCiphertext(definition.id)"
          :pending="!decrypted"
          type="url"
          size="sm"
          placeholder="https://"
          autocomplete="off"
          :state="isValidWebUrl(editAttributeValues[definition.id]) ? null : false"
        />
        <BButton
          variant="outline-secondary"
          size="sm"
          :href="parseWebUrl(editAttributeValues[definition.id]) ?? undefined"
          :disabled="!decrypted || parseWebUrl(editAttributeValues[definition.id]) === null"
          target="_blank"
          rel="noopener noreferrer"
          aria-label="Open in a new tab"
          title="Open in a new tab"
        >
          <AppIcon :icon="ExternalLinkIcon" />
        </BButton>
        <BFormInvalidFeedback v-if="!isValidWebUrl(editAttributeValues[definition.id])" force-show>Enter a full http:// or https:// link.</BFormInvalidFeedback>
      </BInputGroup>
      <EncryptedInput
        v-else-if="definition.type === 'identifier'"
        v-model="editAttributeValues[definition.id]"
        :ciphertext="rawCiphertext(definition.id)"
        :pending="!decrypted"
        type="text"
        size="sm"
        autocomplete="off"
      />
      <EncryptedInput
        v-else
        v-model="editAttributeValues[definition.id]"
        :ciphertext="rawCiphertext(definition.id)"
        :pending="!decrypted"
        :type="inputType(definition.type)"
        :placeholder="definition.type === 'date' ? 'YYYY-MM-DD' : undefined"
        :pattern="definition.type === 'date' ? '\\d{4}-\\d{2}-\\d{2}' : undefined"
        :title="definition.type === 'date' ? 'ISO date, e.g. 2026-11-06' : undefined"
        :inputmode="definition.type === 'date' ? 'numeric' : undefined"
        :autocomplete="definition.type === 'date' ? 'off' : undefined"
        size="sm"
      />
    </BFormGroup>
    <div v-if="addableFieldOptions.length" class="mb-3">
      <SearchableSelect
        model-value=""
        placeholder="Add a custom field…"
        aria-label="Custom field to add"
        :options="addableFieldOptions"
        @update:model-value="addField(String($event))"
      />
    </div>

    <BButton size="sm" variant="primary" :disabled="!decrypted || !isDirty || !urlFieldsValid" @click="save">Save</BButton>
    <BButton v-if="isDirty" size="sm" variant="outline-secondary" class="ms-2" @click="populateEditForm">Discard changes</BButton>
    <div v-if="saveError" class="text-danger small mt-2" role="alert">{{ saveError }}</div>

  </BCard>
</template>

<style scoped>
/* A field that was just added: a soft glow that fades out, so the eye finds it. */
:deep(.field-just-added) {
  border-radius: var(--bs-border-radius);
  animation: field-just-added 2.2s ease-out;
}
@keyframes field-just-added {
  0%, 35% {
    background-color: color-mix(in srgb, var(--bs-primary) 18%, transparent);
    box-shadow: 0 0 0 0.4rem color-mix(in srgb, var(--bs-primary) 18%, transparent);
  }
  100% {
    background-color: transparent;
    box-shadow: 0 0 0 0.4rem transparent;
  }
}
@media (prefers-reduced-motion: reduce) {
  :deep(.field-just-added) { animation-duration: 0.01s; }
}
</style>
