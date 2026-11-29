<script setup lang="ts">
/**
 * A connection's linked Steam friends: avatar and persona name, as saved by the server from your Steam friends list
 * (§0.2 tier — not E2EE, unlike the rest of the card). An ID the sync has not seen is a placeholder. Nothing renders for a
 * connection with no Steam ID.
 */
import axios from 'axios';
import { BButton } from 'bootstrap-vue-next';
import { ref } from 'vue';
import { type SteamProfile, type SteamSummary } from './steam';

defineProps<{
  profiles: SteamProfile[];
  syncedAt: string | null;
  /** The owner has connected Steam with an ID field chosen, so a sync can run. */
  canSync?: boolean;
}>();
/** Steam only lists the whole friends list, so a sync here refreshes every friend: the new summary is handed up. */
const emit = defineEmits<{ synced: [SteamSummary] }>();

const syncing = ref(false);
const syncError = ref('');

async function syncNow(): Promise<void> {
  syncing.value = true;
  syncError.value = '';

  try {
    const { data } = await axios.post<SteamSummary>('/settings/steam/sync');
    emit('synced', data);
  } catch (error) {
    syncError.value = axios.isAxiosError(error) ? (error.response?.data?.message ?? 'Sync failed.') : 'Sync failed.';
  } finally {
    syncing.value = false;
  }
}

const when = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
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
        <div v-else class="fw-semibold text-muted">Not in your synced friends</div>
        <div class="text-muted font-monospace">{{ profile.steam_user_id }}</div>
      </div>
    </div>
    <div class="small d-flex flex-wrap align-items-center gap-2">
      <BButton v-if="canSync" size="sm" variant="outline-secondary" :disabled="syncing" @click="syncNow">
        {{ syncing ? 'Syncing…' : 'Sync all Steam friends' }}
      </BButton>
      <span class="text-muted">
        <template v-if="profiles.some((p) => p.known)">{{ syncedAt ? `Friends synced ${when.format(new Date(syncedAt))}` : 'Synced' }}</template>
        <template v-else>{{ canSync ? 'Reads your whole Steam friends list, not just this person' : 'Connect Steam in Settings to fill this in' }}</template>
        · not end-to-end encrypted
      </span>
    </div>
    <div v-if="syncError" class="text-danger small mt-1">{{ syncError }}</div>
  </div>
</template>
