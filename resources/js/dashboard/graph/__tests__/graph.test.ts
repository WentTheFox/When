import { describe, expect, it } from 'vitest';
import { arrowsFor } from '../arrows';
import { layoutGraph, radialLayout, stretchToAspect, MAX_STRETCH } from '../layout';
import { focusSubgraph } from '../neighbourhood';
import { layoutTransition } from '../transition';
import type { GraphEdge, GraphNode } from '../types';
import { fitTo, MAX_SCALE, MIN_SCALE, screenToWorld, worldToScreen, zoomAt } from '../viewport';

const node = (id: string, type: GraphNode['type'] = 'connection'): GraphNode => ({ id, type, color_key: null });
const nodes = [node('a'), node('b'), node('c'), node('d'), node('s', 'source')];
const edges: GraphEdge[] = [
  { from: 'a', to: 'b', kind: 'mutual' },
  { from: 'b', to: 'c', kind: 'mutual' },
  { from: 'a', to: 's', kind: 'introduced' },
];

describe('layoutGraph', () => {
  it('is deterministic for a seed and places every node', () => {
    const one = layoutGraph(nodes, edges, 42);
    const two = layoutGraph(nodes, edges, 42);
    expect([...one]).toEqual([...two]);
    expect(one.size).toBe(nodes.length);
  });
});

describe('radialLayout', () => {
  it('puts the focus at the origin and neighbours on a ring', () => {
    const out = radialLayout('a', ['c', 'b']);
    expect(out.get('a')).toEqual({ x: 0, y: 0 });
    const r = (id: string) => Math.hypot(out.get(id)!.x, out.get(id)!.y);
    expect(r('b')).toBeCloseTo(r('c'));
  });
});

describe('focusSubgraph', () => {
  it('keeps only the node, its direct neighbours and edges touching it', () => {
    const sub = focusSubgraph(nodes, edges, 'a');
    expect(sub.nodes.map((n) => n.id).sort()).toEqual(['a', 'b', 's']);
    expect(sub.edges).toHaveLength(2);
  });

  it('keeps the direct links of every trail node visible', () => {
    const sub = focusSubgraph(nodes, edges, ['a', 'c']);
    expect(sub.nodes.map((n) => n.id).sort()).toEqual(['a', 'b', 'c', 's']);
    expect(sub.edges).toHaveLength(3);
  });

  it('shows an isolated node alone and an unknown id as empty', () => {
    expect(focusSubgraph(nodes, edges, 'd').nodes.map((n) => n.id)).toEqual(['d']);
    expect(focusSubgraph(nodes, edges, 'zzz')).toEqual({ nodes: [], edges: [] });
  });
});

describe('viewport', () => {
  it('keeps the world point under the cursor fixed while zooming', () => {
    const view = { scale: 1, tx: 10, ty: 20 };
    const cursor = { x: 100, y: 80 };
    const before = screenToWorld(view, cursor);
    const after = zoomAt(view, cursor, 2);
    expect(after.scale).toBe(2);
    const back = worldToScreen(after, before);
    expect(back.x).toBeCloseTo(cursor.x);
    expect(back.y).toBeCloseTo(cursor.y);
  });

  it('clamps scale', () => {
    expect(zoomAt({ scale: 1, tx: 0, ty: 0 }, { x: 0, y: 0 }, 1e6).scale).toBe(MAX_SCALE);
    expect(zoomAt({ scale: 1, tx: 0, ty: 0 }, { x: 0, y: 0 }, 1e-6).scale).toBe(MIN_SCALE);
  });

  it('fits points into the canvas, centred', () => {
    const view = fitTo([{ x: -50, y: 0 }, { x: 50, y: 0 }], { width: 500, height: 300 });
    const l = worldToScreen(view, { x: -50, y: 0 });
    const r = worldToScreen(view, { x: 50, y: 0 });
    expect((l.x + r.x) / 2).toBeCloseTo(250);
    expect(l.x).toBeGreaterThanOrEqual(0);
    expect(r.x).toBeLessThanOrEqual(500);
  });
});

describe('arrowsFor', () => {
  it('points a source at the connections met through it, and an introducer field at its targets', () => {
    const { arrows } = arrowsFor([
      { from: 'a', to: 's', kind: 'introduced' },
      { from: 'b', to: 'c', kind: 'introducer' },
      { from: 'b', to: 'c', kind: 'mutual' },
    ]);

    expect(arrows).toEqual([{ from: 's', to: 'a', kind: 'source' }, { from: 'b', to: 'c', kind: 'introducer' }]);
  });

  it('keeps the arrow towards the source when the connection is also its introducer, and drops the source\'s own', () => {
    const { arrows, lines } = arrowsFor([
      { from: 'a', to: 's', kind: 'introduced' },
      { from: 'a', to: 's', kind: 'introducer' },
      { from: 'b', to: 's', kind: 'introduced' },
    ]);

    expect(arrows).toEqual([{ from: 'a', to: 's', kind: 'introducer' }, { from: 's', to: 'b', kind: 'source' }]);
    expect(lines.map((e) => `${e.from}>${e.to}:${e.kind}`)).toEqual(['a>s:introducer', 'b>s:introduced']);
  });
});

describe('arrowsFor: member links', () => {
  it('draws a plain line, no arrow, for a source a connection is only part of', () => {
    const { arrows, lines } = arrowsFor([{ from: 'a', to: 's', kind: 'member' }]);

    expect(arrows).toEqual([]);
    expect(lines).toHaveLength(1);
  });

  it('drops the plain line where the pair is already linked by a stronger link', () => {
    const { lines } = arrowsFor([
      { from: 'a', to: 's', kind: 'member' },
      { from: 'a', to: 's', kind: 'introduced' },
      { from: 'b', to: 't', kind: 'member' },
      { from: 'b', to: 't', kind: 'introducer' },
      { from: 'c', to: 'u', kind: 'member' },
    ]);

    expect(lines.map((e) => `${e.from}>${e.to}:${e.kind}`)).toEqual(['a>s:introduced', 'b>t:introducer', 'c>u:member']);
  });
});

describe('layoutTransition', () => {
  const at = (x: number, y: number) => ({ x, y });

  it('moves a shown node from where it is, and grows a new one out of a shown neighbour', () => {
    const visible = new Map([['a', at(0, 0)], ['b', at(10, 10)]]);
    const next = new Map([['a', at(5, 5)], ['c', at(20, 20)], ['d', at(30, 30)]]);
    const { from, entering } = layoutTransition(visible, next, [{ from: 'a', to: 'c', kind: 'mutual' }]);

    expect(from.get('a')).toEqual(at(0, 0));
    expect(from.get('c')).toEqual(at(0, 0));
    expect(from.get('d')).toEqual(at(30, 30));
    expect([...entering].sort()).toEqual(['c', 'd']);
    expect(from.has('b')).toBe(false);
  });
});

describe('stretchToAspect', () => {
  const square = (n = 20) => new Map(Array.from({ length: n * n }, (_, i) => [`n${i}`, { x: (i % n) * 10, y: Math.floor(i / n) * 10 }]));

  it('widens a square layout to fill a wide map, leaving y alone', () => {
    const before = square();
    const after = stretchToAspect(before, 1.8);
    const p = before.get('n19')!; const q = after.get('n19')!;
    expect(q.y).toBe(p.y);
    expect(q.x / p.x).toBeCloseTo(1.8, 1);
  });

  it('heightens it for a tall map, and never stretches more than the cap', () => {
    const tall = stretchToAspect(square(), 0.5);
    expect(tall.get('n380')!.y / square().get('n380')!.y).toBeCloseTo(2, 1);
    expect(stretchToAspect(square(), 10).get('n19')!.x / 190).toBeCloseTo(MAX_STRETCH, 5);
  });

  it('leaves a layout that already has the map shape, or too few nodes, alone', () => {
    const base = square();
    expect(stretchToAspect(base, 1.02)).toBe(base);
    const few = new Map([['a', { x: 0, y: 0 }], ['b', { x: 5, y: 1 }]]);
    expect(stretchToAspect(few, 2)).toBe(few);
  });
});
