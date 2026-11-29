import { describe, expect, it } from 'vitest';
import { ringAngles, ringPoint } from '../iconRing';

const degrees = (count: number) => ringAngles(count).map((a) => Math.round((a * 180) / Math.PI));

describe('ringAngles', () => {
  it('starts at the lower right and is 120 degrees apart up to three icons', () => {
    expect(degrees(0)).toEqual([]);
    expect(degrees(1)).toEqual([45]);
    expect(degrees(2)).toEqual([45, 165]);
    expect(degrees(3)).toEqual([45, 165, 285]);
  });

  it('divides the circle equally from four icons on', () => {
    expect(degrees(4)).toEqual([45, 135, 225, 315]);
    expect(degrees(6)).toEqual([45, 105, 165, 225, 285, 345]);
  });

  it('puts the first icon at the lower right of the circle', () => {
    const p = ringPoint(10, 10, 10, ringAngles(1)[0]);
    expect(p.x).toBeGreaterThan(10);
    expect(p.y).toBeGreaterThan(10);
    expect(p.x - 10).toBeCloseTo(p.y - 10);
  });
});
