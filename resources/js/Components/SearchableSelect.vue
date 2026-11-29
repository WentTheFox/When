<script setup lang="ts">
/**
 * A searchable dropdown that can show a flag/icon/color dot per row and group headings, used wherever a long list
 * has to be picked from (countries, connections). A native <select> can't show images or filter as you type.
 *
 * `v-model` is the option's `value` (a string), or with `multiple` an array of values: picking then toggles
 * the row and keeps the list open. The list opens on click, filters as you type, and closes on Escape,
 * on picking, or on a click outside. Options sharing a `group` must be adjacent; a heading is drawn
 * wherever the group changes.
 */
import 'flag-icons/css/flag-icons.min.css';
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';
import { CheckIcon, type LucideIcon } from '@lucide/vue';
import { searchRank } from '../dashboard/countries';
import AppIcon from './AppIcon.vue';
import ConnectionAvatar from './ConnectionAvatar.vue';
import SourceBadge from './SourceBadge.vue';
import SwatchDot from './SwatchDot.vue';

export interface SelectOption {
  value: string;
  text: string;
  /** ISO alpha-2 code: draws that country's flag before the text. */
  flag?: string;
  /** A palette key: draws that color's dot before the text (a source's category color). */
  swatch?: string | null;
  /** A rule icon key (palette icon or `flag:xx`): with it the option shows the source's round icon badge, in the `swatch` color, instead of the dot. */
  sourceIcon?: string | null;
  /** A Lucide icon drawn before the text. */
  icon?: LucideIcon;
  /** A round profile picture drawn before the text (a connection's linked account). */
  avatar?: string | null;
  /** Extra search terms (aliases such as "uk" for the United Kingdom); never displayed. */
  keywords?: string[];
  group?: string;
  disabled?: boolean;
}

const props = withDefaults(
  defineProps<{ options: SelectOption[]; placeholder?: string; disabled?: boolean; ariaLabel?: string; multiple?: boolean }>(),
  { placeholder: 'Select…' },
);

const model = defineModel<string | string[]>({ default: '' });

const chosen = computed(() => (Array.isArray(model.value) ? model.value : model.value === '' ? [] : [model.value]));
function isChosen(value: string): boolean {
  return Array.isArray(model.value) ? model.value.includes(value) : model.value === value;
}

const id = useId();
const root = ref<HTMLElement | null>(null);
const search = ref<HTMLInputElement | null>(null);
const trigger = ref<HTMLButtonElement | null>(null);
const panel = ref<HTMLElement | null>(null);
/** Fixed-position placement of the panel, so no scrollable/clipping ancestor can cut it off. */
const panelStyle = ref<Record<string, string>>({});
const open = ref(false);
const query = ref('');

const selected = computed(() => (props.multiple ? undefined : props.options.find((o) => o.value === model.value)));
/** The button's label in multiple mode: the chosen names in list order, or the placeholder when none. */
const chosenOptions = computed(() => props.options.filter((o) => chosen.value.includes(o.value)));
/** Any row has a mark before its name (a color dot, a source badge or a picture); rows without one keep an empty cell so the names line up. */
const hasLead = computed(() => props.options.some((o) => o.swatch || o.sourceIcon || o.avatar));
/** A badge or picture is 1.5rem across; a lone color dot is only 0.75rem. */
const hasWideLead = computed(() => props.options.some((o) => o.sourceIcon || o.avatar));
const hasIcons = computed(() => props.options.some((o) => o.icon));
const hasFlags = computed(() => props.options.some((o) => o.flag));
/**
 * What was chosen when the list opened (multiple mode): with no search these come first, so they are easy to find
 * and untick. A snapshot, not live, so ticking or unticking a row doesn't make it jump while you are using the list.
 */
const pinned = ref<Set<string>>(new Set());
const visible = computed(() => {
  const q = query.value.trim();
  let matches = props.options;
  if (!q && props.multiple && pinned.value.size && !props.options.some((o) => o.group)) {
    // Stable: each half keeps the list's own order. Skipped with groups, whose headings need their rows adjacent.
    matches = [...props.options.filter((o) => pinned.value.has(o.value)), ...props.options.filter((o) => !pinned.value.has(o.value))];
  }
  if (q) {
    // Exact name/code/alias hits first ("uk" -> United Kingdom before Ukraine), then prefixes, then substrings; ties keep list order.
    const ranked: { option: SelectOption; rank: number; index: number }[] = [];
    props.options.forEach((option, index) => {
      // The value only counts on an exact hit (it can be an opaque id).
      const rank = option.value.toLowerCase() === q.toLowerCase() ? 0 : searchRank(q, [option.text], option.keywords ?? []);
      if (rank !== null) ranked.push({ option, rank, index });
    });
    ranked.sort((a, b) => a.rank - b.rank || a.index - b.index);
    matches = ranked.map((r) => r.option);
  }
  return matches.map((o, i) => ({ ...o, heading: o.group && o.group !== matches[i - 1]?.group ? o.group : '' }));
});

function onDocumentPointerDown(event: PointerEvent): void {
  const target = event.target as Node;
  if (root.value && !root.value.contains(target) && !panel.value?.contains(target)) open.value = false;
}

const PANEL_MAX = 16 * 16 + 52; // list max-height (16rem) plus the search box
function place(): void {
  const rect = trigger.value?.getBoundingClientRect();
  if (!rect) return;
  const below = window.innerHeight - rect.bottom;
  const above = rect.top;
  const flip = below < Math.min(PANEL_MAX, 240) && above > below;
  const room = Math.max(120, (flip ? above : below) - 8);
  const style: Record<string, string> = {
    left: `${rect.left}px`,
    width: `${rect.width}px`,
    maxHeight: `${room}px`,
  };
  if (flip) style.bottom = `${window.innerHeight - rect.top + 4}px`;
  else style.top = `${rect.bottom + 4}px`;
  panelStyle.value = style;
}

// Listen for outside clicks only while the list is open.
watch(open, async (isOpen) => {
  if (isOpen) {
    document.addEventListener('pointerdown', onDocumentPointerDown);
    window.addEventListener('scroll', place, true);
    window.addEventListener('resize', place);
    query.value = '';
    pinned.value = new Set(chosen.value);
    place();
    await nextTick();
    search.value?.focus();
  } else {
    document.removeEventListener('pointerdown', onDocumentPointerDown);
    window.removeEventListener('scroll', place, true);
    window.removeEventListener('resize', place);
  }
});
onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', onDocumentPointerDown);
  window.removeEventListener('scroll', place, true);
  window.removeEventListener('resize', place);
});

function pick(option: SelectOption | undefined): void {
  if (!option || option.disabled) return;
  if (props.multiple) {
    model.value = isChosen(option.value) ? chosen.value.filter((v) => v !== option.value) : [...chosen.value, option.value];
    return;
  }
  model.value = option.value;
  open.value = false;
}
</script>

<template>
  <div ref="root" class="position-relative searchable-select" @keydown.esc="open = false">
    <button
      ref="trigger"
      type="button"
      class="form-select form-select-sm text-start text-truncate"
      :class="{ 'text-body-secondary': multiple ? !chosen.length : !selected }"
      :disabled="disabled"
      :aria-label="ariaLabel"
      aria-haspopup="listbox"
      :aria-expanded="open"
      :aria-controls="`${id}-list`"
      @click="open = !open"
    >
      <span v-if="selected?.flag" :class="`fi fi-${selected.flag.toLowerCase()} me-2`" aria-hidden="true" />
      <template v-if="multiple">
        <template v-if="chosenOptions.length">
          <span v-for="(option, index) in chosenOptions" :key="option.value">
            <template v-if="index">, </template><SourceBadge v-if="option.sourceIcon" :icon-key="option.sourceIcon" :color-key="option.swatch" size="1.3rem" class="me-1" /><SwatchDot v-else :color-key="option.swatch" class="me-1" /><ConnectionAvatar :src="option.avatar" size="1.1rem" class="me-1" />{{ option.text }}
          </span>
        </template>
        <template v-else>{{ placeholder }}</template>
      </template>
      <template v-else-if="selected"><AppIcon v-if="selected.icon" :icon="selected.icon" class="me-2" /><SourceBadge v-if="selected.sourceIcon" :icon-key="selected.sourceIcon" :color-key="selected.swatch" size="1.3rem" class="me-1" /><SwatchDot v-else :color-key="selected.swatch" class="me-1" /><ConnectionAvatar :src="selected.avatar" size="1.1rem" class="me-1" />{{ selected.text }}</template>
      <template v-else>{{ placeholder }}</template>
    </button>
    <Teleport to="body">
    <div v-if="open" ref="panel" class="searchable-select-panel card shadow-sm" :style="panelStyle" @keydown.esc="open = false">
      <input
        ref="search"
        v-model="query"
        type="search"
        class="form-control form-control-sm border-0 border-bottom rounded-0 px-3 py-2"
        placeholder="Search…"
        autocomplete="off"
        :aria-controls="`${id}-list`"
        @keydown.enter.prevent="pick(visible.find((o) => !o.disabled))"
      >
      <ul :id="`${id}-list`" class="list-unstyled mb-0 py-1 overflow-auto" role="listbox" :aria-multiselectable="multiple">
        <template v-for="option in visible" :key="option.value">
          <li v-if="option.heading" class="searchable-select-heading px-3 pt-2 pb-1 small fw-semibold text-body-secondary" role="presentation">
            {{ option.heading }}
          </li>
          <li role="option" :aria-selected="isChosen(option.value)">
            <button
              type="button"
              class="dropdown-item d-flex align-items-center py-2 px-3"
              :class="{ active: isChosen(option.value) }"
              :disabled="option.disabled"
              @click="pick(option)"
            >
              <span v-if="option.flag" :class="`fi fi-${option.flag.toLowerCase()} me-2`" aria-hidden="true" />
              <span v-else-if="hasFlags" class="me-2 searchable-select-nobox" aria-hidden="true" />
              <AppIcon v-if="option.icon" :icon="option.icon" class="me-2" />
              <span v-else-if="hasIcons" class="me-2 searchable-select-nobox" aria-hidden="true" />
              <!-- One leading cell, whichever kind of mark the row has (a source's icon badge, a color dot or a connection's picture), so mixed lists line up. -->
              <span v-if="hasLead" class="me-2 searchable-select-lead" :class="{ 'is-wide': hasWideLead }" aria-hidden="true">
                <SourceBadge v-if="option.sourceIcon" :icon-key="option.sourceIcon" :color-key="option.swatch" size="1.5rem" />
                <SwatchDot v-else-if="option.swatch" :color-key="option.swatch" />
                <ConnectionAvatar v-else-if="option.avatar" :src="option.avatar" />
              </span>
              <span class="flex-grow-1">{{ option.text }}</span>
              <AppIcon v-if="multiple && isChosen(option.value)" :icon="CheckIcon" class="ms-2" />
            </button>
          </li>
        </template>
        <li v-if="!visible.length" class="px-3 py-2 text-muted small">No match</li>
      </ul>
    </div>
    </Teleport>
  </div>
</template>

<style scoped>
.searchable-select-panel {
  position: fixed;
  z-index: 1080;
  min-width: 12rem;
  overflow: hidden;
  /* Lifts the open list off the form controls behind it. */
  box-shadow: 0 0.5rem 1.5rem rgba(0, 0, 0, 0.35), 0 0 0 1px var(--bs-border-color);
}
.searchable-select-panel ul {
  max-height: 16rem;
  overflow-y: auto;
}
.searchable-select-panel .dropdown-item {
  white-space: normal;
}
/* Rows that can't be changed: faded on a darker background, whether or not they are ticked. */
.searchable-select-panel .dropdown-item:disabled {
  opacity: 0.55;
  background-color: var(--bs-tertiary-bg);
  color: var(--bs-secondary-color);
  cursor: not-allowed;
}
/* Keeps flag-less rows (e.g. "(unset)") aligned with the flagged ones. */
.searchable-select-nobox {
  display: inline-block;
  width: 1.33em;
}
/* The same for rows without a color dot, so names line up. */
.searchable-select-lead {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 0.75rem;
  flex-shrink: 0;
}
.searchable-select-lead.is-wide {
  width: 1.5rem;
}
</style>
