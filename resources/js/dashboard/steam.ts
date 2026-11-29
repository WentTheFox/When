/**
 * Shapes for the Steam friends import (§0.2 tier: server-readable; see SteamSyncService::summary()).
 */
/** A Steam friend linked to a connection, as the sync saw them (§0.2 tier, not E2EE). */
export interface SteamProfile {
  steam_user_id: string;
  /** The server has this person's name. False is a placeholder for an ID the sync has not seen: everything else is null. */
  known: boolean;
  name: string | null;
  picture_url: string | null;
  /** When the server last asked Steam about this person, as an ISO date; null when never. */
  synced_at: string | null;
}

export interface SteamSummary {
  /** This owner has supplied a Steam Web API key and a profile. */
  connected: boolean;
  /** Connected, and a Steam user ID field is chosen: friends can be listed. */
  configured: boolean;
  account_name: string | null;
  /** The SteamID64 whose friends list is read. */
  steam_id: string | null;
  /** Signed in through Steam, API key still to enter. */
  awaiting_key: boolean;
  synced_at: string | null;
  /** Friends still waiting for the browser to link or create their connection. */
  pending_friends: number;
  /** The custom field holding Steam user ids, with the value shape its type takes. */
  field: { id: string; type: string } | null;
  /** Connection id to the synced Steam friends linked to it. */
  profiles: Record<string, SteamProfile[]>;
}

export const emptySteamSummary: SteamSummary = {
  connected: false,
  configured: false,
  account_name: null,
  steam_id: null,
  awaiting_key: false,
  synced_at: null,
  pending_friends: 0,
  field: null,
  profiles: {},
};

/** A Steam friend still waiting for the owner to act on them. */
export interface PendingSteamFriend {
  /** The server's id for the pending friend (not the SteamID). */
  id: string;
  steam_user_id: string;
  name: string | null;
  picture_url: string | null;
  /** When you became friends, as an ISO date. */
  friend_since: string | null;
}

/** What to call a friend: their persona name, else their SteamID. */
export function steamFriendName(friend: PendingSteamFriend): string {
  return friend.name || friend.steam_user_id;
}

/** Every name a friend goes by: what they are matched against your connections by. */
export function steamFriendNames(friend: PendingSteamFriend): (string | null)[] {
  return [friend.name];
}
