import { beforeEach, describe, expect, it, vi } from 'vitest';

const post = vi.fn();
vi.mock('axios', () => ({ default: { post: (...a: unknown[]) => post(...a) } }));

let unlocked = false;
vi.mock('../vault', () => ({ isVaultUnlocked: () => unlocked }));
vi.mock('../sealedCredentials', () => ({ withCredentialKey: async () => ({ credential_key: 'k' }) }));

import { resetAutoSyncAttempts, syncOnBrokenAvatar } from '../useAvatarAutoSync';

beforeEach(() => {
  post.mockReset();
  resetAutoSyncAttempts();
  unlocked = false;
});

describe('syncOnBrokenAvatar', () => {
  it('runs Discord lookup without the vault, once per connection', async () => {
    post.mockResolvedValue({ data: { profiles: [1] } });

    expect(await syncOnBrokenAvatar('c1', 'discord')).toEqual({ provider: 'discord', profiles: [1] });
    expect(await syncOnBrokenAvatar('c1', 'discord')).toBeNull();
    expect(post).toHaveBeenCalledTimes(1);
    expect(post).toHaveBeenCalledWith('/dashboard/connections/c1/discord/lookup');
  });

  it('skips VRChat and Steam while the vault is locked, then runs once unlocked', async () => {
    expect(await syncOnBrokenAvatar('c1', 'steam')).toBeNull();
    expect(await syncOnBrokenAvatar('c1', 'vrchat')).toBeNull();
    expect(post).not.toHaveBeenCalled();

    unlocked = true;
    post.mockResolvedValue({ data: { profiles: [2], ran: true } });
    expect(await syncOnBrokenAvatar('c1', 'steam')).toEqual({ provider: 'steam', profiles: [2] });
    expect(post).toHaveBeenCalledWith('/dashboard/connections/c1/steam/lookup', { credential_key: 'k' });
    expect(await syncOnBrokenAvatar('c1', 'vrchat')).toMatchObject({ provider: 'vrchat' });
    expect(post).toHaveBeenLastCalledWith('/dashboard/connections/c1/vrchat/sync', { credential_key: 'k' });
  });

  it('ignores telegram and swallows failures', async () => {
    expect(await syncOnBrokenAvatar('c1', 'telegram')).toBeNull();
    post.mockRejectedValue(new Error('429'));
    expect(await syncOnBrokenAvatar('c2', 'discord')).toBeNull();
  });
});
