<script setup lang="ts">
import { ArrowRightIcon } from '@lucide/vue';
import { BButton, BFormGroup, BFormInput, BFormSelect } from 'bootstrap-vue-next';
import { computed, ref, watch } from 'vue';
import SearchableSelect from '../Components/SearchableSelect.vue';
import AppIcon from '../Components/AppIcon.vue';
import ConnectionAvatar from '../Components/ConnectionAvatar.vue';
import EncryptedInput from '../Components/EncryptedInput.vue';
import EncryptedText from '../Components/EncryptedText.vue';
import SourceBadge from '../Components/SourceBadge.vue';
import SwatchDot from '../Components/SwatchDot.vue';
import { matchConnection } from './alternativeNames';
import { requestConfirm } from './confirmModal';
import ColorPicker from './ColorPicker.vue';
import IconPicker from './IconPicker.vue';
import LockedOverlay from './LockedOverlay.vue';
import { sourceLook } from './sourceLook';
import { swatchByKey } from '../free/color-palette';
import { useResolvedTheme } from '../composables/useTheme';

interface SourceOption {
  id: string;
  category_id: string | null;
  /** Raw E2EE name, shown until `label` has been decrypted. */
  name_ciphertext: string;
  label?: string;
  /** The source's own icon key (palette icon, `flag:xx` or `brand:xx`); null to use its category's. Undefined until decrypted. */
  icon?: string | null;
  /** The source's own palette color; null to use its category's. */
  color_key?: string | null;
  /** The raw E2EE previous names, shown until `previous_names` has been decrypted. */
  previous_names_ciphertext?: string | null;
  /** Names the source went by before, or goes by as well; searches and pickers find it by them. Undefined until decrypted. */
  previous_names?: string[];
}

interface CategoryOption {
  id: string;
  label: string;
  color_key?: string | null;
  /** The category's icon, inherited by its sources. */
  icon?: string | null;
}

const props = withDefaults(defineProps<{
  sources: SourceOption[];
  categories: CategoryOption[];
  /** The connections a source's introducers can be picked from. */
  connectionOptions?: { id: string; label: string; avatar?: string | null; keywords?: string[] }[];
  /** Who introduced each source (source id to connection ids), from the connections' primary introducer field. */
  introducers?: Record<string, string[]>;
  /** The connections that have each source in their sources list (source id to connection ids). */
  members?: Record<string, string[]>;
  /** False until a primary introducer field is chosen in Settings. */
  introducersEnabled?: boolean;
  /** The name of the primary introducer field, named in the help text ('' until it has been decrypted). */
  introducersLabel?: string;
}>(), { connectionOptions: () => [], introducers: () => ({}), members: () => ({}), introducersEnabled: false, introducersLabel: '' });
const emit = defineEmits<{ openConnection: [string]; add: [string]; update: [string, string, string | null, string | null, string | null, string[] | null, string[]]; remove: [string] }>();

/** What a source shows before its name: its own icon/color, else its category's. */
function lookOf(source: SourceOption) {
  return sourceLook(source, props.categories);
}

const newName = ref('');
/** The open record; bound by the page (v-model:selected-id) so it can live in the URL hash. */
const selectedId = defineModel<string | null>('selectedId', { default: null });
const editName = ref('');
const editCategoryId = ref<string | null>(null);
/** The open source's own overrides; null means "use the category's". */
const editIcon = ref<string | null>(null);
const editColorKey = ref<string | null>(null);
/** The connections that introduced the open source. */
const editIntroducers = ref<string[]>([]);
/** The open source's previous names, one per line. */
const editPreviousNames = ref('');
const theme = useResolvedTheme();
/** What the open source shows right now (its overrides over its category's), for the preview and the picker tint. */
const editLook = computed(() => sourceLook({ category_id: editCategoryId.value, icon: editIcon.value, color_key: editColorKey.value }, props.categories));
const editTint = computed(() => {
  const swatch = swatchByKey(editLook.value.color_key ?? undefined) ?? swatchByKey('blue');

  return swatch ? swatch[theme.value] : undefined;
});

// Lists render in the order they were given (their stored order, see listOrder.ts); sorting by name here would reshuffle them as names decrypt.
const filteredSources = computed(() => {
  const query = newName.value.trim().toLowerCase();
  if (!query) return props.sources;
  return props.sources.filter((s) => matchConnection(s.label ?? '', s.previous_names ?? [], query).matches);
});

/** The previous name that matched the search, when the current name did not (so the list can say why it is there). */
function matchedPreviousName(source: SourceOption): string | null {
  const query = newName.value.trim().toLowerCase();

  return query ? matchConnection(source.label ?? '', source.previous_names ?? [], query).via : null;
}

/** The open source's connections, in the page's connection order. */
const memberOptions = computed(() => {
  const ids = new Set(props.members[selectedId.value ?? ''] ?? []);

  return props.connectionOptions.filter((c) => ids.has(c.id));
});

function add(): void {
  if (!newName.value) return;
  emit('add', newName.value);
  newName.value = '';
}

function select(id: string): void {
  selectedId.value = id;
}

const selected = computed(() => props.sources.find((s) => s.id === selectedId.value) ?? null);
/** True until the open record's name has been decrypted (e.g. opened from a deep link before unlocking). */
const pending = computed(() => selected.value !== null && selected.value.label === undefined);

// Fill the edit fields whenever the open record changes or its data does (the
// name arriving once decrypted, or an 'update' round-tripping back through
// props). While pending they stay empty and the name field shows the raw
// ciphertext instead, disabled.
watch(selected, (current) => {
  editName.value = current?.label ?? '';
  editCategoryId.value = current?.category_id ?? null;
  editIcon.value = current?.icon ?? null;
  editColorKey.value = current?.color_key ?? null;
  editIntroducers.value = [...(props.introducers[current?.id ?? ''] ?? [])];
  editPreviousNames.value = (current?.previous_names ?? []).join('\n');
}, { immediate: true, deep: true });
// The list arrives (or changes) after the connections decrypt.
watch(() => props.introducers, () => { editIntroducers.value = [...(props.introducers[selectedId.value ?? ''] ?? [])]; }, { deep: true });

/** The names in a one-per-line field: trimmed, blanks and repeats dropped. */
function namesOf(text: string): string[] {
  return [...new Set(text.split(/\r?\n/).map((line) => line.trim()).filter(Boolean))];
}

const sameList = (a: string[], b: string[]) => a.length === b.length && [...a].sort().every((v, i) => v === [...b].sort()[i]);

/** True when the form differs from the stored source, so Save only lights up while there is something to save. */
const isDirty = computed(() => {
  const current = selected.value;
  if (!current || pending.value) return false;

  return editName.value !== (current.label ?? '')
    || editCategoryId.value !== (current.category_id ?? null)
    || editIcon.value !== (current.icon ?? null)
    || editColorKey.value !== (current.color_key ?? null)
    || !sameList(namesOf(editPreviousNames.value), current.previous_names ?? [])
    || (props.introducersEnabled && !sameList(editIntroducers.value, props.introducers[current.id] ?? []));
});

function save(): void {
  if (!selectedId.value || !editName.value || pending.value || !isDirty.value) return;
  emit('update', selectedId.value, editName.value, editCategoryId.value, editIcon.value, editColorKey.value, props.introducersEnabled ? editIntroducers.value : null, namesOf(editPreviousNames.value));
}

async function remove(): Promise<void> {
  if (!selectedId.value || pending.value) return;

  const confirmed = await requestConfirm({
    title: 'Delete this source?',
    confirmText: 'Delete',
    variant: 'danger',
  });
  if (!confirmed) return;

  emit('remove', selectedId.value);
  selectedId.value = null;
}
</script>

<template>
  <div>
    <div class="row">
      <div class="col-md-4 wtf-master-column">
        <LockedOverlay>
          <div class="input-group input-group-sm mb-2">
            <BFormInput v-model="newName" type="text" placeholder="Search or new source" @keyup.enter="add" />
            <BButton variant="outline-secondary" @click="add">Add</BButton>
          </div>
          <p v-if="filteredSources.length === 0" class="text-muted small wtf-master-list">No sources found.</p>
          <div v-else class="list-group wtf-master-list">
            <button
              v-for="source in filteredSources"
              :key="source.id"
              type="button"
              class="list-group-item list-group-item-action"
              :class="{ active: selectedId === source.id }"
              @click="select(source.id)"
            >
              <SourceBadge v-if="lookOf(source).icon" :icon-key="lookOf(source).icon!" :color-key="lookOf(source).color_key" class="me-2" />
              <SwatchDot v-else :color-key="lookOf(source).color_key" class="me-2" />
              <EncryptedText :value="source.label" :ciphertext="source.name_ciphertext" />
              <!-- The search found this source by a previous name. -->
              <small v-if="matchedPreviousName(source)" class="ms-1 opacity-75">(also “{{ matchedPreviousName(source) }}”)</small>
            </button>
          </div>
        </LockedOverlay>
      </div>

      <div class="col-md-8">
        <LockedOverlay v-if="selected">
          <BFormGroup label="Name" class="mb-3">
            <EncryptedInput v-model="editName" :ciphertext="selected.name_ciphertext" :pending="pending" type="text" size="sm" />
          </BFormGroup>
          <BFormGroup label="Previous names" class="mb-3">
            <EncryptedInput
              v-model="editPreviousNames"
              :ciphertext="selected.previous_names_ciphertext"
              :pending="pending || selected.previous_names === undefined"
              multiline
              size="sm"
              rows="2"
              placeholder="One per line"
              autocomplete="off"
            />
            <div class="form-text">Other names this source went by (for example before a rename). Searches and pickers find it by them too.</div>
          </BFormGroup>
          <BFormGroup label="Category" class="mb-3">
            <BFormSelect v-model="editCategoryId" size="sm" :disabled="pending">
              <option :value="null">(none)</option>
              <option v-for="category in categories" :key="category.id" :value="category.id">{{ category.label }}</option>
            </BFormSelect>
          </BFormGroup>
          <BFormGroup label="Icon" class="mb-3">
            <div class="d-flex flex-wrap align-items-center gap-2">
              <IconPicker v-model="editIcon" label="Icon for this source" with-flags :active-color="editTint" />
              <SourceBadge v-if="editLook.icon" :icon-key="editLook.icon" :color-key="editLook.color_key" />
              <BButton v-if="editIcon" size="sm" variant="outline-secondary" :disabled="pending" @click="editIcon = null">Use category's icon</BButton>
              <span v-else class="small text-muted">{{ editLook.icon ? "From the category" : "No icon" }}</span>
            </div>
          </BFormGroup>
          <BFormGroup label="Color" class="mb-3">
            <div class="d-flex flex-wrap align-items-center gap-2">
              <ColorPicker v-model="editColorKey" label="Source color" preview="solid" :disabled="pending" />
              <BButton v-if="editColorKey" size="sm" variant="outline-secondary" :disabled="pending" @click="editColorKey = null">Use category's color</BButton>
              <span v-else class="small text-muted">{{ editLook.color_key ? "From the category" : "No color" }}</span>
            </div>
          </BFormGroup>
          <BFormGroup v-if="introducersEnabled" label="Introduced to by" class="mb-3">
            <SearchableSelect
              v-model="editIntroducers"
              multiple
              placeholder="Add a connection…"
              aria-label="Connections that introduced you to this source"
              :options="connectionOptions.map((c) => ({ value: c.id, text: c.label, avatar: c.avatar, keywords: c.keywords }))"
              :disabled="pending"
            />
            <ul v-if="editIntroducers.length" class="list-unstyled mt-2 mb-0">
              <li v-for="id in editIntroducers" :key="id" class="d-flex align-items-center gap-2 mb-1">
                <ConnectionAvatar :src="connectionOptions.find((c) => c.id === id)?.avatar" />
                <span>{{ connectionOptions.find((c) => c.id === id)?.label ?? '?' }}</span>
                <BButton
                  v-if="connectionOptions.some((c) => c.id === id)"
                  size="sm"
                  variant="outline-secondary"
                  :aria-label="`Open ${connectionOptions.find((c) => c.id === id)?.label}`"
                  :title="`Open ${connectionOptions.find((c) => c.id === id)?.label}`"
                  @click="emit('openConnection', id)"
                >
                  <AppIcon :icon="ArrowRightIcon" /> Open
                </BButton>
              </li>
            </ul>
            <div class="form-text">Kept in each connection's “{{ introducersLabel || 'introducer' }}” field, so the two stay in step.</div>
          </BFormGroup>
          <BFormGroup :label="`Connections (${memberOptions.length})`" class="mb-3">
            <p v-if="!memberOptions.length" class="small text-muted mb-0">No connection has this source in its sources list.</p>
            <ul v-else class="list-unstyled mb-0 wtf-source-members">
              <li v-for="member in memberOptions" :key="member.id" class="d-flex align-items-center gap-2 mb-1">
                <ConnectionAvatar :src="member.avatar" />
                <span>{{ member.label || '?' }}</span>
                <BButton size="sm" variant="outline-secondary" :aria-label="`Open ${member.label}`" :title="`Open ${member.label}`" @click="emit('openConnection', member.id)">
                  <AppIcon :icon="ArrowRightIcon" /> Open
                </BButton>
              </li>
            </ul>
          </BFormGroup>
          <BButton size="sm" variant="primary" :disabled="pending || !isDirty || !editName" @click="save">Save</BButton>
          <BButton size="sm" variant="outline-danger" class="ms-2" :disabled="pending" @click="remove">Delete</BButton>
        </LockedOverlay>
        <p v-else class="text-muted">Select a source on the left to rename or delete it.</p>
      </div>
    </div>
  </div>
</template>

<style scoped>
/* A busy source can have hundreds of members: scroll inside the pane instead of stretching the page. */
.wtf-source-members { max-height: 16rem; overflow-y: auto; }
</style>
