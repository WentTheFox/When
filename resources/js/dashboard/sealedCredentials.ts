/**
 * Integration credentials (Discord/Telegram/Steam tokens, optionally VRCX) sealed with a per-credential key from the
 * vault key ring, so the server only holds opaque blobs. A request that needs the credential carries that one key
 * (`credential_key`), which the server uses for the length of the request and discards. The vault key itself never
 * leaves this module's callers (vault.ts keeps it non-extractable).
 */
import axios from 'axios';
import { bytesToBase64, encryptString, exportAesKey, decryptString } from '../crypto';
import { createRecordKey, getRecordKey, isVaultUnlocked, VaultLockedError } from './vault';
import { requestUnlock } from './vaultModal';

export type CredentialId = 'discord' | 'telegram' | 'steam' | 'vrcx';

const recordId = (id: CredentialId): string => `integration:${id}`;

async function ensureKey(id: CredentialId): Promise<CryptoKey> {
  try {
    return await getRecordKey(recordId(id));
  } catch (e) {
    if (e instanceof VaultLockedError) throw e;
    // No key yet for this integration: first seal.
    return createRecordKey(recordId(id));
  }
}

/** Seals plaintext for an integration and returns `{ciphertext, credential_key}` to send in the same request. */
export async function sealCredential(
  id: CredentialId,
  plaintext: string,
): Promise<{ ciphertext: string; credential_key: string }> {
  const key = await ensureKey(id);
  return { ciphertext: await encryptString(key, plaintext), credential_key: await credentialKeyFor(id) };
}

export const sealCredentialJson = (id: CredentialId, value: Record<string, unknown>) =>
  sealCredential(id, JSON.stringify(value));

/** The base64 raw key for an integration's blob, to attach to a request that makes the server use that credential. */
export async function credentialKeyFor(id: CredentialId): Promise<string> {
  const key = await ensureKey(id);
  return bytesToBase64(await exportAesKey(key));
}

/** `payload` plus the credential key; throws VaultLockedError while the vault is locked. */
export async function withCredentialKey<T extends Record<string, unknown>>(
  id: CredentialId,
  payload?: T,
): Promise<T & { credential_key: string }> {
  return { ...(payload ?? ({} as T)), credential_key: await credentialKeyFor(id) };
}

/**
 * The credential key when the vault is open and this integration has one, otherwise nothing. For calls made from places
 * that do not know whether the owner sealed the credential: an unsealed one simply ignores the key, a sealed one answers
 * with "Unlock your vault" when it is missing.
 */
export async function optionalCredentialKey(id: CredentialId): Promise<{ credential_key?: string }> {
  if (!isVaultUnlocked()) return {};

  try {
    return { credential_key: bytesToBase64(await exportAesKey(await getRecordKey(recordId(id)))) };
  } catch {
    return {};
  }
}

export async function openCredential(id: CredentialId, ciphertext: string): Promise<string> {
  return decryptString(await getRecordKey(recordId(id)), ciphertext);
}

/** True once the vault is open, asking the owner to unlock it first when it is not. False if they decline. */
export async function ensureVaultUnlocked(): Promise<boolean> {
  return isVaultUnlocked() || (await requestUnlock());
}

/**
 * Credentials connected before sealing existed (Discord/Telegram/Steam) are still the server's own encrypted copy. With the
 * vault open, takes each one, seals it with a key from the vault key ring, and sends the blobs back: the server checks each
 * opens to what it held, then deletes its copy. Returns which integrations were sealed. Never throws: a failure just leaves the
 * old copy in place for the next unlock.
 */
export async function sealLegacyCredentials(): Promise<CredentialId[]> {
  if (!isVaultUnlocked()) return [];

  try {
    const { data } = await axios.post<{
      discord?: { access: string; refresh: string };
      telegram?: { session: string };
      steam?: { api_key: string };
    }>('/settings/credentials/legacy');

    const body: Record<string, { ciphertext: string; credential_key: string }> = {};
    if (data.discord) body.discord = await sealCredentialJson('discord', data.discord);
    if (data.telegram) body.telegram = await sealCredential('telegram', data.telegram.session);
    if (data.steam) body.steam = await sealCredential('steam', data.steam.api_key);

    if (Object.keys(body).length === 0) return [];

    const { data: result } = await axios.put<{ sealed: CredentialId[] }>('/settings/credentials/sealed', body);
    return result.sealed;
  } catch (error) {
    console.error(error);
    return [];
  }
}
