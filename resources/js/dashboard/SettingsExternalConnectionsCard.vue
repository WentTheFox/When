<script setup lang="ts">
/**
 * Settings.vue's "External connections" tab — the VRChat, Discord, Telegram and Steam cards stacked on one tab,
 * with a "Sync all" button on top. Each card keeps its own form, credentials and sync (see the individual
 * SettingsXxxCard.vue files); they expose `syncNow`/`canSync`/`syncing`, and this wrapper just calls the ones that
 * are set up. The vault is unlocked once up front: every sealed credential needs it, and four parallel unlock
 * prompts would be a mess. A card that is not ready (not connected, no field chosen, unsaved changes) is skipped.
 */
import { BButton } from 'bootstrap-vue-next';
import { computed, ref } from 'vue';
import { ensureVaultUnlocked } from './sealedCredentials';
import SettingsDiscordCard from './SettingsDiscordCard.vue';
import SettingsSteamCard from './SettingsSteamCard.vue';
import SettingsTelegramCard from './SettingsTelegramCard.vue';
import SettingsVrchatCard from './SettingsVrchatCard.vue';

type Syncable = { syncNow: () => Promise<void>; canSync: boolean; syncing: boolean };

type Definition = { id: string; label_ciphertext: string; type: string };

const props = defineProps<{
  definitions: Definition[];
  vrcx: {
    sealed: boolean;
    credentials_ciphertext: string | null;
    vrchat_user_id_definition_id: string | null;
    auto_create_friends: boolean;
    synced_at: string | null;
  };
  discord: {
    available: boolean;
    connected: boolean;
    sealed?: boolean;
    seal_pending?: boolean;
    account_name: string | null;
    synced_at: string | null;
    user_id_definition_id: string | null;
  };
  telegram: {
    available: boolean;
    connected: boolean;
    sealed?: boolean;
    account_name: string | null;
    synced_at: string | null;
    user_id_definition_id: string | null;
  };
  steam: {
    connected: boolean;
    sealed?: boolean;
    account_name: string | null;
    steam_id: string | null;
    synced_at: string | null;
    user_id_definition_id: string | null;
  };
}>();

const vrchat = ref<Syncable | null>(null);
const discordCard = ref<Syncable | null>(null);
const telegramCard = ref<Syncable | null>(null);
const steamCard = ref<Syncable | null>(null);

const cards = computed(() => [vrchat.value, discordCard.value, telegramCard.value, steamCard.value].filter((c): c is Syncable => c !== null));
const ready = computed(() => cards.value.filter((c) => c.canSync));
const anySyncing = computed(() => cards.value.some((c) => c.syncing));
const summary = ref<string | null>(null);

async function syncAll(): Promise<void> {
  summary.value = null;
  const targets = ready.value;

  if (!targets.length) {
    summary.value = 'Nothing to sync yet: connect an account and choose its user ID field first.';
    return;
  }

  if (!(await ensureVaultUnlocked())) {
    summary.value = 'Unlock your vault to sync: your connections are sealed with it.';
    return;
  }

  // Each card reports its own outcome underneath its Sync now button.
  await Promise.allSettled(targets.map((card) => card.syncNow()));
  const skipped = cards.value.length - targets.length;
  summary.value = `Synced ${targets.length} connection${targets.length === 1 ? '' : 's'}${skipped ? `, skipped ${skipped} that ${skipped === 1 ? 'is' : 'are'} not set up` : ''}. Results are listed under each one.`;
}
</script>

<template>
  <div>
    <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
      <BButton variant="primary" size="sm" :disabled="anySyncing || !ready.length" @click="syncAll">
        {{ anySyncing ? 'Syncing…' : `Sync all${ready.length ? ` (${ready.length})` : ''}` }}
      </BButton>
      <span v-if="summary" class="small text-muted" role="status">{{ summary }}</span>
      <span v-else-if="!ready.length" class="small text-muted">Connect an account below to sync it.</span>
    </div>

    <SettingsVrchatCard ref="vrchat" :definitions="props.definitions" :vrcx="props.vrcx" />
    <hr class="my-4" />
    <SettingsDiscordCard ref="discordCard" :definitions="props.definitions" :discord="props.discord" />
    <template v-if="props.telegram.available">
      <hr class="my-4" />
      <SettingsTelegramCard ref="telegramCard" :definitions="props.definitions" :telegram="props.telegram" />
    </template>
    <hr class="my-4" />
    <SettingsSteamCard ref="steamCard" :definitions="props.definitions" :steam="props.steam" />
  </div>
</template>
