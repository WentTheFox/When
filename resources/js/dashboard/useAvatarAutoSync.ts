/**
 * A profile picture that no longer loads (the provider's URL went stale) refreshes that person through the same
 * per-person sync the connection card offers, once per page load, without ever prompting: VRChat and Steam need the
 * vault-sealed credential, so while the vault is locked they are simply skipped.
 */
import axios from 'axios';
import { isVaultUnlocked } from './vault';
import { withCredentialKey } from './sealedCredentials';

export type AutoSyncProvider = 'discord' | 'vrchat' | 'steam';

export type AutoSyncResult =
  | { provider: 'discord'; profiles: unknown[] }
  | { provider: 'steam'; profiles: unknown[] }
  | { provider: 'vrchat'; summary: unknown };

const attempted = new Set<string>();

export const isAutoSyncProvider = (provider: string | null | undefined): provider is AutoSyncProvider =>
  provider === 'discord' || provider === 'vrchat' || provider === 'steam';

/** Test hook: forget what was already tried. */
export const resetAutoSyncAttempts = (): void => attempted.clear();

/** Resolves to the fresh data, or null when nothing ran (already tried, vault locked, or the sync failed). */
export async function syncOnBrokenAvatar(connectionId: string, provider: string | null | undefined): Promise<AutoSyncResult | null> {
  if (!isAutoSyncProvider(provider)) return null;

  const key = `${provider}:${connectionId}`;
  if (attempted.has(key)) return null;

  // Sealed credentials: no vault, no sync. Not marked attempted, so unlocking later lets a retry through.
  if (provider !== 'discord' && !isVaultUnlocked()) return null;

  attempted.add(key);

  try {
    if (provider === 'discord') {
      const { data } = await axios.post<{ profiles: unknown[] }>(`/dashboard/connections/${connectionId}/discord/lookup`);
      return { provider, profiles: data.profiles };
    }

    if (provider === 'steam') {
      const { data } = await axios.post<{ profiles: unknown[] }>(
        `/dashboard/connections/${connectionId}/steam/lookup`,
        await withCredentialKey('steam'),
      );
      return { provider, profiles: data.profiles };
    }

    const { data } = await axios.post<unknown>(`/dashboard/connections/${connectionId}/vrchat/sync`, await withCredentialKey('vrcx'));
    return { provider, summary: data };
  } catch {
    // Not set up, rate limited, rejected key or the provider no longer knows them: the picture just stays broken.
    return null;
  }
}
