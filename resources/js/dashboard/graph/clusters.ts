import type { GraphEdge, GraphNode } from './types';

/** A hub needs at least this many leaves before they are worth folding into a bubble. */
export const MIN_CLUSTER = 5;
/** Below this zoom the leaves are fully folded into their hub's bubble; above EXPAND_AT they are all shown. In between they fade. */
export const COLLAPSE_BELOW = 0.9;
export const EXPAND_AT = 1.3;

export interface Clusters {
  /** Hub (source) id to the ids of the connections folded into it. */
  leavesOf: Map<string, string[]>;
  /** Leaf (connection) id to its hub. */
  hubOf: Map<string, string>;
}

/**
 * The connections whose only link anywhere is one to a source, grouped by that source, for the sources with at
 * least `minLeaves` of them. Those are the nodes that only add noise at a wide zoom: a spoke from the hub and
 * nothing else. A connection with any other link (another source, another connection, an introducer) is never a leaf.
 */
export function findClusters(nodes: readonly GraphNode[], edges: readonly GraphEdge[], minLeaves = MIN_CLUSTER): Clusters {
  const type = new Map(nodes.map((n) => [n.id, n.type]));
  const links = new Map<string, string[]>();
  for (const e of edges) {
    if (!type.has(e.from) || !type.has(e.to) || e.from === e.to) continue;
    (links.get(e.from) ?? links.set(e.from, []).get(e.from)!).push(e.to);
    (links.get(e.to) ?? links.set(e.to, []).get(e.to)!).push(e.from);
  }

  const grouped = new Map<string, string[]>();
  for (const node of nodes) {
    if (node.type !== 'connection') continue;
    const only = links.get(node.id);
    if (only?.length !== 1 || type.get(only[0]) !== 'source') continue;
    (grouped.get(only[0]) ?? grouped.set(only[0], []).get(only[0])!).push(node.id);
  }

  const leavesOf = new Map([...grouped].filter(([, leaves]) => leaves.length >= minLeaves));
  const hubOf = new Map<string, string>();
  leavesOf.forEach((leaves, hub) => leaves.forEach((leaf) => hubOf.set(leaf, hub)));

  return { leavesOf, hubOf };
}

/** 0 when the leaves are all shown, 1 when they are all folded away, in between while zooming. */
export function collapseAmount(scale: number): number {
  return Math.min(1, Math.max(0, (EXPAND_AT - scale) / (EXPAND_AT - COLLAPSE_BELOW)));
}

/** Screen radius of a hub's bubble: grows with how many it holds (by the square root, so area follows the count) and a little with zoom. */
export function bubbleRadius(hubRadius: number, count: number, scale: number): number {
  return hubRadius + 4 * Math.sqrt(count) * Math.pow(Math.max(scale, 0.2), 0.6);
}
