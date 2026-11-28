<script setup lang="ts">
/**
 * Wraps a vault-tier list. While the vault is locked the content stays
 * visible underneath (lists show their items as raw ciphertext) but is dimmed
 * and inert, with an overlay on top that asks for the unlock only when it is
 * clicked — nothing prompts just because the page opened. Once unlocked the
 * wrapper is transparent.
 *
 * The dialog itself is the one global VaultUnlockModal (DashboardLayout.vue);
 * this only requests it.
 */
import { LockIcon } from '@lucide/vue';
import { inject, ref } from 'vue';
import AppIcon from '../Components/AppIcon.vue';
import { DATA_READY } from './dataReady';
import { requestUnlock } from './vaultModal';
import { useVault } from './useVault';

const { vaultUnlocked } = useVault();
/** True where nothing stages the decryption (every page but Connections). */
const dataReady = inject(DATA_READY, ref(true));
</script>

<template>
  <div class="locked-overlay-wrap">
    <div :class="{ 'locked-content': !vaultUnlocked || !dataReady }" :inert="!vaultUnlocked || !dataReady" :aria-hidden="!vaultUnlocked || undefined" :aria-busy="vaultUnlocked && !dataReady ? 'true' : undefined">
      <slot />
    </div>
    <button v-if="!vaultUnlocked" type="button" class="locked-overlay" @click="requestUnlock()">
      <AppIcon :icon="LockIcon" />
      <span>Vault locked — click to unlock</span>
    </button>
    <!-- Unlocked, but still decrypting: nothing can be changed until all of it has arrived. -->
    <div v-else-if="!dataReady" class="locked-overlay locked-overlay-busy" role="status">
      <span>Decrypting your data…</span>
    </div>
  </div>
</template>

<style scoped>
.locked-overlay-wrap {
  position: relative;
  min-height: 6rem;
}

.locked-content {
  opacity: 0.55;
  user-select: none;
  pointer-events: none;
  overflow: hidden;
}

.locked-overlay {
  position: absolute;
  inset: 0;
  z-index: 5;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.35rem;
  border: 0;
  border-radius: var(--bs-border-radius);
  background: color-mix(in srgb, var(--bs-body-bg) 60%, transparent);
  color: var(--bs-body-color);
  cursor: pointer;
}

.locked-overlay-busy {
  cursor: progress;
}

.locked-overlay:hover:not(.locked-overlay-busy),
.locked-overlay:focus-visible:not(.locked-overlay-busy) {
  background: color-mix(in srgb, var(--bs-body-bg) 45%, transparent);
}
</style>
