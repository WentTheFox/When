import type { GraphEdge } from './types';

export interface Arrow { from: string; to: string; kind: 'introducer' | 'source' }

/**
 * Which links get an arrowhead, and which way it points:
 *  - an introducer field: from the connection that led to meeting or discovering, to the connection or source it lists;
 *  - a source always introduces: from it to each connection met through it ('introduced' edges run connection to source),
 *    unless that connection is also listed as the source's introducer, in which case only the introducer arrow remains.
 * `lines` are the edges whose plain line is still drawn (the replaced source arrows' lines are not).
 */
export function arrowsFor(edges: readonly GraphEdge[]): { arrows: Arrow[]; lines: GraphEdge[] } {
  const introducerPairs = new Set(edges.filter((e) => e.kind === 'introducer').map((e) => `${e.from}|${e.to}`));
  const lines = edges.filter((e) => !(e.kind === 'introduced' && introducerPairs.has(`${e.from}|${e.to}`)));

  const arrows = lines.flatMap((e): Arrow[] => {
    if (e.kind === 'introducer') return [{ from: e.from, to: e.to, kind: 'introducer' }];
    if (e.kind === 'introduced') return [{ from: e.to, to: e.from, kind: 'source' }];

    return [];
  });

  return { arrows, lines };
}
