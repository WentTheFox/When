import { describe, expect, it } from 'vitest';
import { installStaleAssetReload, RELOAD_STAMP_KEY } from '../staleAssetReload';

function setup(startMs = 1_000_000) {
  const target = new EventTarget();
  const data = new Map<string, string>();
  const storage = { getItem: (k: string) => data.get(k) ?? null, setItem: (k: string, v: string) => void data.set(k, v) };
  let time = startMs;
  let reloads = 0;
  installStaleAssetReload({ target, storage, reload: () => void reloads++, now: () => time, minIntervalMs: 30_000 });
  const fail = () => {
    const event = new Event('vite:preloadError', { cancelable: true });
    target.dispatchEvent(event);

    return event;
  };

  return { fail, data, reloads: () => reloads, advance: (ms: number) => void (time += ms) };
}

describe('stale asset reload', () => {
  it('reloads once when a chunk fails to load and swallows the error', () => {
    const t = setup();
    const event = t.fail();

    expect(t.reloads()).toBe(1);
    expect(event.defaultPrevented).toBe(true);
    expect(t.data.get(RELOAD_STAMP_KEY)).toBe('1000000');
  });

  it('does not reload again inside the interval, so missing assets cannot loop', () => {
    const t = setup();
    t.fail();
    t.advance(5_000);
    const event = t.fail();

    expect(t.reloads()).toBe(1);
    expect(event.defaultPrevented).toBe(false);
  });

  it('reloads again after the interval', () => {
    const t = setup();
    t.fail();
    t.advance(31_000);
    t.fail();

    expect(t.reloads()).toBe(2);
  });
});
