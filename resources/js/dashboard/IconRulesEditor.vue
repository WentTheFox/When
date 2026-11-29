<script setup lang="ts">
/**
 * Per-field icon rules: "when this field's value is X, show this icon next to the connection".
 * The whole rule list is saved as one end-to-end-encrypted blob (see iconRules.ts and useRuleIcons.ts);
 * this component only edits a draft and hands the finished rule set to its parent to encrypt and save.
 */
import { BAlert, BButton, BFormCheckbox, BFormInput, BFormSelect } from 'bootstrap-vue-next';
import { computed, ref, watch } from 'vue';
import { countryKeywords, countryOptions, flagIconCode } from './countries';
import ColorPicker from './ColorPicker.vue';
import IconPicker from './IconPicker.vue';
import SearchableSelect from '../Components/SearchableSelect.vue';
import PatternPreview from './PatternPreview.vue';
import RegexPatternInput from './RegexPatternInput.vue';
import {
  allowedOps,
  compileRulePattern,
  emptyRuleSet,
  MAX_RULES_PER_FIELD,
} from './iconRules';
import type { IconRule, IconRuleSet, ParsedRuleSet, RuleCondition, RuleOp } from './iconRules';
import type { PatternPreviewConfig } from './patternPreviewTypes';

const props = defineProps<{
  /** The field's type, which decides the conditions on offer. */
  type: string;
  /** A choice field's options, for the "is one of" condition. */
  choices: string[];
  /** The choices that are saved on the field. Any other (still unsaved) choice is listed but can't be ticked yet; without this every choice can. */
  savedChoices?: string[];
  /** The saved rules once decrypted; undefined while the field has none. */
  parsed?: ParsedRuleSet;
  /** True until the field's label has decrypted, i.e. the vault is still locked. */
  pending: boolean;
  /** Which account integration (VRChat, Discord, Telegram) this field holds IDs for, if any: it unlocks the sync conditions. */
  syncProvider?: string | null;
}>();

const emit = defineEmits<{ save: [IconRuleSet] }>();

const OP_LABELS: Record<RuleOp, string> = {
  nonEmpty: 'has a value',
  empty: 'is empty',
  isTrue: 'is Yes',
  isFalse: 'is No',
  choiceIn: 'is one of',
  countryIn: 'is one of these countries',
  dateAnnual: 'month and day is',
  regex: 'matches pattern',
  range: 'is within range',
  count: 'has this many entries',
  synced: 'account is synced',
  unsynced: 'ID set, account not synced yet',
};

/** The value preview just answers "does this match?" for each example line, the same way the activity and DND pattern fields do. */
const PREVIEW_CONFIG: PatternPreviewConfig = {
  mode: 'match',
  examples: ['https://example.com/profile', 'plain text value', 'Another Value'],
  placeholder: 'Type example values to test the pattern, one per line',
};

const pageLocale = typeof document === 'undefined' ? undefined : document.documentElement.lang || undefined;
/** Every country (no "(unset)" entry) with the aliases that make "uk" or "usa" findable. */
const countryChoices = countryOptions(pageLocale)
  .filter((o) => o.value !== '')
  .map((o) => ({ ...o, flag: o.value, keywords: countryKeywords(o.value) }));

const DATE_WHEN_OPTIONS = [
  { value: 'before', text: 'still ahead this year (today is before it)' },
  { value: 'on', text: 'today (month and day match)' },
  { value: 'after', text: 'already passed this year (today is after it)' },
];

const ops = computed(() => allowedOps(props.type, !!props.syncProvider).map((op) => ({
  value: op,
  text: props.syncProvider && (op === 'synced' || op === 'unsynced') ? `${props.syncProvider}: ${OP_LABELS[op]}` : OP_LABELS[op],
})));

function clone(set: IconRuleSet): IconRuleSet {
  return JSON.parse(JSON.stringify(set)) as IconRuleSet;
}

const baseline = computed<IconRuleSet>(() => (props.parsed?.kind === 'ok' ? props.parsed.set : emptyRuleSet()));
const draft = ref<IconRuleSet>(clone(baseline.value));
/** Set when the saved blob couldn't be read: the owner may start over, which replaces it. */
const startedOver = ref(false);

watch([baseline, () => props.type], () => {
  draft.value = clone(baseline.value);
  startedOver.value = false;
}, { deep: true });

const newerVersion = computed(() => (props.parsed?.kind === 'newer' ? props.parsed.version : null));
const unreadable = computed(() => props.parsed?.kind === 'invalid' && !startedOver.value);

function conditionFor(op: RuleOp): RuleCondition {
  switch (op) {
    case 'choiceIn':
      return { op, choices: [] };
    case 'countryIn':
      return { op, countries: [] };
    case 'dateAnnual':
      return { op, when: 'on' };
    case 'regex':
      return { op, pattern: '' };
    default:
      return { op };
  }
}

function addRule(): void {
  if (draft.value.rules.length >= MAX_RULES_PER_FIELD) return;
  draft.value.rules.push({ id: crypto.randomUUID(), icon: 'star', color: null, condition: conditionFor(allowedOps(props.type, !!props.syncProvider)[0]) });
}

/** A flag has its own colours, so picking one clears the rule's colour (and the colour picker is disabled while one is chosen). */
function setIcon(rule: IconRule, icon: string | null): void {
  rule.icon = icon ?? rule.icon;
  if (flagIconCode(rule.icon) !== null) rule.color = null;
}

function removeRule(index: number): void {
  draft.value.rules.splice(index, 1);
}

function moveRule(index: number, delta: number): void {
  const target = index + delta;
  if (target < 0 || target >= draft.value.rules.length) return;
  const [rule] = draft.value.rules.splice(index, 1);
  draft.value.rules.splice(target, 0, rule);
}

function setOp(rule: IconRule, op: RuleOp): void {
  rule.condition = conditionFor(op);
}

const isSaved = (choice: string): boolean => !props.savedChoices || props.savedChoices.includes(choice);

function toggleChoice(rule: IconRule, choice: string, checked: boolean): void {
  if (rule.condition.op !== 'choiceIn') return;
  const set = new Set(rule.condition.choices);
  if (checked) set.add(choice);
  else set.delete(choice);
  // Keep the options' own order, whatever order they were ticked in.
  rule.condition.choices = props.choices.filter((c) => set.has(c));
}

function setBound(rule: IconRule, bound: 'min' | 'max', raw: string): void {
  const condition = rule.condition;
  if (condition.op !== 'range' && condition.op !== 'count') return;

  const number = raw.trim() === '' ? undefined : Number(raw);
  if (number === undefined || !Number.isFinite(number)) delete condition[bound];
  // A number of entries is a whole number, never below zero.
  else condition[bound] = condition.op === 'count' ? Math.max(0, Math.floor(number)) : number;
}

function patternInvalid(rule: IconRule): boolean {
  return rule.condition.op === 'regex' && rule.condition.pattern !== '' && compileRulePattern(rule.condition.pattern) === null;
}

/** Why a rule can't be saved yet, or null when it is complete. */
function problemWith(rule: IconRule): string | null {
  const condition = rule.condition;
  if (!rule.icon) return 'Choose an icon.';
  if (condition.op === 'choiceIn' && condition.choices.length === 0) return 'Tick at least one choice.';
  if (condition.op === 'countryIn' && condition.countries.length === 0) return 'Pick at least one country.';
  if (condition.op === 'regex') {
    if (condition.pattern === '') return 'Enter a pattern.';
    if (patternInvalid(rule)) return 'This pattern is not valid (or is over 200 characters).';
  }
  if (condition.op === 'range' || condition.op === 'count') {
    if (condition.min === undefined && condition.max === undefined) return 'Set a minimum, a maximum, or both.';
    if (condition.min !== undefined && condition.max !== undefined && condition.min > condition.max) return 'The minimum is above the maximum.';
  }

  return null;
}

const dirty = computed(() => JSON.stringify(draft.value) !== JSON.stringify(baseline.value) || startedOver.value);
const complete = computed(() => draft.value.rules.every((rule) => problemWith(rule) === null));
const readOnly = computed(() => props.pending || newerVersion.value !== null || unreadable.value);

function save(): void {
  if (readOnly.value || !dirty.value || !complete.value) return;

  const out = clone(draft.value);
  for (const rule of out.rules) rule.label = rule.label?.trim() || undefined;
  emit('save', out);
}

function discard(): void {
  draft.value = clone(baseline.value);
  startedOver.value = false;
}
</script>

<template>
  <div class="mt-3">
    <p class="fw-semibold mb-1">Icon rules</p>
    <p class="small text-muted mb-2">
      Show an icon next to a connection in the list depending on this field's value. Rules are checked in the order shown, and every rule that matches adds its icon.
      They are end-to-end encrypted, like the field itself.
    </p>

    <BAlert :model-value="newerVersion !== null" variant="warning" class="small py-2">
      These rules were saved by a newer version of the app than this page. Reload the page to edit them; they are left untouched until then.
    </BAlert>
    <BAlert :model-value="unreadable" variant="warning" class="small py-2">
      The saved rules could not be read.
      <BButton size="sm" variant="outline-danger" class="ms-2" @click="startedOver = true; draft = emptyRuleSet()">Start over</BButton>
    </BAlert>

    <template v-if="newerVersion === null && !unreadable">
      <p v-if="draft.rules.length === 0" class="small text-muted fst-italic mb-2">No rules yet.</p>

      <div v-for="(rule, index) in draft.rules" :key="rule.id" class="border rounded p-2 mb-2">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
          <span class="small text-muted">When the value</span>
          <BFormSelect
            :model-value="rule.condition.op"
            :options="ops"
            size="sm"
            class="w-auto"
            :aria-label="`Condition for rule ${index + 1}`"
            @update:model-value="setOp(rule, $event as RuleOp)"
          />

          <BFormSelect
            v-if="rule.condition.op === 'dateAnnual'"
            :model-value="rule.condition.when"
            :options="DATE_WHEN_OPTIONS"
            size="sm"
            class="w-auto"
            :aria-label="`Date comparison for rule ${index + 1}`"
            @update:model-value="rule.condition.op === 'dateAnnual' && (rule.condition.when = $event as 'before' | 'on' | 'after')"
          />

          <template v-if="rule.condition.op === 'range' || rule.condition.op === 'count'">
            <input
              type="number"
              class="form-control form-control-sm w-auto"
              style="max-width: 7rem"
              placeholder="min"
              :min="rule.condition.op === 'count' ? 0 : undefined"
              :step="rule.condition.op === 'count' ? 1 : 'any'"
              :value="rule.condition.min ?? ''"
              aria-label="Minimum"
              @input="setBound(rule, 'min', ($event.target as HTMLInputElement).value)"
            />
            <span class="small text-muted">to</span>
            <input
              type="number"
              class="form-control form-control-sm w-auto"
              style="max-width: 7rem"
              placeholder="max"
              :min="rule.condition.op === 'count' ? 0 : undefined"
              :step="rule.condition.op === 'count' ? 1 : 'any'"
              :value="rule.condition.max ?? ''"
              aria-label="Maximum"
              @input="setBound(rule, 'max', ($event.target as HTMLInputElement).value)"
            />
            <span v-if="rule.condition.op === 'count'" class="small text-muted">entries (leave one empty for no limit)</span>
          </template>

        </div>

        <div v-if="rule.condition.op === 'regex'" class="mb-2">
          <RegexPatternInput
            :id="`icon-rule-pattern-${rule.id}`"
            v-model="rule.condition.pattern"
            v-model:preview-model-value="rule.condition.preview"
            :field-label="`Icon rule ${index + 1} pattern`"
            :preview-config="PREVIEW_CONFIG"
            placeholder="e.g. ^https://"
          />
          <p class="small text-muted mt-1 mb-1">
            Matched without regard to case. Try it on example values below; one per line, saved with the rule (encrypted).
          </p>
          <PatternPreview
            v-model="rule.condition.preview"
            :pattern="rule.condition.pattern"
            v-bind="PREVIEW_CONFIG"
          />
        </div>

        <div v-if="rule.condition.op === 'countryIn'" class="mb-2">
          <SearchableSelect
            :model-value="rule.condition.countries"
            multiple
            :options="countryChoices"
            placeholder="Pick countries…"
            :aria-label="`Countries for rule ${index + 1}`"
            @update:model-value="rule.condition.op === 'countryIn' && (rule.condition.countries = $event as string[])"
          />
        </div>

        <div v-if="rule.condition.op === 'choiceIn'" class="mb-2">
          <p v-if="choices.length === 0" class="small text-muted fst-italic mb-0">This field has no choices yet.</p>
          <label
            v-for="choice in choices"
            :key="choice"
            class="d-inline-flex align-items-center gap-1 me-3 small"
            :class="{ 'text-body-secondary opacity-50': !isSaved(choice) }"
            :title="isSaved(choice) ? undefined : 'Save the choices first to use this one in a rule.'"
          >
            <input
              type="checkbox"
              class="form-check-input mt-0"
              :disabled="!isSaved(choice)"
              :checked="rule.condition.choices.includes(choice)"
              @change="toggleChoice(rule, choice, ($event.target as HTMLInputElement).checked)"
            />
            {{ choice }}
          </label>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
          <span class="small text-muted">show</span>
          <IconPicker
            :model-value="rule.icon"
            :label="`Icon for rule ${index + 1}`"
            with-flags
            :active-color="undefined"
            @update:model-value="setIcon(rule, $event)"
          />
          <ColorPicker
            v-model="rule.color"
            :label="`Colour for rule ${index + 1}`"
            preview="solid"
            :disabled="flagIconCode(rule.icon) !== null"
            :title="flagIconCode(rule.icon) !== null ? 'Flags cannot be coloured' : undefined"
          />
          <BFormInput
            :model-value="rule.label ?? ''"
            size="sm"
            class="w-auto flex-grow-1"
            maxlength="60"
            placeholder="Tooltip (optional)"
            :aria-label="`Tooltip for rule ${index + 1}`"
            @update:model-value="rule.label = String($event)"
          />
          <span class="ms-auto d-inline-flex gap-1">
            <BButton size="sm" variant="outline-secondary" :disabled="index === 0" :aria-label="`Move rule ${index + 1} up`" @click="moveRule(index, -1)">↑</BButton>
            <BButton size="sm" variant="outline-secondary" :disabled="index === draft.rules.length - 1" :aria-label="`Move rule ${index + 1} down`" @click="moveRule(index, 1)">↓</BButton>
            <BButton size="sm" variant="outline-danger" :aria-label="`Remove rule ${index + 1}`" @click="removeRule(index)">×</BButton>
          </span>
        </div>

        <p v-if="problemWith(rule)" class="small text-danger mb-0 mt-1">{{ problemWith(rule) }}</p>
      </div>

      <BFormCheckbox v-model="draft.stopAfterFirst" class="small mb-2">
        Only show the first matching rule for this field
      </BFormCheckbox>

      <div class="d-flex gap-2">
        <BButton size="sm" variant="outline-secondary" :disabled="readOnly || draft.rules.length >= MAX_RULES_PER_FIELD" @click="addRule">Add rule</BButton>
        <BButton size="sm" variant="primary" :disabled="readOnly || !dirty || !complete" @click="save">Save rules</BButton>
        <BButton v-if="dirty" size="sm" variant="outline-secondary" @click="discard">Discard changes</BButton>
      </div>
    </template>
  </div>
</template>
