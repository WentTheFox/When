<script setup lang="ts">
/**
 * A connection's linked Steam accounts: avatar and persona name, as saved by the server from your Steam friends list or
 * an earlier lookup (§0.2 tier — not E2EE, unlike the rest of the card). An ID nobody has looked up yet is a
 * placeholder, with a Sync button that asks Steam about the IDs on this connection only, using your own API key (so it
 * works for people who are not your friends). Your key is sealed with the vault, so a sync needs it unlocked. Nothing
 * renders for a connection with no Steam ID.
 */
import axios from 'axios';
import { BButton } from 'bootstrap-vue-next';
import { computed, ref } from 'vue';
import { ensureVaultUnlocked, withCredentialKey } from './sealedCredentials';
import { type SteamProfile } from './steam';

const props = defineProps<{
  connectionId: string;
  profiles: SteamProfile[];
  /** Steam is connected with an ID field chosen, so an ID can be looked up. */
  canSync?: boolean;
}>();
const emit = defineEmits<{ synced: [SteamProfile[]] }>();

const when = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

const syncing = ref(false);
const syncError = ref('');
const anyUnknown = computed(() => props.profiles.some((p) => !p.known));

async function syncNow(): Promise<void> {
  syncing.value = true;
  syncError.value = '';

  try {
    if (!(await ensureVaultUnlocked())) {
      syncError.value = 'Unlock your vault to sync: your Steam key is sealed with it.';
      return;
    }

    const { data } = await axios.post<{ profiles: SteamProfile[] }>(
      `/dashboard/connections/${props.connectionId}/steam/lookup`,
      await withCredentialKey('steam'),
    );
    emit('synced', data.profiles);
  } catch (error) {
    syncError.value = axios.isAxiosError(error) ? (error.response?.data?.message ?? 'Sync failed.') : 'Sync failed.';
  } finally {
    syncing.value = false;
  }
}
</script>

<template>
  <div v-if="profiles.length">
    <div v-for="profile in profiles" :key="profile.steam_user_id" class="d-flex align-items-center gap-3 mb-2">
      <img
        v-if="profile.picture_url"
        :src="profile.picture_url"
        :alt="`${profile.name ?? profile.steam_user_id}'s Steam avatar`"
        width="48"
        height="48"
        class="rounded flex-shrink-0 object-fit-cover"
        referrerpolicy="no-referrer"
      >
      <div v-else class="rounded bg-body-secondary flex-shrink-0" style="width: 48px; height: 48px;" aria-hidden="true" />
      <div class="small">
        <div v-if="profile.known" class="fw-semibold">{{ profile.name ?? profile.steam_user_id }}</div>
        <div v-else class="fw-semibold text-muted">Not looked up yet</div>
        <div class="text-muted font-monospace">{{ profile.steam_user_id }}</div>
        <div :class="profile.synced_at ? 'text-muted' : 'text-warning-emphasis'">{{ profile.synced_at ? `Synced ${when.format(new Date(profile.synced_at))}` : 'Not synced yet' }}</div>
      </div>
    </div>
    <div class="small d-flex flex-wrap align-items-center gap-2">
      <BButton v-if="canSync" size="sm" variant="outline-secondary" :disabled="syncing" @click="syncNow">
        {{ syncing ? 'Syncing…' : anyUnknown ? 'Sync' : 'Sync again' }}
      </BButton>
      <span class="text-muted">
        {{ canSync ? 'Sync asks Steam about this ID' : 'Connect Steam in Settings to fill this in' }}
        · not end-to-end encrypted
      </span>
    </div>
    <div v-if="syncError" class="text-danger small mt-1">{{ syncError }}</div>
  </div>
</template>
