<script setup lang="ts">
/**

 * Settings.vue's "Steam" card — the owner signs in through Steam (OpenID: proves which account is theirs, no password
 * involved), then supplies their own Steam Web API key, so their friends can be listed on
 * the Connections page and linked to connections, and picks which custom field holds a connection's Steam user id(s):
 * an identifier or identifier list.
 *
 * Steam has no OAuth for this, and a key belongs to one Steam account, so each owner brings their own
 * (steamcommunity.com/dev/apikey). The key is sealed in this browser (§0.1, sealedCredentials.ts): the server stores an opaque
 * blob and only gets the key that opens it with a request that needs it (checking the key, a sync), so syncing takes an
 * unlocked vault and never runs in the background. The key is never sent back to the browser. Field labels are §0.1 E2EE, hence the vault gate.
 */
import { router, useForm, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { ensureVaultUnlocked, sealCredential, withCredentialKey } from './sealedCredentials';
import { BButton, BFormGroup, BFormInput, BFormSelect } from 'bootstrap-vue-next';
import { computed, ref, watch } from 'vue';
import { decryptString } from '../crypto';
import { rawPreview } from './rawCiphertext';
import { useVault } from './useVault';
import VaultGate from './VaultGate.vue';

type Definition = { id: string; label_ciphertext: string; type: string };

const props = defineProps<{
  definitions: Definition[];
  steam: {
    connected: boolean;
    sealed?: boolean;
    account_name: string | null;
    steam_id: string | null;
    synced_at: string | null;
    user_id_definition_id: string | null;
  };
}>();

const { vaultUnlocked, getRecordKey } = useVault();

const labels = ref<Record<string, string>>({});
watch(vaultUnlocked, async (unlocked) => {
  if (!unlocked) return;
  for (const definition of props.definitions) {
    try {
      labels.value[definition.id] = await decryptString(await getRecordKey(definition.id), definition.label_ciphertext);
    } catch (error) {
      console.error(error);
      labels.value[definition.id] = '(could not decrypt)';
    }
  }
}, { immediate: true });

const fieldOptions = computed(() => [
  { value: '', text: '(none — no friends are pulled)' },
  ...props.definitions.map((d) => ({
    value: d.id,
    text: `${labels.value[d.id] ?? rawPreview(d.label_ciphertext)} (${d.type === 'identifier_list' ? 'list' : 'single'})`,
  })),
]);

const form = useForm({ steam_user_id_definition_id: props.steam.user_id_definition_id ?? '' });

function saveField(): void {
  form.transform((data) => ({ steam_user_id_definition_id: data.steam_user_id_definition_id || null })).put('/settings/steam', {
    preserveScroll: true,
    onSuccess: () => form.defaults(),
  });
}

const apiKey = ref('');
const profile = ref('');
const manual = ref(false);
// Signed in through Steam, key still to enter.
const awaitingKey = computed(() => !props.steam.connected && props.steam.steam_id !== null);
// Why the sign-in failed, when Steam sent the owner back with a problem.
const signInError = computed(() => (usePage().props.errors as Record<string, string> | undefined)?.steam_openid ?? null);
const busy = ref(false);
const message = ref<{ ok: boolean; text: string } | null>(null);

function errorText(error: unknown, fallback: string): string {
  if (!axios.isAxiosError(error)) return fallback;

  const data = error.response?.data;
  return data?.message ?? (data?.errors ? (Object.values(data.errors).flat()[0] as string) : fallback);
}

/**
 * The API key sealed in this browser with a key from the vault: the server stores only the sealed blob and gets the
 * key that opens it for this one request. Null (with a message) when the key looks wrong or the vault stays locked.
 */
async function sealApiKey(): Promise<{ ciphertext: string; credential_key: string } | null> {
  const key = apiKey.value.trim();

  if (!/^[0-9A-Fa-f]{32}$/.test(key)) {
    message.value = { ok: false, text: 'A Steam Web API key is 32 letters and digits. Copy it from steamcommunity.com/dev/apikey.' };
    return null;
  }

  if (!(await ensureVaultUnlocked())) {
    message.value = { ok: false, text: 'Unlock your vault to connect Steam: the key is sealed with it.' };
    return null;
  }

  return sealCredential('steam', key.toUpperCase());
}

async function connect(): Promise<void> {
  busy.value = true;
  message.value = null;

  try {
    const sealed = await sealApiKey();
    if (sealed === null) return;

    await axios.post('/settings/steam', {
      api_key_ciphertext: sealed.ciphertext,
      credential_key: sealed.credential_key,
      profile: profile.value.trim(),
    });
    // The key is not kept in the page a moment longer than needed.
    apiKey.value = '';
    profile.value = '';
    router.reload({ only: ['steam'] });
  } catch (error) {
    message.value = { ok: false, text: errorText(error, 'Could not connect to Steam.') };
  } finally {
    busy.value = false;
  }
}

async function saveKey(): Promise<void> {
  busy.value = true;
  message.value = null;

  try {
    const sealed = await sealApiKey();
    if (sealed === null) return;

    await axios.post('/settings/steam/key', { api_key_ciphertext: sealed.ciphertext, credential_key: sealed.credential_key });
    // The key is not kept in the page a moment longer than needed.
    apiKey.value = '';
    router.reload({ only: ['steam'] });
  } catch (error) {
    message.value = { ok: false, text: errorText(error, 'Could not check the key with Steam.') };
  } finally {
    busy.value = false;
  }
}

function disconnect(): void {
  router.delete('/settings/steam', { preserveScroll: true });
}

const syncing = ref(false);
const syncResult = ref<{ ok: boolean; text: string } | null>(null);

async function syncNow(): Promise<void> {
  syncing.value = true;
  syncResult.value = null;

  try {
    if (!(await ensureVaultUnlocked())) {
      syncResult.value = { ok: false, text: 'Unlock your vault to sync: your Steam key is sealed with it.' };
      return;
    }

    const { data } = await axios.post('/settings/steam/sync', props.steam.sealed ? await withCredentialKey('steam') : {});
    syncResult.value = {
      ok: true,
      text: data.ran
        ? `Synced. ${data.pending_friends} friend${data.pending_friends === 1 ? '' : 's'} waiting on the Connections page.`
        : 'A sync is already running.',
    };
    router.reload({ only: ['steam'] });
  } catch (error) {
    syncResult.value = { ok: false, text: errorText(error, 'Sync failed.') };

    // Steam rejected the key and the server forgot it: the card must ask for a new one.
    if (axios.isAxiosError(error) && error.response?.data?.reauth) router.reload({ only: ['steam'] });
  } finally {
    syncing.value = false;
  }
}

const hasField = computed(() => props.steam.user_id_definition_id !== null);
const syncedAt = computed(() => (props.steam.synced_at ? new Date(props.steam.synced_at).toLocaleString() : null));

// Read by the combined tab's "Sync all" button.
defineExpose({ syncNow, canSync: computed(() => props.steam.connected && hasField.value && !form.isDirty), syncing });
</script>

<template>
  <section id="steam">
    <h2 class="h5 mb-3">Steam</h2>
    <p class="small text-muted">
      List your Steam <strong>friends</strong> on the Connections page. Each one comes with a suggestion, found by matching their persona
      name against your connections, and you decide: create a connection, add their Steam ID to one you already have, or dismiss them.
      Friends who are already on a connection (by Steam ID) are skipped. What comes along: persona name, avatar and the date you became friends.
    </p>
    <p class="small text-muted">
      Once a friend is on a connection, their <strong>persona name</strong> is also added to that connection's highlight tokens (when
      you've chosen a highlight tokens field under Share links). After a rename the new name is added next to the old one, and nothing is ever removed.
    </p>
    <p class="small text-muted">
      <strong>Sync now</strong> picks up friends we are not tracking yet and refreshes names and avatars.
      Someone who unfriends you stays in the list: nothing is ever deleted.
    </p>
    <div class="alert alert-warning small" role="note">
      <strong>You sign in through Steam, then bring your own Steam Web API key.</strong> The sign-in only proves which account is yours: Steam
      tells us your SteamID, and no password or key is shared with it. Steam has no "read my friends" permission for apps, so the server uses a key from
      <a href="https://steamcommunity.com/dev/apikey" target="_blank" rel="noopener noreferrer">steamcommunity.com/dev/apikey</a> to read your
      friends list. A key cannot log in as you or change anything on your account; it only reads what Steam shows publicly. Your
      <strong>friends list must be public</strong> (Steam → Privacy Settings → Friends List: Public), or Steam refuses to share it. Your browser seals the key
      with your vault before it is sent, so the server stores only a blob it cannot open on its own. Each time you check or sync, your browser sends the key
      that opens it for that one request, and the server forgets it afterwards. That means syncing needs your vault unlocked and never happens in the
      background, and if you lose your master password you will have to connect again. The key is never shown again. You can disconnect at any time, and revoke the key on Steam's page.
      Your connections' names stay end-to-end encrypted, so your browser does the matching and creating.
    </div>

    <VaultGate compact>
      <form id="steam-user-id" class="mb-3" @submit.prevent="saveField">
        <p v-if="!definitions.length" class="small mb-0">
          No identifier or identifier list fields yet — add one under Connections → Custom attributes to hold Steam user IDs.
        </p>
        <template v-else>
          <BFormGroup
            label="Steam user ID field"
            description="Where a connection's Steam user ID (SteamID64) is kept. It has to be a different field from the VRChat, Discord and Telegram ones. You can also type a profile link or custom profile name there: saving the connection looks it up and stores the ID."
            style="max-width: 28rem;"
          >
            <BFormSelect v-model="form.steam_user_id_definition_id" :options="fieldOptions" size="sm" />
            <div v-if="form.errors.steam_user_id_definition_id" class="text-danger small">{{ form.errors.steam_user_id_definition_id }}</div>
          </BFormGroup>
          <BButton type="submit" size="sm" variant="primary" class="mt-2" :disabled="form.processing || !form.isDirty">Save field</BButton>
        </template>
      </form>

      <div v-if="steam.connected" class="d-flex flex-wrap gap-2 align-items-center">
        <span class="small">Connected to the Steam account <strong>{{ steam.account_name ?? steam.steam_id }}</strong>.</span>
        <BButton size="sm" variant="outline-secondary" :disabled="syncing || !hasField || form.isDirty" :title="!hasField ? 'Choose and save the Steam user ID field first' : form.isDirty ? 'Save the field first' : undefined" @click="syncNow">
          {{ syncing ? 'Syncing…' : 'Sync now' }}
        </BButton>
        <BButton size="sm" variant="outline-danger" @click="disconnect">Disconnect</BButton>
        <span class="small" :class="syncedAt ? 'text-muted' : 'text-warning-emphasis'">{{ syncedAt ? `Last synced ${syncedAt}` : 'Not synced yet' }}</span>
      </div>

      <form v-else-if="awaitingKey" class="d-flex flex-column gap-2" style="max-width: 28rem;" autocomplete="off" @submit.prevent="saveKey">
        <p class="small mb-1">
          Signed in through Steam as <span class="font-monospace">{{ steam.steam_id }}</span>. One more step: the key below is used to read that account's friends list.
        </p>
        <BFormGroup label="Steam Web API key" label-for="steam-api-key">
          <template #description>
            32 letters and digits, from <a href="https://steamcommunity.com/dev/apikey" target="_blank" rel="noopener noreferrer">steamcommunity.com/dev/apikey</a>.
          </template>
          <BFormInput id="steam-api-key" v-model="apiKey" type="password" size="sm" autocomplete="off" spellcheck="false" required />
        </BFormGroup>
        <div class="d-flex gap-2">
          <BButton type="submit" size="sm" variant="primary" :disabled="busy">{{ busy ? 'Checking…' : 'Connect' }}</BButton>
          <BButton size="sm" variant="outline-secondary" :disabled="busy" @click="disconnect">Start over</BButton>
        </div>
      </form>

      <div v-else>
        <a class="btn btn-primary btn-sm" href="/settings/steam/openid">Sign in through Steam</a>
        <span class="small text-muted ms-2">You'll be taken to Steam to confirm which account is yours, then brought back here.</span>
        <div v-if="signInError" class="small text-danger mt-2" role="alert">{{ signInError }}</div>

        <div class="mt-3">
          <BButton variant="link" size="sm" class="p-0" @click="manual = !manual">
            {{ manual ? 'Hide' : 'Steam sign-in not working? Enter your profile by hand' }}
          </BButton>
          <form v-if="manual" class="d-flex flex-column gap-2 mt-2" style="max-width: 28rem;" autocomplete="off" @submit.prevent="connect">
            <BFormGroup label="Steam Web API key" label-for="steam-api-key-manual">
          <template #description>
            32 letters and digits, from <a href="https://steamcommunity.com/dev/apikey" target="_blank" rel="noopener noreferrer">steamcommunity.com/dev/apikey</a>.
          </template>
              <BFormInput id="steam-api-key-manual" v-model="apiKey" type="password" size="sm" autocomplete="off" spellcheck="false" required />
            </BFormGroup>
            <BFormGroup label="Your Steam profile" label-for="steam-profile" description="Your SteamID64, your steamcommunity.com profile URL, or your custom profile name. Not verified: it is whatever you type.">
              <BFormInput id="steam-profile" v-model="profile" size="sm" autocomplete="off" spellcheck="false" placeholder="https://steamcommunity.com/id/yourname" required />
            </BFormGroup>
            <div>
              <BButton type="submit" size="sm" variant="primary" :disabled="busy">{{ busy ? 'Checking…' : 'Connect' }}</BButton>
            </div>
          </form>
        </div>
      </div>

      <div v-if="message" class="small mt-2" :class="message.ok ? 'text-muted' : 'text-danger'" role="status">{{ message.text }}</div>
      <div v-if="syncResult" class="small mt-2" :class="syncResult.ok ? 'text-success' : 'text-danger'" role="status">{{ syncResult.text }}</div>
    </VaultGate>
  </section>
</template>
