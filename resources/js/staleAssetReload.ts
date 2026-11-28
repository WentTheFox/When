/** sessionStorage key holding the time (ms) of the last automatic reload. */
export const RELOAD_STAMP_KEY = 'when:stale-asset-reload';

export interface StaleAssetReloadOptions {
  /** Where Vite's `vite:preloadError` event is dispatched (the window). */
  target?: Pick<Window, 'addEventListener'>;
  storage?: Pick<Storage, 'getItem' | 'setItem'>;
  reload?: () => void;
  now?: () => number;
  /** No second automatic reload within this window, so assets that are really gone can't cause a reload loop. */
  minIntervalMs?: number;
}

/**
 * A deploy replaces the hashed asset files, so a tab that was open across it asks for chunks that no longer
 * exist. Vite reports that as `vite:preloadError`; reloading fetches the page of the new build, whose assets
 * match. At most one automatic reload per `minIntervalMs`, after that the error is left to surface normally.
 */
export function installStaleAssetReload(options: StaleAssetReloadOptions = {}): void {
  const {
    target = window,
    storage = sessionStorage,
    reload = () => window.location.reload(),
    now = Date.now,
    minIntervalMs = 30_000,
  } = options;

  target.addEventListener('vite:preloadError', (event) => {
    const last = Number(storage.getItem(RELOAD_STAMP_KEY));
    if (Number.isFinite(last) && last > 0 && now() - last < minIntervalMs) return;

    // The error would otherwise be thrown into the page; the reload replaces it.
    event.preventDefault();
    storage.setItem(RELOAD_STAMP_KEY, String(now()));
    reload();
  });
}
