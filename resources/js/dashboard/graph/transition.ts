import type { GraphEdge, Point } from './types';

/**
 * Where each node of a new layout starts when it glides there from the one on screen.
 * A node that was already shown starts where it is now; one that was not (a newly shown neighbour) starts at a
 * neighbour that was, so it grows out of it, and is listed in `entering` so it can fade in. With no shown
 * neighbour it simply appears in place.
 */
export function layoutTransition(
  visible: ReadonlyMap<string, Point>,
  next: ReadonlyMap<string, Point>,
  edges: readonly GraphEdge[],
): { from: Map<string, Point>; entering: Set<string> } {
  const anchor = new Map<string, string>();
  for (const e of edges) {
    if (visible.has(e.from) && !visible.has(e.to)) anchor.set(e.to, e.from);
    else if (visible.has(e.to) && !visible.has(e.from)) anchor.set(e.from, e.to);
  }

  const from = new Map<string, Point>();
  const entering = new Set<string>();
  for (const [id, to] of next) {
    const shown = visible.get(id);
    if (shown) {
      from.set(id, shown);
    } else {
      entering.add(id);
      from.set(id, visible.get(anchor.get(id) ?? '') ?? to);
    }
  }

  return { from, entering };
}
