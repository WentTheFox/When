/**
 * Integration credentials (Discord/Telegram/Steam tokens, optionally VRCX) sealed with a per-credential key from the
 * vault key ring, so the server only holds opaque blobs. A request that needs the credential carries that one key
 * (`credential_key`), which the server uses for the length of the request and discards. The vault key itself never
 * leaves this module's callers (vault.ts keeps it non-extractable).
 */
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

export async function openCredential(id: CredentialId, ciphertext: string): Promise<string> {
  return decryptString(await getRecordKey(recordId(id)), ciphertext);
}

/** True once the vault is open, asking the owner to unlock it first when it is not. False if they decline. */
export async function ensureVaultUnlocked(): Promise<boolean> {
  return isVaultUnlocked() || (await requestUnlock());
}
