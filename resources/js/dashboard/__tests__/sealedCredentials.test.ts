import { beforeEach, describe, expect, it, vi } from 'vitest';
import { base64ToBytes, decryptString, generateAesKey, importAesKey } from '../../crypto';

// An in-memory stand-in for the vault's key ring: same getRecordKey/createRecordKey contract, no network.
const ring = new Map<string, CryptoKey>();
let unlocked = true;

vi.mock('../vault', () => ({
  VaultLockedError: class VaultLockedError extends Error {},
  isVaultUnlocked: () => unlocked,
  getRecordKey: async (id: string) => {
    const key = ring.get(id);
    if (!key) throw new Error(`No key found in ring for record "${id}".`);
    return key;
  },
  createRecordKey: async (id: string) => {
    const key = await generateAesKey();
    ring.set(id, key);
    return key;
  },
}));
const requestUnlock = vi.fn(async () => false);
vi.mock('../vaultModal', () => ({ requestUnlock: () => requestUnlock() }));

import { credentialKeyFor, ensureVaultUnlocked, openCredential, optionalCredentialKey, sealCredential, sealCredentialJson, withCredentialKey } from '../sealedCredentials';

beforeEach(() => {
  ring.clear();
  unlocked = true;
  requestUnlock.mockClear();
});

describe('sealedCredentials', () => {
  it('seals with a per-integration key and hands back the key that opens it', async () => {
    const { ciphertext, credential_key } = await sealCredential('steam', 'ABCDEF0123456789ABCDEF0123456789');

    expect(ciphertext).not.toContain('ABCDEF');
    const raw = base64ToBytes(credential_key);
    expect(raw).toHaveLength(32);
    expect(await decryptString(await importAesKey(raw), ciphertext)).toBe('ABCDEF0123456789ABCDEF0123456789');
    expect(await openCredential('steam', ciphertext)).toBe('ABCDEF0123456789ABCDEF0123456789');
  });

  it('reuses one key per integration and keeps integrations apart', async () => {
    const first = await credentialKeyFor('discord');

    expect(await credentialKeyFor('discord')).toBe(first);
    expect(await credentialKeyFor('telegram')).not.toBe(first);
    expect((await withCredentialKey('discord', { a: 1 }))).toEqual({ a: 1, credential_key: first });
  });

  it('seals JSON values', async () => {
    const { ciphertext, credential_key } = await sealCredentialJson('vrcx', { base_url: 'https://x.test', api_key: 'k' });

    expect(JSON.parse(await decryptString(await importAesKey(base64ToBytes(credential_key)), ciphertext))).toEqual({ base_url: 'https://x.test', api_key: 'k' });
  });

  it('never invents a key just to attach it to an unrelated request', async () => {
    expect(await optionalCredentialKey('vrcx')).toEqual({});
    expect(ring.size).toBe(0);

    await credentialKeyFor('vrcx');
    expect((await optionalCredentialKey('vrcx')).credential_key).toBeTruthy();

    unlocked = false;
    expect(await optionalCredentialKey('vrcx')).toEqual({});
  });

  it('asks to unlock only when the vault is locked', async () => {
    expect(await ensureVaultUnlocked()).toBe(true);
    expect(requestUnlock).not.toHaveBeenCalled();

    unlocked = false;
    expect(await ensureVaultUnlocked()).toBe(false);
    expect(requestUnlock).toHaveBeenCalledTimes(1);
  });
});
