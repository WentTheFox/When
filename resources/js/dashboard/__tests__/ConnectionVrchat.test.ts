// @vitest-environment happy-dom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const post = vi.hoisted(() => vi.fn());
vi.mock('axios', () => ({ default: { post, get: vi.fn(), isAxiosError: () => false } }));

const vault = vi.hoisted(() => ({ unlocked: true }));
vi.mock('../sealedCredentials', () => ({
  ensureVaultUnlocked: async () => vault.unlocked,
  withCredentialKey: async (id: string, payload: Record<string, unknown> = {}) => ({ ...payload, credential_key: `key-for-${id}` }),
}));

import ConnectionVrchat from '../ConnectionVrchat.vue';

const profile = {
  vrchat_user_id: 'usr_00000000-0000-0000-0000-00000000a11c',
  display_name: 'Alice',
  picture_url: null,
  discord_id: null,
  stays: 2,
  total_ms: 3600000,
  one_on_one_ms: 1800000,
  first_at: null,
  last_at: null,
};

function mountCard(props: Record<string, unknown>) {
  return mount(ConnectionVrchat, { props: { connectionId: 'c1', profiles: [], syncedAt: null, ...props } });
}

describe('ConnectionVrchat', () => {
  beforeEach(() => {
    post.mockReset();
    vault.unlocked = true;
  });

  it('shows with a Sync now button before anything is cached, once VRCX is set up', () => {
    const wrapper = mountCard({ canSync: true });

    expect(wrapper.text()).toContain('Nothing is cached for this VRChat ID yet');
    expect(wrapper.text()).toContain('Sync now');
    expect(wrapper.text()).not.toContain('Show visits');
  });

  it('renders nothing for a connection with no cached profile when VRCX is not set up', () => {
    expect(mountCard({ canSync: false }).html()).toBe('<!--v-if-->');
  });

  it('still shows the profile and the visits button when something is cached', () => {
    const wrapper = mountCard({ profiles: [profile], canSync: true });

    expect(wrapper.text()).toContain('Alice');
    expect(wrapper.text()).toContain('Show visits');
    expect(wrapper.text()).not.toContain('Nothing is cached');
  });

  it('syncs with the credential key, because the VRCX address and key are sealed', async () => {
    post.mockResolvedValue({ data: { synced_at: 'now', warnings: [] } });
    const wrapper = mountCard({ canSync: true });

    await wrapper.findAll('button').find((b) => b.text() === 'Sync now')!.trigger('click');
    await flushPromises();

    expect(post).toHaveBeenCalledWith('/dashboard/connections/c1/vrchat/sync', { credential_key: 'key-for-vrcx' });
    expect(wrapper.emitted('synced')).toHaveLength(1);
  });

  it('does not call the server when the vault stays locked', async () => {
    vault.unlocked = false;
    const wrapper = mountCard({ canSync: true });

    await wrapper.findAll('button').find((b) => b.text() === 'Sync now')!.trigger('click');
    await flushPromises();

    expect(post).not.toHaveBeenCalled();
    expect(wrapper.text()).toContain('Unlock your vault to sync');
  });
});
