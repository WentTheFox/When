<script setup lang="ts">
/**
 * Settings.vue's "Connections" card — for now, picks the custom field that lists a
 * connection's other names (previous names, nicknames). The connections search then
 * finds a connection by any of them, and shows which one matched. It also picks which
 * relationship (or connection) fields the dashboard's network graph draws its lines from.
 *
 * A list, an identifier list or a multi-line field (one name per line) works. Field labels
 * are §0.1 E2EE, hence the vault gate; the server only remembers which field was chosen and
 * never reads the names, so this adds nothing server-side to protect.
 */
import { useForm } from '@inertiajs/vue3';
import { BButton, BFormGroup, BFormSelect } from 'bootstrap-vue-next';
import { computed, ref, watch } from 'vue';
import { decryptString } from '../crypto';
import SearchableSelect from '../Components/SearchableSelect.vue';
import { rawPreview } from './rawCiphertext';
import VaultGate from './VaultGate.vue';
import { useVault } from './useVault';

type Definition = { id: string; label_ciphertext: string; type: string };

const props = defineProps<{
  definitions: Definition[];
  selectedId: string | null;
  /** Relationship and connection fields the graph could use, and the ones it uses now. */
  graphDefinitions: Definition[];
  selectedGraphIds: string[];
  /** Relationship fields an introducer can be listed in, and the one in use now. */
  introducedByDefinitions: Definition[];
  selectedIntroducedById: string | null;
  /** Introducer fields, and the primary one (where a source's introducers are kept). */
  primaryIntroducerDefinitions: Definition[];
  selectedPrimaryIntroducerId: string | null;
}>();

const { vaultUnlocked, getRecordKey } = useVault();

const labels = ref<Record<string, string>>({});
watch(vaultUnlocked, async (unlocked) => {
  if (!unlocked) return;
  // Both lists carry encrypted labels; a field may be in only one of them.
  for (const definition of [...props.definitions, ...props.graphDefinitions, ...props.introducedByDefinitions, ...props.primaryIntroducerDefinitions]) {
    if (labels.value[definition.id] !== undefined) continue;
    try {
      labels.value[definition.id] = await decryptString(await getRecordKey(definition.id), definition.label_ciphertext);
    } catch (error) {
      console.error(error);
      labels.value[definition.id] = '(could not decrypt)';
    }
  }
}, { immediate: true });

const graphOptions = computed(() =>
  props.graphDefinitions.map((d) => ({
    value: d.id,
    text: `${labels.value[d.id] ?? rawPreview(d.label_ciphertext)} (${d.type === 'relationship' ? 'relationship' : d.type === 'source' ? 'connection source' : 'connection'})`,
  })),
);

const options = computed(() => [
  { value: '', text: '(none — search by name only)' },
  ...props.definitions.map((d) => ({
    value: d.id,
    text: `${labels.value[d.id] ?? rawPreview(d.label_ciphertext)} (${d.type === 'identifier_list' ? 'identifier list' : d.type === 'list' ? 'list' : 'multi-line'})`,
  })),
]);

const introducedByOptions = computed(() => [
  { value: '', text: '(none — do not list introducers)' },
  ...props.introducedByDefinitions.map((d) => ({ value: d.id, text: labels.value[d.id] ?? rawPreview(d.label_ciphertext) })),
]);

const primaryIntroducerOptions = computed(() => [
  { value: '', text: '(none — sources have no introducers)' },
  ...props.primaryIntroducerDefinitions.map((d) => ({ value: d.id, text: labels.value[d.id] ?? rawPreview(d.label_ciphertext) })),
]);

const form = useForm({
  alternative_names_definition_id: props.selectedId ?? '',
  introduced_by_definition_id: props.selectedIntroducedById ?? '',
  primary_introducer_definition_id: props.selectedPrimaryIntroducerId ?? '',
  graph_field_ids: [...props.selectedGraphIds],
});

function save(): void {
  form.transform((data) => ({
    alternative_names_definition_id: data.alternative_names_definition_id || null,
    introduced_by_definition_id: data.introduced_by_definition_id || null,
    primary_introducer_definition_id: data.primary_introducer_definition_id || null,
    graph_field_ids: data.graph_field_ids,
  })).patch('/settings', { preserveScroll: true, onSuccess: () => form.defaults() });
}
</script>

<template>
  <section id="connections">
    <h2 class="h5 mb-3">Connections</h2>

    <VaultGate compact>
      <form @submit.prevent="save">
        <div id="alternative-names" class="mb-3">
          <p class="small text-muted">
            Pick the field where you keep a connection's other names, such as previous names or nicknames. Searching
            the connections list then finds a connection by any of them, and shows which one matched.
          </p>
          <p v-if="!definitions.length" class="small mb-0">
            No suitable fields yet — add one under Connections → Custom attributes, of type “List”, “Identifier list (not E2EE)”
            or “Multi-line” (one name per line).
          </p>
          <BFormGroup v-else label="Alternative names field" style="max-width: 28rem;">
            <BFormSelect v-model="form.alternative_names_definition_id" :options="options" size="sm" />
          </BFormGroup>
        </div>

        <div id="network-graph" class="mb-3">
          <h3 class="h6">Network graph</h3>
          <p class="small text-muted">
            Choose which fields the dashboard's network graph draws its lines from. Two connections are linked when
            either one lists the other in a chosen field, and a connection is linked to the sources a “Connection source” field lists. The graph is drawn in your browser, so it appears once the
            vault is unlocked.
          </p>
          <p v-if="!graphDefinitions.length" class="small mb-0">
            No suitable fields yet — add one under Connections → Custom attributes, of type “Relationship”, “Connection” or “Connection source”.
          </p>
          <template v-else>
            <div style="max-width: 28rem;">
              <SearchableSelect v-model="form.graph_field_ids" :options="graphOptions" multiple placeholder="(none)" aria-label="Network graph fields" />
            </div>
          </template>
        </div>

        <div id="introduced-by" class="mb-3">
          <h3 class="h6">Introducers</h3>
          <p class="small text-muted">
            When a connection lists others in an introducer field, each of them lists that connection in the field you pick
            here, marked as automatic and locked. It goes one way: the introducer's own relationships are not touched.
          </p>
          <p v-if="!introducedByDefinitions.length" class="small mb-0">
            No suitable fields yet — add one under Connections → Custom attributes, of type “Relationship”.
          </p>
          <BFormGroup v-else label="Introduced-by field" style="max-width: 28rem;">
            <BFormSelect v-model="form.introduced_by_definition_id" :options="introducedByOptions" size="sm" />
          </BFormGroup>

          <p class="small text-muted mt-3">
            A source can list the connections that introduced you to it. Those are kept in one introducer field, since you
            can have several: pick it here. A source's introducers and the connections' own introducer field are then the same list.
          </p>
          <p v-if="!primaryIntroducerDefinitions.length" class="small mb-0">
            No introducer fields yet — add one under Connections → Custom attributes, of type “Introducer”.
          </p>
          <BFormGroup v-else label="Primary introducer field" style="max-width: 28rem;">
            <BFormSelect v-model="form.primary_introducer_definition_id" :options="primaryIntroducerOptions" size="sm" />
          </BFormGroup>
        </div>

        <BButton v-if="definitions.length || graphDefinitions.length || introducedByDefinitions.length || primaryIntroducerDefinitions.length" type="submit" size="sm" variant="primary" :disabled="form.processing || !form.isDirty">
          Save
        </BButton>
      </form>
    </VaultGate>
  </section>
</template>
