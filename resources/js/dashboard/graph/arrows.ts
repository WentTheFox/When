import type { GraphEdge } from './types';

export interface Arrow { from: string; to: string; kind: 'introducer' | 'source' }

/**
 * Which links get an arrowhead, and which way it points:
 *  - an introducer field: from the connection that led to meeting or discovering, to the connection or source it lists;
 *  - a source always introduces: from it to each connection met through it ('introduced' edges run connection to source),
 *    unless that connection is also listed as the source's introducer, in which case only the introducer arrow remains.
 * A 'member' link (a source the connection is part of but was not met through) has no direction, and is dropped where
 * the pair is already linked by something stronger.
 * `lines` are the edges whose plain line is still drawn (the replaced links' lines are not).
 */
export function arrowsFor(edges: readonly GraphEdge[]): { arrows: Arrow[]; lines: GraphEdge[] } {
  const pair = (e: GraphEdge) => `${e.from}|${e.to}`;
  const introducerPairs = new Set(edges.filter((e) => e.kind === 'introducer').map(pair));
  const strongerPairs = new Set(edges.filter((e) => e.kind === 'introducer' || e.kind === 'introduced').map(pair));
  const lines = edges.filter((e) => {
    if (e.kind === 'introduced') return !introducerPairs.has(pair(e));
    if (e.kind === 'member') return !strongerPairs.has(pair(e));

    return true;
  });

  const arrows = lines.flatMap((e): Arrow[] => {
    if (e.kind === 'introducer') return [{ from: e.from, to: e.to, kind: 'introducer' }];
    if (e.kind === 'introduced') return [{ from: e.to, to: e.from, kind: 'source' }];

    return [];
  });

  return { arrows, lines };
}
