import { describe, expect, it } from 'vitest';
import { brandIconOptions, brandIconPath } from '../brandIcons';
import { sourceLook } from '../sourceLook';

const categories = [{ id: 'c1', icon: 'brand:discord', color_key: 'jade' }, { id: 'c2', icon: null, color_key: null }];

describe('sourceLook', () => {
  it('inherits both icon and color from the category', () => {
    expect(sourceLook({ category_id: 'c1' }, categories)).toEqual({ icon: 'brand:discord', color_key: 'jade' });
  });

  it('lets a source override the icon and the color independently', () => {
    expect(sourceLook({ category_id: 'c1', icon: 'flag:de' }, categories)).toEqual({ icon: 'flag:de', color_key: 'jade' });
    expect(sourceLook({ category_id: 'c1', color_key: 'blue' }, categories)).toEqual({ icon: 'brand:discord', color_key: 'blue' });
  });

  it('has no icon without one on either level, or without a category', () => {
    expect(sourceLook({ category_id: 'c2' }, categories)).toEqual({ icon: null, color_key: null });
    expect(sourceLook({ category_id: null, color_key: 'rose' }, categories)).toEqual({ icon: null, color_key: 'rose' });
  });
});

describe('brandIcons', () => {
  it('offers the brands with drawable paths, searchable by their old or other names', () => {
    const keys = brandIconOptions.map((o) => o.key);
    ['brand:discord', 'brand:github', 'brand:telegram', 'brand:vrchat', 'brand:twitch', 'brand:twitter', 'brand:deviantart'].forEach((k) => expect(keys).toContain(k));
    expect(brandIconOptions.find((o) => o.key === 'brand:twitter')?.label).toBe('Twitter');
    // The briefly offered X key still draws, but is no longer offered.
    expect(keys).not.toContain('brand:x');
    expect(brandIconPath('brand:x')).toMatch(/^[Mm]/);
    brandIconOptions.forEach((o) => expect(brandIconPath(o.key)).toMatch(/^[Mm]/));
    expect(brandIconPath('brand:nope')).toBeNull();
    expect(brandIconPath('flag:de')).toBeNull();
  });
});
