/**
 * Where the rule icons sit around a connection's circle on the map.
 *
 * The first icon is at the lower right (45 degrees clockwise from the +x axis, on a screen where y points down). Up
 * to three icons are 120 degrees apart; with more, the circle is divided equally. So the layout only ever gains
 * icons, it never rearranges the first ones: one icon stays put when a second joins at 165 degrees.
 */
export const RING_START_DEGREES = 45;

/** Angles in radians, clockwise on screen from +x, for `count` icons. */
export function ringAngles(count: number): number[] {
  if (count <= 0) return [];

  const step = count <= 3 ? 120 : 360 / count;

  return Array.from({ length: count }, (_, i) => ((RING_START_DEGREES + i * step) * Math.PI) / 180);
}

/** The point on the circle of radius `r` around (cx, cy) for an angle from ringAngles. */
export function ringPoint(cx: number, cy: number, r: number, angle: number): { x: number; y: number } {
  return { x: cx + Math.cos(angle) * r, y: cy + Math.sin(angle) * r };
}
