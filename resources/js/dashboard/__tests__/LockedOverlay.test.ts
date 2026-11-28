import { createSSRApp, h, ref } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { describe, expect, it } from 'vitest';
import { DATA_READY } from '../dataReady';
import LockedOverlay from '../LockedOverlay.vue';
import { useVault } from '../useVault';

function render(): Promise<string> {
  return renderToString(createSSRApp({
    render: () => h(LockedOverlay, null, { default: () => h('p', { class: 'wrapped' }, 'list content') }),
  }));
}

describe('LockedOverlay', () => {
  // The vault is locked by default (it only unlocks after a real passphrase round-trip).
  it('keeps the content visible but inert, with a click-to-unlock overlay on top, while locked', async () => {
    const html = await render();
    expect(html).toContain('list content');
    expect(html).toContain('locked-content');
    expect(html).toMatch(/\binert\b/);
    expect(html).toContain('aria-hidden="true"');
    expect(html).toMatch(/<button[^>]*class="locked-overlay"/);
    expect(html).toContain('Vault locked');
  });

  it('does not ask for the unlock by itself — only the overlay button does', async () => {
    const html = await render();
    // Nothing in the markup auto-opens anything; the request is bound to the button's click only.
    expect(html).toContain('<button');
    expect(html).not.toMatch(/autofocus/);
  });

  describe('once unlocked', () => {
    const { vaultUnlocked } = useVault();

    function renderWith(ready: boolean): Promise<string> {
      const app = createSSRApp({ render: () => h(LockedOverlay, null, { default: () => h('p', 'list content') }) });
      app.provide(DATA_READY, ref(ready));

      return renderToString(app);
    }

    it('stays inert, with a busy overlay and no unlock prompt, until the page says its data is decrypted', async () => {
      vaultUnlocked.value = true;
      try {
        const html = await renderWith(false);
        expect(html).toMatch(/\binert\b/);
        expect(html).toContain('Decrypting your data');
        expect(html).not.toContain('Vault locked');
      } finally {
        vaultUnlocked.value = false;
      }
    });

    it('is transparent once the data is ready', async () => {
      vaultUnlocked.value = true;
      try {
        const html = await renderWith(true);
        expect(html).not.toMatch(/\binert\b/);
        expect(html).not.toContain('Decrypting your data');
      } finally {
        vaultUnlocked.value = false;
      }
    });
  });
});
