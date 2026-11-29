import { describe, expect, it, vi } from 'vitest';
import type { FieldValue } from '../types';

// The value's "ciphertext" is its own plaintext here: the edge building is what is under test, not the crypto.
vi.mock('../../../crypto', () => ({ decryptString: async (_key: unknown, text: string) => text }));

import { buildIntroducerEdges, buildMembershipEdges } from '../relationshipEdges';

const value = (connection_id: string, text: string, type = 'introducer'): FieldValue => ({ connection_id, attribute_definition_id: 'f', type, value_ciphertext: text });
const key = async () => ({}) as CryptoKey;

describe('buildIntroducerEdges', () => {
  it('draws one directed edge per listed target, connections and sources alike', async () => {
    const edges = await buildIntroducerEdges([value('a', 'b\ns1')], key);
    expect(edges).toEqual([
      { from: 'a', to: 'b', kind: 'introducer' },
      { from: 'a', to: 's1', kind: 'introducer' },
    ]);
  });

  it('keeps both directions as separate edges and ignores self links, repeats and other field types', async () => {
    const edges = await buildIntroducerEdges([value('a', 'b\na\nb'), value('b', 'a'), value('c', 'a', 'relationship')], key);
    expect(edges.map((e) => `${e.from}>${e.to}`)).toEqual(['a>b', 'b>a']);
  });
});

describe('buildMembershipEdges', () => {
  it('links a connection to each source its source field lists, with no direction to dedupe on', async () => {
    const edges = await buildMembershipEdges([value('a', 's1\ns2\ns1', 'source'), value('b', 's1', 'source'), value('c', 'x', 'introducer')], key);

    expect(edges).toEqual([
      { from: 'a', to: 's1', kind: 'member' },
      { from: 'a', to: 's2', kind: 'member' },
      { from: 'b', to: 's1', kind: 'member' },
    ]);
  });
});
