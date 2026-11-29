<script setup lang="ts">
/**
 * The explorable connections map: the dashboard graph's data and layout, plus pan/zoom, hover tooltips,
 * names and profile pictures at higher zoom, and click-to-focus (a connection or a source, and only what it links to).
 *
 * It lives in a tab of the Connections page and is handed what that page has already decrypted (names, icons, other
 * names), so opening it decrypts nothing twice. §0.1: the server hands over only ids, color keys and ciphertext;
 * the relationship and introducer edges are rebuilt here from the decrypted bound fields. Profile pictures are the
 * server-readable §0.2 URLs of the connection's preferred linked account.
 */
import axios from 'axios';
import { computed, nextTick, onMounted, onUnmounted, ref, shallowRef, watch } from 'vue';
import { MinusIcon, PlusIcon, ScanIcon, XIcon } from '@lucide/vue';
import AppIcon from '../../Components/AppIcon.vue';
import RuleIcon from '../../Components/RuleIcon.vue';
import SourceBadge from '../../Components/SourceBadge.vue';
import { useResolvedTheme } from '../../composables/useTheme';
import { swatchByKey } from '../../free/color-palette';
import { matchConnection } from '../alternativeNames';
import { identityPicture, type LinkedProfiles } from '../connectionIdentity';
import { onVaultLockChange } from '../onVaultLockChange';
import { useVault } from '../useVault';
import { bubbleRadius, collapseAmount, findClusters, type Clusters } from './clusters';
import { ringAngles, ringPoint } from './iconRing';
import { layoutGraph, radialLayout, stretchToAspect } from './layout';
import { arrowsFor } from './arrows';
import { focusSubgraph } from './neighbourhood';
import { layoutTransition } from './transition';
import { buildIntroducerEdges, buildMembershipEdges, buildRelationshipEdges } from './relationshipEdges';
import type { GraphEdge, GraphNode, GraphResponse, Point } from './types';
import { fitTo, screenToWorld, worldToScreen, zoomAt, type View } from './viewport';

interface MapConnection { id: string; preferred_identity?: string | null; archived?: boolean }
/** `icon`: the source's own decrypted icon key (palette icon, `flag:xx` or `brand:xx`), null to use its category's. */
interface MapSource { id: string; category_id: string | null; icon?: string | null; color_key?: string | null }
interface MapCategory { id: string; icon?: string | null; color_key?: string | null }

const props = withDefaults(defineProps<{
  connections: MapConnection[];
  sources: MapSource[];
  categories: MapCategory[];
  profiles: Record<string, LinkedProfiles>;
  /** Decrypted names of connections and sources, by id (empty until the vault is unlocked and the page has decrypted them). */
  names: Record<string, string>;
  /** Decrypted other names by connection id, matched by the search in the background (never shown as labels). */
  alternatives: Record<string, string[]>;
  /** The tab is showing: the map re-measures, and reloads its graph if the page's data changed while it was hidden. */
  shown?: boolean;
  /** Changes whenever the page's connections, sources or their links do; the graph is fetched again when it differs from the loaded one. */
  version?: string;
  /** The page has finished decrypting the names, other names and introducers it hands over; until then the map says it is still decrypting. */
  ready?: boolean;
  /** The icons the chosen fields' rules give each connection, in the order they are drawn around its circle. */
  ruleIcons?: Record<string, { icon: string; color: string | null; label: string | null }[]>;
}>(), { shown: true, version: '', ready: true, ruleIcons: () => ({}) });

const emit = defineEmits<{ open: [id: string, isSource: boolean] }>();

/** The scale (world units to pixels) from which names and profile pictures are drawn, together. */
const LABEL_SCALE = 1.5;
/** Introducer lines and arrowheads: a brighter, solid gray than the ordinary links so they read as a different kind. */
const INTRODUCER_COLOR = { dark: '#e6e5e1', light: '#a3a19b' };

const container = ref<HTMLDivElement | null>(null);
const canvas = ref<HTMLCanvasElement | null>(null);
const loadFailed = ref(false);
const loaded = ref(false);
const resolvedTheme = useResolvedTheme();
const { getRecordKey, vaultUnlocked } = useVault();

const data = shallowRef<GraphResponse | null>(null);
const serverEdges = shallowRef<GraphEdge[]>([]);
const relationshipEdges = shallowRef<GraphEdge[]>([]);
/** Bumped on every draw so the HTML icon badges laid over the canvas follow the view. */
const frame = ref(0);
/** The nodes clicked through so far, oldest first; the last is the focus. The map shows all of their direct links. */
const trail = ref<string[]>([]);
const focusId = computed(() => trail.value[trail.value.length - 1] ?? null);
const hover = ref<{ id: string; x: number; y: number } | null>(null);

let view: View = { scale: 1, tx: 0, ty: 0 };
/** The view to go back to when the focus is cleared. */
let savedView: View | null = null;
let userMoved = false;
let size = { width: 400, height: 400 };
let drawQueued = false;
let animationFrame = 0;

const allEdges = computed<GraphEdge[]>(() => [...serverEdges.value, ...relationshipEdges.value]);
const allNodes = computed<GraphNode[]>(() => data.value?.nodes ?? []);
const nodeById = computed(() => new Map(allNodes.value.map((n) => [n.id, n])));
const connectionById = computed(() => new Map(props.connections.map((c) => [c.id, c])));

/** What is on screen: everything, or the trail's nodes with all of their direct links. */
const active = computed(() => (trail.value.length ? focusSubgraph(allNodes.value, allEdges.value, trail.value) : { nodes: allNodes.value, edges: allEdges.value }));

/** Width over height of the map, so a force layout can be stretched to use a wide map's empty sides (see stretchToAspect). */
const aspect = ref(1);

/** The force-directed layouts (everything, or several focused nodes); the expensive part, so it does not depend on the map's shape. */
const forceLayout = computed<Map<string, Point> | null>(() => {
  if (!data.value) return null;
  if (!focusId.value) return layoutGraph(allNodes.value, allEdges.value, data.value.seed);
  if (trail.value.length > 1) return layoutGraph(active.value.nodes, active.value.edges, data.value.seed);

  return null;
});

const positions = computed<Map<string, Point>>(() => {
  if (!data.value) return new Map();
  if (forceLayout.value) return stretchToAspect(forceLayout.value, aspect.value);

  const others = active.value.nodes.filter((n) => n.id !== focusId.value).map((n) => n.id);
  return radialLayout(focusId.value, others);
});

const degree = computed(() => {
  const counts = new Map<string, number>();
  allEdges.value.forEach((e) => {
    counts.set(e.from, (counts.get(e.from) ?? 0) + 1);
    counts.set(e.to, (counts.get(e.to) ?? 0) + 1);
  });
  return counts;
});

function nameOf(id: string): string {
  return props.names[id] ?? '';
}

// ---- search ----------------------------------------------------------------------------------------------

const search = ref('');
const query = computed(() => search.value.trim().toLowerCase());

/** Ids of the nodes on screen that match the search by name or, for connections, by another name. */
const matches = computed<Set<string>>(() => {
  const found = new Set<string>();
  if (!query.value) return found;
  active.value.nodes.forEach((n) => {
    if (matchConnection(nameOf(n.id), props.alternatives[n.id] ?? [], query.value).matches) found.add(n.id);
  });
  return found;
});
/** Archived connections stay on the map, dimmed by tinting them towards the background rather than by transparency, so lines and arrows behind them don't show through. */
const ARCHIVED_TINT = 0.6;
const isArchived = (node: { id: string; type: string }) => node.type === 'connection' && !!connectionById.value.get(node.id)?.archived;
const dimmed = (id: string) => !!query.value && !matches.value.has(id);
function clearSearch(): void { search.value = ''; }

const focusName = computed(() => (focusId.value ? nameOf(focusId.value) : ''));

function pictureOf(id: string): string | null {
  const connection = connectionById.value.get(id);
  return connection ? identityPicture(connection.preferred_identity, props.profiles[id] ?? {}) : null;
}

/** A source's own icon, else its category's. */
function iconOf(id: string): string | null {
  const source = props.sources.find((s) => s.id === id);
  const category = source?.category_id ? props.categories.find((c) => c.id === source.category_id) : undefined;

  return source?.icon ?? category?.icon ?? null;
}

/**
 * A node's colour key. A source's own colour, else its category's, read from what the page holds now (the graph the
 * server sent is only as new as the last fetch, so a colour changed since would show the old one); the node's own key
 * is the fallback for a source the page does not know.
 */
function colorKeyOf(node: GraphNode): string | null {
  if (node.type !== 'source') return node.color_key;

  const source = props.sources.find((s) => s.id === node.id);
  if (!source) return node.color_key;
  const category = source.category_id ? props.categories.find((c) => c.id === source.category_id) : undefined;

  return source.color_key ?? category?.color_key ?? null;
}

/**
 * Sources with an icon get their round badge (the same one the Sources list uses, so flags, brands and every
 * palette icon draw identically) laid over the canvas circle. Pointer events pass through to the canvas.
 */
const badges = computed(() => {
  void frame.value;
  if (!loaded.value) return [];

  return active.value.nodes.flatMap((node) => {
    const icon = node.type === 'source' ? iconOf(node.id) : null;
    const at = posOf(node.id);
    if (!icon || !at) return [];

    const s = worldToScreen(view, at);
    const r = radiusOf(node);
    if (s.x < -r || s.y < -r || s.x > size.width + r || s.y > size.height + r) return [];

    return [{ id: node.id, icon, color_key: colorKeyOf(node), x: s.x, y: s.y, diameter: r * 2, dim: dimmed(node.id), match: matches.value.has(node.id), alpha: alphaOf(node.id) }];
  });
});

/**
 * The rule icons of the fields chosen in Settings, sitting on the border of each connection's circle: the first at
 * the lower right, then evenly spaced (see iconRing.ts). HTML laid over the canvas like the source badges, shown from
 * the zoom at which names and pictures appear, so they are big enough to read.
 */
const ruleBadges = computed(() => {
  void frame.value;
  if (!loaded.value || view.scale < LABEL_SCALE) return [];

  return active.value.nodes.flatMap((node) => {
    const icons = node.type === 'connection' ? props.ruleIcons[node.id] : undefined;
    const at = icons?.length ? posOf(node.id) : null;
    if (!icons || !at) return [];

    const s = worldToScreen(view, at);
    const r = radiusOf(node);
    if (s.x < -r * 2 || s.y < -r * 2 || s.x > size.width + r * 2 || s.y > size.height + r * 2) return [];

    const diameter = r * 1.05;
    const opacity = dimmed(node.id) ? 0.2 : alphaOf(node.id);

    return ringAngles(icons.length).map((angle, i) => {
      const p = ringPoint(s.x, s.y, r, angle);
      const swatch = swatchByKey(icons[i].color ?? undefined);

      return {
        key: `${node.id}:${i}`,
        icon: icons[i].icon,
        label: icons[i].label,
        x: p.x,
        y: p.y,
        diameter,
        opacity,
        color: swatch ? swatch[resolvedTheme.value] : undefined,
      };
    });
  });
});

/**
 * The colour of an introducer link (its line and arrowhead) that starts at `originId`: the source's own colour when that
 * is a source with one (its override, else its category's, as the server resolves it), else the shared introducer grey.
 * Links that start at a connection keep the grey, even when they point at a source.
 */
function introducerLinkColor(originId: string, dark: boolean): string {
  const origin = nodeById.value.get(originId);

  return origin?.type === 'source' && colorKeyOf(origin) ? colorOf(origin) : INTRODUCER_COLOR[dark ? 'dark' : 'light'];
}

function colorOf(node: GraphNode): string {
  const swatch = swatchByKey(colorKeyOf(node) ?? undefined) ?? swatchByKey('blue');
  return swatch ? (resolvedTheme.value === 'dark' ? swatch.dark : swatch.light) : '#6181b6';
}

const initialOf = (id: string) => (nameOf(id).trim()[0] ?? '?').toUpperCase();

/** Sources a connection was met through, for the tooltip. */
function sourcesOf(id: string): string[] {
  return allEdges.value
    .filter((e) => e.kind === 'introduced' && e.from === id)
    .map((e) => nameOf(e.to))
    .filter(Boolean);
}

const tooltip = computed(() => {
  if (!hover.value) return null;
  const node = nodeById.value.get(hover.value.id);
  if (!node) return null;

  const links = degree.value.get(node.id) ?? 0;
  return {
    x: hover.value.x,
    y: hover.value.y,
    title: nameOf(node.id) || (node.type === 'source' ? 'Source' : 'Connection (vault locked)'),
    kind: node.type === 'source' ? 'Source' : 'Connection',
    via: node.type === 'connection' ? sourcesOf(node.id) : [],
    led: allEdges.value.filter((e) => e.kind === 'introducer' && e.from === node.id).map((e) => nameOf(e.to)).filter(Boolean),
    alsoIn: node.type === 'connection' ? allEdges.value.filter((e) => e.kind === 'member' && e.from === node.id).map((e) => nameOf(e.to)).filter(Boolean) : [],
    links,
    grouped: clusters.value.leavesOf.get(node.id)?.length ?? 0,
    picture: node.type === 'connection' ? pictureOf(node.id) : null,
    sourceIcon: node.type === 'source' ? iconOf(node.id) : null,
    colorKey: colorKeyOf(node),
  };
});

// ---- images ----------------------------------------------------------------------------------------------

const images = new Map<string, HTMLImageElement | 'failed'>();

function imageFor(url: string): HTMLImageElement | null {
  const cached = images.get(url);
  if (cached === 'failed') return null;
  if (cached) return cached.complete && cached.naturalWidth > 0 ? cached : null;

  const img = new Image();
  img.referrerPolicy = 'no-referrer';
  img.onload = () => scheduleDraw();
  img.onerror = () => images.set(url, 'failed');
  img.src = url;
  images.set(url, img);

  return null;
}

// ---- drawing ---------------------------------------------------------------------------------------------

/** Screen radius of a node: grows with zoom, but slower than the layout does. */
function radiusOf(node: GraphNode): number {
  const base = node.type === 'source' ? 9 : 7;
  const boost = node.id === focusId.value ? 1.35 : 1;
  return Math.max(3, base * Math.pow(view.scale, 0.75) * boost);
}

function scheduleDraw(): void {
  if (drawQueued) return;
  drawQueued = true;
  requestAnimationFrame(() => { drawQueued = false; draw(); });
}

function draw(): void {
  frame.value++;
  const el = canvas.value;
  const ctx = el?.getContext('2d');
  if (!el || !ctx) return;

  const dpr = window.devicePixelRatio || 1;
  if (el.width !== Math.round(size.width * dpr) || el.height !== Math.round(size.height * dpr)) {
    el.width = Math.round(size.width * dpr);
    el.height = Math.round(size.height * dpr);
  }
  ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
  ctx.clearRect(0, 0, size.width, size.height);

  const dark = resolvedTheme.value === 'dark';
  const screen = (id: string): Point | null => {
    const p = posOf(id);
    return p ? worldToScreen(view, p) : null;
  };
  const inView = (p: Point, r: number) => p.x > -r && p.y > -r && p.x < size.width + r && p.y < size.height + r;

  ctx.lineCap = 'round';
  // A connection that lists a source in an introducer field points at it; that arrow replaces the source's own.
  const { arrows, lines } = arrowsFor(edgesPending.value ? [] : active.value.edges);

  lines.forEach((e) => {
    const a = screen(e.from); const b = screen(e.to);
    if (!a || !b) return;
    const visible = Math.min(leafVisibility(e.from), leafVisibility(e.to));
    if (visible < 0.02) return;
    ctx.globalAlpha = visible;
    const highlighted = hover.value && (e.from === hover.value.id || e.to === hover.value.id);
    ctx.beginPath();
    ctx.moveTo(a.x, a.y);
    ctx.lineTo(b.x, b.y);
    ctx.strokeStyle = highlighted ? (dark ? 'rgba(220,220,215,0.85)' : 'rgba(60,60,58,0.8)') : e.kind === 'introducer' || e.kind === 'introduced' ? introducerLinkColor(e.kind === 'introduced' ? e.to : e.from, dark) : 'rgba(137,135,129,0.45)';
    ctx.lineWidth = highlighted ? 2 : Math.max(0.75, Math.min(2, view.scale * 0.6));
    ctx.stroke();
    ctx.globalAlpha = 1;
  });

  // Arrowheads, one per link that has a direction, just short of the node they point at, all in the one introducer
  // strength (a connection's sources list counts as much as an introducer field):
  //  - introducer fields: from the connection that led to meeting or discovering, to the connection or source;
  //  - a source always introduces: from it to each connection met through it (unless that connection introduced the source).
  // Links to sources a connection is merely part of ('member') stay plain lines.
  const targetOf = new Map(active.value.nodes.map((n) => [n.id, n]));
  arrows.forEach((arrow) => {
    const a = screen(arrow.from); const b = screen(arrow.to); const target = targetOf.get(arrow.to);
    if (!a || !b || !target) return;
    const visible = Math.min(leafVisibility(arrow.from), leafVisibility(arrow.to));
    if (visible < 0.02) return;
    ctx.globalAlpha = visible;
    const angle = Math.atan2(b.y - a.y, b.x - a.x);
    const len = Math.max(7, Math.min(14, 7 * Math.pow(view.scale, 0.5)));
    const gap = radiusOf(target) + (trail.value.includes(target.id) ? 4 : 2);
    const tipX = b.x - Math.cos(angle) * gap; const tipY = b.y - Math.sin(angle) * gap;
    ctx.beginPath();
    ctx.moveTo(tipX, tipY);
    ctx.lineTo(tipX - len * Math.cos(angle - Math.PI / 7), tipY - len * Math.sin(angle - Math.PI / 7));
    ctx.lineTo(tipX - len * Math.cos(angle + Math.PI / 7), tipY - len * Math.sin(angle + Math.PI / 7));
    ctx.closePath();
    ctx.fillStyle = introducerLinkColor(arrow.from, dark);
    ctx.fill();
    ctx.globalAlpha = 1;
  });

  // The bubbles the folded-in leaves leave behind: one per hub, in its colour, sized by how many it holds.
  const folded = collapseAmount(view.scale);
  if (folded > 0.02) {
    clusters.value.leavesOf.forEach((leaves, hubId) => {
      const hub = targetOf.get(hubId);
      const p = screen(hubId);
      if (!hub || !p) return;
      const r = bubbleRadius(radiusOf(hub), leaves.length, view.scale);
      if (!inView(p, r + 20)) return;

      ctx.globalAlpha = folded * (dimmed(hubId) ? 0.2 : 1);
      ctx.beginPath();
      ctx.arc(p.x, p.y, r, 0, Math.PI * 2);
      ctx.fillStyle = colorOf(hub);
      ctx.globalAlpha *= 0.28;
      ctx.fill();
      ctx.globalAlpha = folded * (dimmed(hubId) ? 0.2 : 1) * 0.9;
      ctx.lineWidth = 1.5;
      ctx.strokeStyle = colorOf(hub);
      ctx.stroke();

      // The count shows at every zoom a bubble does, however small the bubble is.
      ctx.globalAlpha = folded * (dimmed(hubId) ? 0.2 : 1);
      ctx.font = '600 11px system-ui, sans-serif';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'top';
      ctx.lineWidth = 3;
      ctx.strokeStyle = dark ? 'rgba(30,30,29,0.9)' : 'rgba(252,252,251,0.9)';
      ctx.strokeText(`+${leaves.length}`, p.x, p.y + r + 2);
      ctx.fillStyle = dark ? '#ecebe8' : '#2b2a28';
      ctx.fillText(`+${leaves.length}`, p.x, p.y + r + 2);
      ctx.globalAlpha = 1;
    });
  }

  const showLabels = view.scale >= LABEL_SCALE;
  const showPictures = showLabels;
  const ring = dark ? '#1e1e1d' : '#fcfcfb';
  ctx.textAlign = 'center';
  ctx.textBaseline = 'top';
  ctx.font = '12px system-ui, sans-serif';

  active.value.nodes.forEach((node) => {
    const p = screen(node.id);
    if (!p) return;
    const r = radiusOf(node);
    if (!inView(p, r + 40)) return;
    const shown = leafVisibility(node.id);
    if (shown < 0.02) return;

    ctx.globalAlpha = (dimmed(node.id) ? 0.2 : 1) * alphaOf(node.id) * shown;
    const archived = isArchived(node);
    const picture = showPictures && node.type === 'connection' ? pictureOf(node.id) : null;
    const img = picture ? imageFor(picture) : null;

    // A source with an icon is an HTML badge laid over the canvas; drawing its circle too would peek out round the edge.
    const hasBadge = node.type === 'source' && !!iconOf(node.id);

    if (!hasBadge) {
      ctx.beginPath();
      ctx.arc(p.x, p.y, r, 0, Math.PI * 2);
      ctx.fillStyle = colorOf(node);
      ctx.fill();
    }

    if (img) {
      ctx.save();
      ctx.beginPath();
      ctx.arc(p.x, p.y, r, 0, Math.PI * 2);
      ctx.clip();
      ctx.drawImage(img, p.x - r, p.y - r, r * 2, r * 2);
      ctx.restore();
    } else if (showPictures && node.type === 'connection' && nameOf(node.id)) {
      ctx.fillStyle = '#fff';
      ctx.textBaseline = 'middle';
      ctx.font = `600 ${Math.round(r)}px system-ui, sans-serif`;
      ctx.fillText(initialOf(node.id), p.x, p.y + 1);
      ctx.font = '12px system-ui, sans-serif';
      ctx.textBaseline = 'top';
    }

    if (archived && !hasBadge) {
      const alpha = ctx.globalAlpha;
      ctx.globalAlpha = alpha * ARCHIVED_TINT;
      ctx.beginPath();
      ctx.arc(p.x, p.y, r, 0, Math.PI * 2);
      ctx.fillStyle = ring;
      ctx.fill();
      ctx.globalAlpha = alpha;
    }

    if (!hasBadge) {
      ctx.beginPath();
      ctx.arc(p.x, p.y, r, 0, Math.PI * 2);
      ctx.lineWidth = trail.value.includes(node.id) || node.id === hover.value?.id ? 3 : 1.5;
      ctx.strokeStyle = trail.value.includes(node.id) ? (dark ? '#fff' : '#222') : ring;
      ctx.stroke();
    }

    if (matches.value.has(node.id)) {
      ctx.beginPath();
      ctx.arc(p.x, p.y, r + 5, 0, Math.PI * 2);
      ctx.lineWidth = 3;
      ctx.strokeStyle = dark ? '#ffd24a' : '#e08a00';
      ctx.stroke();
    }

    const label = nameOf(node.id);
    if (label && (showLabels || trail.value.includes(node.id) || matches.value.has(node.id))) {
      ctx.lineWidth = 3;
      ctx.strokeStyle = dark ? 'rgba(30,30,29,0.9)' : 'rgba(252,252,251,0.9)';
      ctx.strokeText(label, p.x, p.y + r + 4);
      ctx.fillStyle = archived ? (dark ? '#8d8c88' : '#8a8884') : (dark ? '#ecebe8' : '#2b2a28');
      ctx.fillText(label, p.x, p.y + r + 4);
    }
    ctx.globalAlpha = 1;
  });
}

// ---- view control ----------------------------------------------------------------------------------------

const reducedMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;

function setView(next: View, animate = true): void {
  cancelAnimationFrame(animationFrame);
  if (!animate || reducedMotion()) {
    view = next;
    scheduleDraw();
    return;
  }

  const from = view; const start = performance.now(); const duration = 250;
  const step = (now: number) => {
    const t = Math.min(1, (now - start) / duration);
    const e = 1 - Math.pow(1 - t, 3);
    view = { scale: from.scale + (next.scale - from.scale) * e, tx: from.tx + (next.tx - from.tx) * e, ty: from.ty + (next.ty - from.ty) * e };
    draw();
    if (t < 1) animationFrame = requestAnimationFrame(step);
  };
  animationFrame = requestAnimationFrame(step);
}

// ---- node animation --------------------------------------------------------------------------------------

/** How long nodes take to glide from the old layout to the new one (focusing, clearing, new edges arriving). */
const NODE_ANIM_MS = 450;
/** The layout on screen: the one the nodes are animating to (or resting in). */
let shownPositions = new Map<string, Point>();
/** Where each node was when the current animation began; empty once it has finished. */
let animFrom = new Map<string, Point>();
/** Nodes that were not on screen before this layout: they fade in from a neighbour. */
const entering = new Set<string>();
let animStart = 0;
let nodeAnimation = 0;

const rawProgress = () => (animStart === 0 ? 1 : Math.min(1, (performance.now() - animStart) / NODE_ANIM_MS));
const eased = () => 1 - Math.pow(1 - rawProgress(), 3);

/** Where a node is drawn right now: part of the way from its old spot to its new one while animating. */
function posOf(id: string): Point | undefined {
  const to = shownPositions.get(id);
  const from = animFrom.get(id);
  if (!to || !from) return to;

  const e = eased();

  return { x: from.x + (to.x - from.x) * e, y: from.y + (to.y - from.y) * e };
}

const alphaOf = (id: string): number => (entering.has(id) ? eased() : 1);

function stopNodeAnimation(): void {
  cancelAnimationFrame(nodeAnimation);
  animFrom = new Map();
  entering.clear();
  animStart = 0;
}

function runNodeAnimation(): void {
  cancelAnimationFrame(nodeAnimation);
  const step = () => {
    if (rawProgress() >= 1) {
      stopNodeAnimation();
      draw();
      return;
    }
    draw();
    nodeAnimation = requestAnimationFrame(step);
  };
  nodeAnimation = requestAnimationFrame(step);
}

// A new layout (a node focused, the focus cleared, edges arriving) glides there from wherever the nodes are now,
// including part-way through an earlier glide. The first layout just appears.
watch(positions, (next) => {
  const visible = new Map<string, Point>();
  for (const id of shownPositions.keys()) {
    const p = posOf(id);
    if (p) visible.set(id, p);
  }

  shownPositions = next;
  animFrom = new Map();
  entering.clear();
  if (visible.size === 0 || reducedMotion()) {
    animStart = 0;
    scheduleDraw();
    return;
  }

  const transition = layoutTransition(visible, next, active.value.edges);
  animFrom = transition.from;
  transition.entering.forEach((id) => entering.add(id));

  animStart = performance.now();
  runNodeAnimation();
}, { immediate: true });

function fitView(animate = true): void {
  setView(fitTo([...positions.value.values()], size), animate);
}

function zoomBy(factor: number, around: Point = { x: size.width / 2, y: size.height / 2 }): void {
  userMoved = true;
  cancelAnimationFrame(animationFrame);
  view = zoomAt(view, around, factor);
  scheduleDraw();
}

function focusOn(id: string, animate = true): void {
  if (focusId.value === id) return;
  if (!trail.value.length) savedView = view;
  // Clicking a node already in the trail steps back to it; any other node extends the trail.
  const at = trail.value.indexOf(id);
  trail.value = at >= 0 ? trail.value.slice(0, at + 1) : [...trail.value, id];
  hover.value = null;
  fitView(animate);
}

function clearFocus(): void {
  if (!trail.value.length) return;
  trail.value = [];
  hover.value = null;
  if (savedView) setView(savedView, true); else fitView(true);
  savedView = null;
}

// ---- pointer interaction ---------------------------------------------------------------------------------

const pointers = new Map<number, Point>();
let dragFrom: Point | null = null;
let dragMoved = 0;
let pinchDistance = 0;

const local = (e: PointerEvent | WheelEvent): Point => {
  const rect = canvas.value!.getBoundingClientRect();
  return { x: e.clientX - rect.left, y: e.clientY - rect.top };
};

function hitTest(p: Point): GraphNode | null {
  const nodes = active.value.nodes;
  for (let i = nodes.length - 1; i >= 0; i--) {
    if (leafVisibility(nodes[i].id) < 0.5) continue;
    const at = posOf(nodes[i].id);
    if (!at) continue;
    const s = worldToScreen(view, at);
    // A hub whose leaves are folded in is as big as its bubble.
    const held = clusters.value.leavesOf.get(nodes[i].id)?.length ?? 0;
    const r = (held && collapseAmount(view.scale) > 0.5 ? bubbleRadius(radiusOf(nodes[i]), held, view.scale) : radiusOf(nodes[i])) + 3;
    if ((s.x - p.x) ** 2 + (s.y - p.y) ** 2 <= r * r) return nodes[i];
  }
  return null;
}

function onPointerDown(e: PointerEvent): void {
  canvas.value?.setPointerCapture(e.pointerId);
  pointers.set(e.pointerId, local(e));
  dragFrom = local(e);
  dragMoved = 0;
  if (pointers.size === 2) {
    const [a, b] = [...pointers.values()];
    pinchDistance = Math.hypot(a.x - b.x, a.y - b.y);
  }
}

function onPointerMove(e: PointerEvent): void {
  const p = local(e);

  if (pointers.has(e.pointerId)) {
    pointers.set(e.pointerId, p);

    if (pointers.size === 2) {
      const [a, b] = [...pointers.values()];
      const distance = Math.hypot(a.x - b.x, a.y - b.y);
      if (pinchDistance > 0) zoomBy(distance / pinchDistance, { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 });
      pinchDistance = distance;
      dragMoved = 99;
      return;
    }

    if (dragFrom) {
      const dx = p.x - dragFrom.x; const dy = p.y - dragFrom.y;
      dragMoved += Math.abs(dx) + Math.abs(dy);
      if (dragMoved > 4) {
        userMoved = true;
        cancelAnimationFrame(animationFrame);
        view = { ...view, tx: view.tx + dx, ty: view.ty + dy };
        dragFrom = p;
        hover.value = null;
        scheduleDraw();
      }
      return;
    }
  }

  const hit = hitTest(p);
  const next = hit ? { id: hit.id, x: p.x, y: p.y } : null;
  if (next?.id !== hover.value?.id || next) {
    hover.value = next;
    scheduleDraw();
  }
}

function onPointerUp(e: PointerEvent): void {
  const wasClick = pointers.size === 1 && dragMoved <= 4;
  pointers.delete(e.pointerId);
  pinchDistance = 0;
  dragFrom = pointers.size === 1 ? [...pointers.values()][0] : null;

  if (!wasClick) return;
  const hit = hitTest(local(e));
  if (hit) focusOn(hit.id);
}

function onLeave(): void {
  if (pointers.size > 0) return;
  hover.value = null;
  scheduleDraw();
}

function onWheel(e: WheelEvent): void {
  zoomBy(Math.exp(-e.deltaY * (e.ctrlKey ? 0.01 : 0.0015)), local(e));
}

function onKey(e: KeyboardEvent): void {
  if (e.target instanceof HTMLInputElement) return; // typing in the search box
  if (e.key === 'Escape') clearFocus();
  else if (e.key === '+' || e.key === '=') zoomBy(1.4);
  else if (e.key === '-') zoomBy(1 / 1.4);
  else if (e.key === '0') fitView();
  else return;
  e.preventDefault();
}

// ---- data ------------------------------------------------------------------------------------------------

/** The loaded graph's `version` (see the prop); a different one means the page's data changed and it is fetched again. */
let loadedVersion: string | null = null;

/** How many edge builds are running; the decrypting notice shows while any is. */
const edgeBuilds = ref(0);
const decrypting = computed(() => vaultUnlocked.value && (!props.ready || edgeBuilds.value > 0));
/**
 * True once the decrypted edges (relationships, introducers, memberships) have been built since the last unlock. Until then
 * the only links known are the ones the server could draw, so showing them would be a partial picture that changes
 * under the owner; the map shows just the nodes, then the links and the layout together. A later rebuild (after an edit)
 * keeps the links it has instead of blinking them away.
 */
const edgesReady = ref(false);
const edgesPending = computed(() => vaultUnlocked.value && loaded.value && !edgesReady.value);

/**
 * Connections whose only link is to one source are folded into that source's bubble when zoomed out (see clusters.ts).
 * Only once every link is known (the relationship edges are decrypted: until then a connection that looks like a leaf
 * might have other links) and not while a node is focused, which shows its own neighbourhood in full.
 */
const noClusters: Clusters = { leavesOf: new Map(), hubOf: new Map() };
const clusters = computed<Clusters>(() => {
  if (!loaded.value || !vaultUnlocked.value || edgeBuilds.value > 0 || trail.value.length > 0) return noClusters;

  return findClusters(allNodes.value, allEdges.value);
});

/** How much of a node is shown (0 to 1): a folded-in leaf fades out as the zoom drops, unless the search matches it. */
function leafVisibility(id: string): number {
  if (!clusters.value.hubOf.has(id) || matches.value.has(id)) return 1;

  return 1 - collapseAmount(view.scale);
}

async function buildEdges(): Promise<void> {
  // Also called once the graph has loaded, which can be before the vault is unlocked: nothing can be decrypted then.
  if (!data.value || !vaultUnlocked.value) return;
  edgeBuilds.value++;
  try {
    const edges = [
      ...(await buildRelationshipEdges(data.value.field_values, getRecordKey)),
      ...(await buildIntroducerEdges(data.value.field_values, getRecordKey)),
      ...(await buildMembershipEdges(data.value.field_values, getRecordKey)),
    ];
    if (!vaultUnlocked.value) return;
    relationshipEdges.value = edges;
    edgesReady.value = true;
  } finally {
    edgeBuilds.value--;
  }
}

async function load(): Promise<void> {
  const version = props.version;
  try {
    const { data: response } = await axios.get<GraphResponse>('/dashboard/connections/graph');
    const first = data.value === null;
    data.value = response;
    serverEdges.value = response.edges;
    loadedVersion = version;
    loaded.value = true;
    loadFailed.value = false;
    // A reload keeps the view and the focus the owner had; only the first load fits everything.
    if (first) fitView(false);
    void buildEdges();
  } catch (error) {
    console.error(error);
    loadFailed.value = true;
  }
}

onVaultLockChange({
  unlocked: vaultUnlocked,
  run: () => void buildEdges(),
  cleanup: () => { search.value = ''; relationshipEdges.value = []; edgesReady.value = false; clearFocus(); },
});

// Back on the tab: its size may have changed while it was hidden, and so may the data behind it.
watch(() => props.shown, async (shown) => {
  if (!shown) return;
  await nextTick();
  measure();
  if (loadedVersion !== null && props.version !== loadedVersion) void load();
});

// New edges change the layout; refit unless the owner has already moved the view.
// In focus mode the ring changes too, so refit then as well.
watch(allEdges, () => { if (!userMoved && loaded.value) fitView(false); else scheduleDraw(); });
watch([() => props.names, () => props.sources, () => props.categories, resolvedTheme, hover, matches, clusters, edgesPending], () => scheduleDraw());
// A different map shape stretches the layout differently: refit, unless the owner has already moved the view.
watch(aspect, () => { if (!userMoved && loaded.value) fitView(false); });

let resizeObserver: ResizeObserver | null = null;

function measure(): void {
  const rect = container.value?.getBoundingClientRect();
  if (!rect) return;
  size = { width: Math.max(200, rect.width), height: Math.max(200, rect.height) };
  // Rounded, so dragging the window edge does not re-stretch the layout (and refit nothing) on every pixel.
  aspect.value = Math.round((size.width / size.height) * 10) / 10;
  scheduleDraw();
}

onMounted(async () => {
  measure();
  resizeObserver = new ResizeObserver(measure);
  if (container.value) resizeObserver.observe(container.value);

  await load();
});

onUnmounted(() => {
  resizeObserver?.disconnect();
  cancelAnimationFrame(animationFrame);
  cancelAnimationFrame(nodeAnimation);
});

const focusIsSource = computed(() => !!focusId.value && nodeById.value.get(focusId.value)?.type === 'source');
const trailName = (id: string) => nameOf(id) || (nodeById.value.get(id)?.type === 'source' ? 'Source' : 'Connection');
const focusDegree = computed(() => (focusId.value ? active.value.edges.filter((e) => e.from === focusId.value || e.to === focusId.value).length : 0));
</script>

<template>
  <p v-if="loadFailed" class="text-danger mb-0 small">Failed to load the connections map.</p>
  <div v-else ref="container" class="wtf-map" tabindex="0" @keydown="onKey">
    <canvas
      ref="canvas"
      class="wtf-map-canvas"
      :class="{ 'is-pointer': !!hover }"
      role="img"
      aria-label="Map of your connections. Scroll to zoom, drag to pan, click a connection to focus it."
      @pointerdown="onPointerDown"
      @pointermove="onPointerMove"
      @pointerup="onPointerUp"
      @pointercancel="onPointerUp"
      @pointerleave="onLeave"
      @wheel.prevent="onWheel"
    ></canvas>

    <div
      v-for="badge in badges"
      :key="badge.id"
      class="wtf-map-badge"
      :class="{ 'is-focus': trail.includes(badge.id), 'is-hover': badge.id === hover?.id, 'is-match': badge.match, 'is-dim': badge.dim }"
      :style="{ left: `${badge.x}px`, top: `${badge.y}px`, width: `${badge.diameter}px`, height: `${badge.diameter}px`, fontSize: `${badge.diameter * 0.62}px`, opacity: badge.dim ? undefined : badge.alpha }"
    >
      <SourceBadge :icon-key="badge.icon" :color-key="badge.color_key" size="100%" />
    </div>

    <div
      v-for="badge in ruleBadges"
      :key="badge.key"
      class="wtf-map-rule-icon"
      :style="{ left: `${badge.x}px`, top: `${badge.y}px`, width: `${badge.diameter}px`, height: `${badge.diameter}px`, fontSize: `${badge.diameter * 0.7}px`, opacity: badge.opacity, color: badge.color }"
    >
      <RuleIcon :icon-key="badge.icon" />
    </div>

    <div v-if="focusId" class="wtf-map-focus card shadow-sm">
      <div class="card-body py-2 px-3 d-flex align-items-center gap-3">
        <div class="min-w-0">
          <nav v-if="trail.length > 1" aria-label="Focus trail" class="small mb-1">
            <ol class="breadcrumb mb-0">
              <li v-for="(id, i) in trail" :key="id" class="breadcrumb-item" :class="{ active: i === trail.length - 1 }" :aria-current="i === trail.length - 1 ? 'page' : undefined">
                <span v-if="i === trail.length - 1">{{ trailName(id) }}</span>
                <button v-else type="button" class="btn btn-link btn-sm p-0 align-baseline" @click="focusOn(id)">{{ trailName(id) }}</button>
              </li>
            </ol>
          </nav>
          <div class="small text-muted">Focused on</div>
          <div class="fw-semibold text-truncate">{{ focusName || (focusIsSource ? 'Source (vault locked)' : 'Connection (vault locked)') }}</div>
          <div class="small text-muted">{{ focusDegree }} direct {{ focusDegree === 1 ? 'link' : 'links' }}</div>
        </div>
        <div class="d-flex gap-2">
          <button type="button" class="btn btn-sm btn-outline-secondary" @click="focusId && emit('open', focusId, focusIsSource)">Open</button>
          <button type="button" class="btn btn-sm btn-outline-secondary" @click="clearFocus">
            <AppIcon :icon="XIcon" /> Clear focus
          </button>
        </div>
      </div>
    </div>

    <div class="wtf-map-search input-group input-group-sm shadow-sm" role="search">
      <input v-model="search" type="search" class="form-control" placeholder="Search connections and sources" aria-label="Search the map" @keydown.esc.stop="clearSearch">
      <span v-if="query" class="input-group-text">{{ matches.size }} {{ matches.size === 1 ? 'match' : 'matches' }}</span>
      <button v-if="search" type="button" class="btn btn-secondary" aria-label="Clear search" title="Clear search" @click="clearSearch"><AppIcon :icon="XIcon" /></button>
    </div>

    <div class="wtf-map-zoom btn-group-vertical shadow-sm" role="group" aria-label="Zoom controls">
      <button type="button" class="btn btn-sm btn-secondary" aria-label="Zoom in" title="Zoom in (+)" @click="zoomBy(1.4)"><AppIcon :icon="PlusIcon" /></button>
      <button type="button" class="btn btn-sm btn-secondary" aria-label="Zoom out" title="Zoom out (-)" @click="zoomBy(1 / 1.4)"><AppIcon :icon="MinusIcon" /></button>
      <button type="button" class="btn btn-sm btn-secondary" aria-label="Fit to screen" title="Fit (0)" @click="fitView()"><AppIcon :icon="ScanIcon" /></button>
    </div>

    <div v-if="tooltip" class="wtf-map-tooltip card shadow-sm" :style="{ left: `${tooltip.x + 14}px`, top: `${tooltip.y + 14}px` }" role="tooltip">
      <div class="card-body py-2 px-3 d-flex gap-2 align-items-start">
        <img v-if="tooltip.picture" :src="tooltip.picture" alt="" class="wtf-map-tooltip-avatar" referrerpolicy="no-referrer">
        <SourceBadge v-else-if="tooltip.sourceIcon" :icon-key="tooltip.sourceIcon" :color-key="tooltip.colorKey" size="2.5rem" />
        <div>
          <div class="fw-semibold">{{ tooltip.title }}</div>
          <div class="small text-muted">{{ tooltip.kind }} · {{ tooltip.links }} {{ tooltip.links === 1 ? 'link' : 'links' }}</div>
          <div v-if="tooltip.grouped" class="small">{{ tooltip.grouped }} connections that only link here fold into this when zoomed out</div>
          <div v-if="tooltip.via.length" class="small">Met via {{ tooltip.via.join(', ') }}</div>
          <div v-if="tooltip.led.length" class="small">Led to {{ tooltip.led.join(', ') }}</div>
          <div v-if="tooltip.alsoIn.length" class="small">Also part of {{ tooltip.alsoIn.join(', ') }}</div>
          <div class="small text-muted">Click to focus</div>
        </div>
      </div>
    </div>

    <div v-if="decrypting" class="wtf-map-busy badge text-bg-secondary shadow-sm d-flex align-items-center gap-2" role="status">
      <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>Decrypting your connections…
    </div>

    <p v-if="loaded && !vaultUnlocked" class="wtf-map-hint small text-muted mb-0">
      Vault locked: names and relationship links appear after you unlock it.
    </p>
  </div>
</template>

<style scoped>
.wtf-map { position: relative; height: 70vh; min-height: 360px; overflow: hidden; border-radius: var(--bs-border-radius); outline-offset: 2px; }
.wtf-map-canvas { display: block; width: 100%; height: 100%; touch-action: none; cursor: grab; }
.wtf-map-canvas.is-pointer { cursor: pointer; }
.wtf-map-zoom { position: absolute; right: 0.75rem; top: 0.75rem; }
.wtf-map-focus { position: absolute; left: 0.75rem; top: 0.75rem; max-width: calc(100% - 5rem); }
.wtf-map-badge { display: flex; position: absolute; transform: translate(-50%, -50%); pointer-events: none; border-radius: 50%; box-shadow: 0 0 0 1.5px var(--bs-body-bg); }
.wtf-map-search { position: absolute; right: 3.5rem; top: 0.75rem; width: min(22rem, calc(100% - 20rem)); min-width: 12rem; }
.wtf-map-rule-icon { display: flex; align-items: center; justify-content: center; position: absolute; transform: translate(-50%, -50%); pointer-events: none; border-radius: 50%; background: var(--bs-body-bg); color: var(--bs-secondary-color); box-shadow: 0 0 0 1px var(--bs-border-color); }
.wtf-map-badge.is-dim { opacity: 0.2; }
.wtf-map-badge.is-match { box-shadow: 0 0 0 3px #e08a00; }
.wtf-map-badge.is-focus, .wtf-map-badge.is-hover { box-shadow: 0 0 0 3px var(--bs-emphasis-color); }
.wtf-map-tooltip { position: absolute; pointer-events: none; max-width: 18rem; z-index: 2; }
.wtf-map-tooltip-avatar { width: 2.5rem; height: 2.5rem; border-radius: 50%; object-fit: cover; flex-shrink: 0; }
.wtf-map-busy { position: absolute; left: 50%; bottom: 0.75rem; transform: translateX(-50%); z-index: 3; pointer-events: none; font-size: 0.875rem; font-weight: normal; padding: 0.5rem 0.9rem; }
.wtf-map-hint { position: absolute; left: 0.75rem; bottom: 0.5rem; }
.min-w-0 { min-width: 0; }
</style>
