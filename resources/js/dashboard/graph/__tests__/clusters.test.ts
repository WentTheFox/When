import { describe, expect, it } from 'vitest';
import { bubbleRadius, collapseAmount, COLLAPSE_BELOW, EXPAND_AT, findClusters } from '../clusters';

const source = (id: string) => ({ id, type: 'source' as const, color_key: null });
const conn = (id: string) => ({ id, type: 'connection' as const, color_key: null });

describe('findClusters', () => {
  const hub = source('s1');
  const leaves = ['a', 'b', 'c', 'd', 'e', 'f'].map(conn);

  it('folds connections whose only link is to a source', () => {
    const edges = leaves.map((l) => ({ from: l.id, to: 's1', kind: 'introduced' as const }));
    const { leavesOf, hubOf } = findClusters([hub, ...leaves], edges);
    expect(leavesOf.get('s1')).toEqual(['a', 'b', 'c', 'd', 'e', 'f']);
    expect(hubOf.get('c')).toBe('s1');
  });

  it('never folds a connection that has any other link', () => {
    const edges = [
      ...leaves.map((l) => ({ from: l.id, to: 's1', kind: 'introduced' as const })),
      { from: 'a', to: 'b', kind: 'mutual' as const },
      { from: 'c', to: 's2', kind: 'member' as const },
    ];
    const { leavesOf } = findClusters([hub, source('s2'), ...leaves], edges, 3);
    expect(leavesOf.get('s1')).toEqual(['d', 'e', 'f']);
  });

  it('counts a connection linked to a source in two ways as having two links', () => {
    const edges = [
      ...leaves.map((l) => ({ from: l.id, to: 's1', kind: 'introduced' as const })),
      { from: 'a', to: 's1', kind: 'member' as const },
    ];
    expect(findClusters([hub, ...leaves], edges).leavesOf.get('s1')).not.toContain('a');
  });

  it('leaves small groups alone', () => {
    const edges = leaves.slice(0, 4).map((l) => ({ from: l.id, to: 's1', kind: 'introduced' as const }));
    expect(findClusters([hub, ...leaves], edges).leavesOf.size).toBe(0);
  });

  it('does not fold a link between connections, or to a node it does not know', () => {
    const edges = [{ from: 'a', to: 'b', kind: 'mutual' as const }, { from: 'c', to: 'ghost', kind: 'introduced' as const }];
    expect(findClusters(leaves, edges, 1).leavesOf.size).toBe(0);
  });
});

describe('collapseAmount / bubbleRadius', () => {
  it('is fully folded when zoomed out, fully shown when zoomed in, and fades between', () => {
    expect(collapseAmount(COLLAPSE_BELOW - 0.3)).toBe(1);
    expect(collapseAmount(EXPAND_AT + 1)).toBe(0);
    expect(collapseAmount((COLLAPSE_BELOW + EXPAND_AT) / 2)).toBeCloseTo(0.5);
  });

  it('grows with the count, by the square root', () => {
    const small = bubbleRadius(9, 5, 0.7) - 9;
    const big = bubbleRadius(9, 20, 0.7) - 9;
    expect(big / small).toBeCloseTo(2, 5);
  });
});
