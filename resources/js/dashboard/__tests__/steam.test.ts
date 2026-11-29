import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { describe, expect, it } from 'vitest';
import PendingSteamFriendsPanel from '../PendingSteamFriendsPanel.vue';
import { type MatchCandidate } from '../friendMatching';
import { type PendingSteamFriend, steamFriendName, steamFriendNames } from '../steam';

const friend = (over: Partial<PendingSteamFriend> = {}): PendingSteamFriend => ({
  id: 'row-1',
  steam_user_id: '76561190000000001',
  name: 'Fox Person',
  picture_url: null,
  friend_since: null,
  ...over,
});

describe('steamFriendName', () => {
  it('leads with the persona name, then falls back to the SteamID', () => {
    expect(steamFriendName(friend())).toBe('Fox Person');
    expect(steamFriendName(friend({ name: null }))).toBe('76561190000000001');
  });
});

describe('steamFriendNames', () => {
  it('lists the persona name, for matching against connections', () => {
    expect(steamFriendNames(friend())).toEqual(['Fox Person']);
    expect(steamFriendNames(friend({ name: null }))).toEqual([null]);
  });
});

describe('PendingSteamFriendsPanel', () => {
  const one = (id: string, name: string): PendingSteamFriend => friend({ id, steam_user_id: `7656119000000000${id}`, name });
  const candidates: MatchCandidate[] = [{ id: 'c1', name: 'Alice', tokens: [] }, { id: 'c2', name: 'Bob', tokens: [] }];
  const warning = 'turns the Steam ID field into an identifier list';

  function render(friends: PendingSteamFriend[], singleField: boolean): Promise<string> {
    return renderToString(createSSRApp({
      render: () => h(PendingSteamFriendsPanel as object, { friends, candidates, ready: true, singleField, needsConversion: () => false, busy: false }),
    }));
  }

  it('shows each friend with their persona name, SteamID and the suggested connection', async () => {
    const html = await render([one('1', 'Alice')], true);
    expect(html).toContain('Steam friends to add');
    expect(html).toContain('Alice');
    expect(html).toContain('7656119000000000' + '1');
    expect(html).toContain('Matches');
  });

  it('warns that a single field becomes a list when two friends match one connection', async () => {
    const html = await render([one('1', 'Alice'), one('2', 'Alice')], true);
    expect(html).toContain(warning);
    expect(html).toContain('also goes to this connection');
  });

  it('does not warn for a list field, or when friends go to different connections', async () => {
    expect(await render([one('1', 'Alice'), one('2', 'Alice')], false)).not.toContain(warning);
    expect(await render([one('1', 'Alice'), one('2', 'Bob')], true)).not.toContain(warning);
  });
});
