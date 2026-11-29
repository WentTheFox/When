// @vitest-environment happy-dom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const post = vi.hoisted(() => vi.fn());
vi.mock('axios', () => ({ default: { post, isAxiosError: () => false } }));

// The vault side: whether it is open, and the key a sealed request carries.
const vault = vi.hoisted(() => ({ unlocked: true }));
vi.mock('../sealedCredentials', () => ({
  ensureVaultUnlocked: async () => vault.unlocked,
  withCredentialKey: async (id: string, payload: Record<string, unknown> = {}) => ({ ...payload, credential_key: `key-for-${id}` }),
}));

import ConnectionTelegram from '../ConnectionTelegram.vue';

const profiles = [{ telegram_user_id: '42', known: true, username: 'fox', name: 'Fox', picture_url: null }];

function mountCard() {
  return mount(ConnectionTelegram, { props: { profiles, syncedAt: null, canSync: true } });
}

describe('ConnectionTelegram "Sync all Telegram contacts"', () => {
  beforeEach(() => {
    post.mockReset();
    vault.unlocked = true;
  });

  it('sends the credential key, because the session is sealed in the browser', async () => {
    post.mockResolvedValue({ data: { synced_at: 'now' } });
    const wrapper = mountCard();

    await wrapper.find('button').trigger('click');
    await flushPromises();

    expect(post).toHaveBeenCalledWith('/settings/telegram/sync', { credential_key: 'key-for-telegram' });
    expect(wrapper.emitted('synced')).toHaveLength(1);
  });

  it('does not call the server, and says why, when the vault stays locked', async () => {
    vault.unlocked = false;
    const wrapper = mountCard();

    await wrapper.find('button').trigger('click');
    await flushPromises();

    expect(post).not.toHaveBeenCalled();
    expect(wrapper.text()).toContain('Unlock your vault to sync');
    expect(wrapper.emitted('synced')).toBeUndefined();
  });
});
