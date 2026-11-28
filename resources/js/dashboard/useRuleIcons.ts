/**
 * The rule-driven icons in the connections list (see iconRules.ts for the rules themselves).
 *
 * Rules and the values they look at are E2EE, so this decrypts in the browser, once the vault is
 * unlocked, and only for fields that actually have rules. A value is decrypted at most once per
 * ciphertext (every encryption has its own IV, so a changed value is a new ciphertext and an
 * unchanged one is a cache hit).
 *
 * The rules themselves (a few blobs) are decrypted up front; the values are decrypted per connection, and with
 * `lazy` only for the connections a list row asked for (`request`, when it scrolls into view), so a long
 * list costs only what is on screen. A connection's icons appear only once all its values have been decrypted
 * (an `empty` rule can't flash on before they have loaded), and its previous icons stay up while a changed
 * value is decrypted again.
 */
import { computed, type Ref, ref, watch } from 'vue';
import { decryptString } from '../crypto';
import { evaluateRules, parseIconRules } from './iconRules';
import type { ParsedRuleSet, ResolvedIcon } from './iconRules';

export interface RuleDefinition {
  id: string;
  type: string;
  icon_rules_ciphertext?: string | null;
}

export interface RuleConnectionValue {
  attribute_definition_id: string;
  value_ciphertext?: string | null;
  boolean_value?: boolean | null;
  identifier_value?: string | null;
  identifier_list_value?: string[] | null;
}

export interface RuleConnection {
  id: string;
  attribute_values: RuleConnectionValue[];
}

type RecordKeyGetter = (id: string) => Promise<CryptoKey>;

/** The same string ConnectionCard.vue builds for a value: '' = unset, booleans 'true'/'false', lists one entry per line. */
async function valueText(value: RuleConnectionValue, connectionKey: CryptoKey, cache: Map<string, string>): Promise<string> {
  if (value.value_ciphertext) {
    const cached = cache.get(value.value_ciphertext);
    if (cached !== undefined) return cached;

    const plain = await decryptString(connectionKey, value.value_ciphertext);
    cache.set(value.value_ciphertext, plain);

    return plain;
  }

  if (value.boolean_value != null) return String(value.boolean_value);
  if (value.identifier_list_value) return value.identifier_list_value.join('\n');

  return value.identifier_value ?? '';
}

export function useRuleIcons(
  connections: Ref<RuleConnection[]>,
  definitions: Ref<RuleDefinition[]>,
  vaultUnlocked: Ref<boolean>,
  getRecordKey: RecordKeyGetter,
  /** Whether each connection's account is confirmed by its sync, for the fields bound to VRChat, Discord or Telegram: connection id, then definition id. */
  syncStates?: Ref<Record<string, Record<string, boolean>>>,
  /** With `lazy`, a connection's values are only decrypted once `request` has been called for it. */
  options: { lazy?: boolean } = {},
) {
  /** Parsed rules per definition id, once decrypted. */
  const ruleSets = ref<Record<string, ParsedRuleSet>>({});
  /** True once the rules have been decrypted since the last unlock (the values follow, per connection). */
  const setsReady = ref(false);
  /** connection id -> definition id -> value text, for connections that have been decrypted. */
  const valueTexts = ref<Record<string, Record<string, string>>>({});

  const ruleSetCache = new Map<string, ParsedRuleSet>();
  const valueCache = new Map<string, string>();
  /** The signature each connection's values were decrypted for; a different one means they are stale. */
  const doneSignature = new Map<string, string>();
  const wanted = new Set<string>();
  let pass = 0;

  /** A rule blob changing is what triggers a rules pass. */
  const rulesSignature = computed(() => definitions.value.map((d) => `${d.id}:${d.icon_rules_ciphertext ?? ''}`).join('\n'));
  /** Any value change anywhere: cheap to build, and only used to find which wanted connections to look at again. */
  const valuesSignature = computed(() => {
    const ruled = new Set(definitions.value.filter((d) => d.icon_rules_ciphertext).map((d) => d.id));

    return connections.value.map((c) => connectionSignature(c, ruled)).join('\n');
  });

  function connectionSignature(connection: RuleConnection, ruled: Set<string>): string {
    const parts = [...ruled].sort();
    for (const value of connection.attribute_values) {
      if (!ruled.has(value.attribute_definition_id)) continue;
      parts.push(`${value.attribute_definition_id}:${value.value_ciphertext ?? ''}|${value.boolean_value ?? ''}|${value.identifier_value ?? ''}|${(value.identifier_list_value ?? []).join(',')}`);
    }

    return `${connection.id}/${parts.join(';')}`;
  }

  async function runRules(): Promise<void> {
    if (!vaultUnlocked.value) return;

    const current = ++pass;
    const ruled = definitions.value.filter((d) => d.icon_rules_ciphertext);

    try {
      const sets: Record<string, ParsedRuleSet> = {};
      for (const definition of ruled) {
        const ciphertext = definition.icon_rules_ciphertext!;
        let parsed = ruleSetCache.get(ciphertext);
        if (!parsed) {
          const key = await getRecordKey(definition.id);
          parsed = parseIconRules(await decryptString(key, ciphertext));
          ruleSetCache.set(ciphertext, parsed);
        }
        sets[definition.id] = parsed;
      }

      // A newer pass started while this one was awaiting: its result wins.
      if (current !== pass || !vaultUnlocked.value) return;

      ruleSets.value = sets;
      setsReady.value = true;
      await refreshWanted();
    } catch (error) {
      console.error(error);
      // Not ready would leave the page inert for good: show what there is.
      if (current === pass && vaultUnlocked.value) setsReady.value = true;
    }
  }

  /** Decrypts one connection's rule-relevant values, unless that was already done for these exact values. */
  async function computeConnection(id: string): Promise<void> {
    const connection = connections.value.find((c) => c.id === id);
    if (!connection || !vaultUnlocked.value || !setsReady.value) return;

    const ruledIds = new Set(definitions.value.filter((d) => d.icon_rules_ciphertext).map((d) => d.id));
    const signature = connectionSignature(connection, ruledIds);
    if (doneSignature.get(id) === signature) return;
    // Mark it first: a second request while this one decrypts must not start the same work again.
    doneSignature.set(id, signature);

    try {
      const perDefinition: Record<string, string> = {};
      const relevant = connection.attribute_values.filter((v) => ruledIds.has(v.attribute_definition_id));
      if (relevant.length > 0) {
        const key = await getRecordKey(id);
        for (const value of relevant) perDefinition[value.attribute_definition_id] = await valueText(value, key, valueCache);
      }

      // Locked, or changed again, while decrypting: this result is stale.
      if (!vaultUnlocked.value || doneSignature.get(id) !== signature) return;
      valueTexts.value[id] = perDefinition;
    } catch (error) {
      console.error(error);
      doneSignature.delete(id);
    }
  }

  async function refreshWanted(): Promise<void> {
    const ids = options.lazy ? [...wanted] : connections.value.map((c) => c.id);
    await Promise.all(ids.map(computeConnection));
  }

  /** A list row came into view: its icons are computed now (and kept up to date from then on). */
  function request(id: string): void {
    wanted.add(id);
    void computeConnection(id);
  }

  watch([vaultUnlocked, rulesSignature], runRules, { immediate: true });
  watch(valuesSignature, () => { void refreshWanted(); });
  // Locking drops what was decrypted, so "ready" means the rules have been decrypted since the last unlock.
  watch(vaultUnlocked, (unlocked) => {
    if (unlocked) return;
    setsReady.value = false;
    valueTexts.value = {};
    doneSignature.clear();
  });

  /** The rules have been decrypted since the last unlock; connections' icons follow as their values are. */
  const ready = computed(() => vaultUnlocked.value && setsReady.value);

  /** connection id -> the icons its rules produce, in field order then rule order. */
  const ruleIcons = computed<Record<string, ResolvedIcon[]>>(() => {
    if (!vaultUnlocked.value) return {};

    const result: Record<string, ResolvedIcon[]> = {};
    for (const connection of connections.value) {
      const perDefinition = valueTexts.value[connection.id];
      if (!perDefinition) continue;

      const icons: ResolvedIcon[] = [];
      for (const definition of definitions.value) {
        const parsed = ruleSets.value[definition.id];
        if (parsed?.kind !== 'ok' || parsed.set.rules.length === 0) continue;

        icons.push(...evaluateRules(parsed.set, definition.type, perDefinition[definition.id] ?? '', new Date(), syncStates?.value[connection.id]?.[definition.id] ?? null));
      }
      if (icons.length > 0) result[connection.id] = icons;
    }

    return result;
  });

  return { ruleIcons, ruleSets, ready, request };
}
