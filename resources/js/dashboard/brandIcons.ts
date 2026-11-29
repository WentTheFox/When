/**
 * Brand marks usable as rule/source icons, keyed `brand:<name>` like `flag:xx` country flags. Paths come from
 * Simple Icons (CC0), except VRChat's: Simple Icons only has the wide "VRChat" speech bubble, which is tiny in a square
 * badge, so that one is VRChat's own compact "VRC" favicon mark traced to a path. Only the named imports are bundled. The key lives only inside an encrypted blob
 * (an icon rule, a source's or category's icon), so the server never validates or sees it.
 */
import {
  siArtstation, siBandcamp, siBehance, siBluesky, siDeviantart, siDiscord, siFacebook, siFuraffinity, siGithub, siGitlab,
  siInstagram, siItchdotio, siKick, siKofi, siMastodon, siPatreon, siPinterest, siPixiv, siReddit, siSignal, siSnapchat,
  siSoundcloud, siSpotify, siSteam, siThreads, siTiktok, siTumblr, siTwitch, siWhatsapp, siX, siYoutube,
} from 'simple-icons';
import type { IconOption } from '../free/icon-palette';

export const BRAND_ICON_PREFIX = 'brand:';
export const BRANDS_GROUP = 'Brands';

/** The VRChat favicon's "VRC" speech bubble, traced to a 24x24 path (nearly square, unlike Simple Icons' wide wordmark) and inverted: a solid bubble with the letters cut out. */
const VRCHAT_PATH =
  'M2.72 3.15C2.33 3.3 1.82 3.76 1.52 4.23C1.42 4.39 1.25 4.59 1.17 4.66L1 4.79L1 10.8L1 16.8L1.15 16.87C1.25 16.92 1.34 17.02 1.42 17.17C1.56 17.43 2 17.84 2.27 17.96C2.62 18.11 5.98 17.99 8.7 17.72C9.86 17.6 10.57 17.56 13.28 17.44C14.15 17.41 14.98 17.35 15.12 17.32C15.37 17.27 15.38 17.27 15.66 17.42C15.82 17.5 15.97 17.61 15.99 17.66C16.02 17.71 16.24 17.97 16.48 18.24C16.73 18.52 17.14 18.98 17.41 19.28C18.42 20.41 18.64 20.63 19 20.79C19.4 20.99 19.58 20.99 19.92 20.82C20.37 20.58 21 19.97 21.12 19.64C21.15 19.57 21.17 18.96 21.17 18.26C21.17 16.84 21.17 16.83 21.5 16.62C21.93 16.33 22.32 15.99 22.54 15.69C22.67 15.51 22.83 15.35 22.89 15.32C23 15.27 23 15.27 23 10.86C23 6.46 23 6.46 22.9 6.43C22.85 6.42 22.7 6.26 22.56 6.08C22.31 5.73 22.27 5.69 21.85 5.43C21.41 5.16 21.34 5.14 20.52 5.06C20.08 5.02 19.48 4.94 19.18 4.88C18.87 4.82 18.07 4.72 17.28 4.66C15.85 4.53 15.52 4.49 15.05 4.38C14.9 4.34 14.19 4.26 13.47 4.2C11.85 4.06 11.83 4.05 11.15 3.92C10.85 3.86 10.1 3.77 9.48 3.72C8.22 3.61 7.9 3.57 6.98 3.42C6.63 3.36 6.05 3.28 5.7 3.26C5.34 3.23 4.78 3.17 4.44 3.13C3.33 3.01 3.09 3.01 2.72 3.15ZM4.7 6.52C5.1 6.29 5.58 6.76 5.65 7.45C5.69 7.85 5.78 8.23 5.95 8.67C6.02 8.85 6.09 9.13 6.11 9.28C6.15 9.63 6.28 10.15 6.43 10.49C6.49 10.65 6.55 10.93 6.58 11.19C6.66 11.92 6.84 12.21 7.09 12.03C7.23 11.92 7.3 11.7 7.36 11.18C7.39 10.95 7.47 10.65 7.55 10.44C7.63 10.24 7.74 9.86 7.79 9.6C7.84 9.33 7.95 8.91 8.04 8.67C8.12 8.43 8.22 8.03 8.26 7.79C8.3 7.54 8.37 7.27 8.41 7.19C8.62 6.73 9.31 6.79 9.47 7.28C9.54 7.45 9.53 7.49 9.42 7.87C9.36 8.09 9.29 8.35 9.27 8.44C9.25 8.52 9.17 8.77 9.09 8.97C9 9.18 8.91 9.51 8.88 9.71C8.85 9.9 8.78 10.16 8.72 10.27C8.59 10.54 8.54 10.72 8.4 11.27C8.35 11.51 8.23 11.9 8.15 12.13C8.07 12.35 7.99 12.7 7.96 12.91C7.91 13.35 7.77 13.63 7.52 13.83C7.13 14.13 6.75 14.12 6.41 13.82C6.17 13.6 6.07 13.37 5.95 12.72C5.9 12.42 5.78 12 5.7 11.78C5.61 11.57 5.52 11.25 5.5 11.07C5.47 10.89 5.38 10.54 5.29 10.28C5.2 10.02 5.07 9.58 5.01 9.29C4.96 9.01 4.85 8.66 4.79 8.51C4.72 8.36 4.64 8.09 4.62 7.91C4.59 7.74 4.54 7.52 4.5 7.43C4.38 7.13 4.48 6.64 4.7 6.52ZM10.6 7.04C10.73 6.91 10.93 6.89 11.22 6.99C11.33 7.03 11.5 7.06 11.6 7.06C11.7 7.06 11.91 7.08 12.06 7.11C12.22 7.13 12.54 7.17 12.78 7.2C13.66 7.3 13.9 7.39 14.3 7.79C14.79 8.29 14.81 8.34 14.83 9.05C14.86 9.93 14.84 10 14.51 10.35C14.35 10.51 14.14 10.69 14.05 10.73C13.63 10.95 13.65 11.35 14.12 11.87C14.22 11.99 14.32 12.17 14.37 12.32C14.41 12.46 14.49 12.63 14.57 12.71C15.03 13.24 14.92 13.84 14.37 13.91C14.03 13.96 13.87 13.87 13.74 13.56C13.69 13.43 13.59 13.25 13.53 13.17C13.47 13.09 13.38 12.92 13.32 12.79C13.27 12.65 13.19 12.49 13.15 12.42C13.1 12.36 12.97 12.11 12.85 11.86C12.6 11.34 12.42 11.16 12.11 11.11C11.86 11.08 11.69 11.14 11.63 11.31C11.61 11.37 11.59 11.92 11.59 12.54C11.59 13.64 11.59 13.66 11.48 13.78C11.36 13.92 10.98 13.98 10.75 13.9C10.48 13.79 10.49 13.93 10.49 10.48C10.48 8.73 10.48 7.28 10.48 7.23C10.49 7.19 10.54 7.1 10.6 7.04ZM12.59 8.07C11.58 7.96 11.59 7.95 11.59 9.06C11.59 9.54 11.61 9.95 11.63 9.99C11.71 10.13 11.99 10.2 12.48 10.2C13.36 10.19 13.7 9.95 13.73 9.31C13.77 8.59 13.38 8.16 12.59 8.07ZM17.2 7.6C17.49 7.55 18.2 7.62 18.72 7.75C19.26 7.88 19.26 7.88 19.54 8.17C20.26 8.88 20.29 9.77 19.59 9.77C19.3 9.77 19.14 9.64 18.97 9.28C18.89 9.11 18.8 8.91 18.77 8.85C18.64 8.58 18.2 8.41 17.74 8.45C17.37 8.48 17.17 8.62 17.01 8.98C16.89 9.22 16.89 9.22 16.89 10.7C16.89 12.3 16.9 12.34 17.16 12.68C17.4 13 18.06 13.11 18.49 12.89C18.73 12.77 18.81 12.67 18.88 12.42C19.03 11.85 19.44 11.62 19.86 11.87C20.15 12.05 20.22 12.33 20.05 12.65C19.99 12.77 19.92 12.94 19.88 13.04C19.82 13.24 19.67 13.43 19.59 13.43C19.56 13.43 19.36 13.52 19.13 13.64C18.33 14.04 17.14 14.03 16.66 13.63C16.59 13.57 16.44 13.49 16.34 13.45C16.14 13.36 16.14 13.36 15.94 12.79C15.78 12.36 15.78 12.36 15.78 10.61L15.78 8.87L15.96 8.48C16.06 8.27 16.18 8.05 16.22 8C16.31 7.9 16.96 7.63 17.2 7.6Z';

/**
 * Telegram's paper plane on its own. Simple Icons draws the whole logo, the plane cut out of a circle; this is that
 * plane's outline alone (the second sub-path of `siTelegram.path`), filled instead of cut out. It sits in the middle of a
 * 24x24 box, so its brand entry crops the viewBox to the plane.
 */
const TELEGRAM_PLANE_PATH =
  'M16.906 7.224c.1-.002.321.023.465.14a.506.506 0 0 1 .171.325c.016.093.036.306.02.472-.18 1.898-.962 6.502-1.36 8.627-.168.9-.499 1.201-.82 1.23-.696.065-1.225-.46-1.9-.902-1.056-.693-1.653-1.124-2.678-1.8-1.185-.78-.417-1.21.258-1.91.177-.184 3.247-2.977 3.307-3.23.007-.032.014-.15-.056-.212s-.174-.041-.249-.024c-.106.024-1.793 1.14-5.061 3.345-.48.33-.913.49-1.302.48-.428-.008-1.252-.241-1.865-.44-.752-.245-1.349-.374-1.297-.789.027-.216.325-.437.893-.663 3.498-1.524 5.83-2.529 6.998-3.014 3.332-1.386 4.025-1.627 4.476-1.635z';

/**
 * Simple Icons dropped the Twitter bird when the site became X (v11.0.0, CC0 data), so its path is kept here.
 * `siX` stays as a hidden entry (`x`): that key was offered briefly and may be stored in someone's icons, so it still draws.
 */
const TWITTER_BIRD_PATH =
  'M21.543 7.104c.015.211.015.423.015.636 0 6.507-4.954 14.01-14.01 14.01v-.003A13.94 13.94 0 0 1 0 19.539a9.88 9.88 0 0 0 7.287-2.041 4.93 4.93 0 0 1-4.6-3.42 4.916 4.916 0 0 0 2.223-.084A4.926 4.926 0 0 1 .96 9.167v-.062a4.887 4.887 0 0 0 2.235.616A4.928 4.928 0 0 1 1.67 3.148 13.98 13.98 0 0 0 11.82 8.292a4.929 4.929 0 0 1 8.39-4.49 9.868 9.868 0 0 0 3.128-1.196 4.941 4.941 0 0 1-2.165 2.724A9.828 9.828 0 0 0 24 4.555a10.019 10.019 0 0 1-2.457 2.549z';

const BRANDS: Record<string, { label: string; path: string; viewBox?: string; keywords?: string[]; hidden?: boolean }> = {
  discord: { label: 'Discord', path: siDiscord.path },
  telegram: { label: 'Telegram', path: TELEGRAM_PLANE_PATH, viewBox: '4.45 6.02 13.2 13.2' },
  github: { label: 'GitHub', path: siGithub.path },
  vrchat: { label: 'VRChat', path: VRCHAT_PATH },
  twitch: { label: 'Twitch', path: siTwitch.path, keywords: ['stream'] },
  twitter: { label: 'Twitter', path: TWITTER_BIRD_PATH, keywords: ['tweet', 'bird', 'x'] },
  x: { label: 'X', path: siX.path, hidden: true },
  bluesky: { label: 'Bluesky', path: siBluesky.path },
  mastodon: { label: 'Mastodon', path: siMastodon.path, keywords: ['fediverse'] },
  threads: { label: 'Threads', path: siThreads.path },
  instagram: { label: 'Instagram', path: siInstagram.path },
  facebook: { label: 'Facebook', path: siFacebook.path },
  tiktok: { label: 'TikTok', path: siTiktok.path },
  youtube: { label: 'YouTube', path: siYoutube.path, keywords: ['video'] },
  reddit: { label: 'Reddit', path: siReddit.path },
  tumblr: { label: 'Tumblr', path: siTumblr.path },
  pinterest: { label: 'Pinterest', path: siPinterest.path },
  snapchat: { label: 'Snapchat', path: siSnapchat.path },
  whatsapp: { label: 'WhatsApp', path: siWhatsapp.path },
  signal: { label: 'Signal', path: siSignal.path },
  kick: { label: 'Kick', path: siKick.path, keywords: ['stream'] },
  deviantart: { label: 'DeviantArt', path: siDeviantart.path, keywords: ['art'] },
  artstation: { label: 'ArtStation', path: siArtstation.path, keywords: ['art'] },
  behance: { label: 'Behance', path: siBehance.path, keywords: ['art'] },
  pixiv: { label: 'pixiv', path: siPixiv.path, keywords: ['art'] },
  furaffinity: { label: 'Fur Affinity', path: siFuraffinity.path, keywords: ['art', 'fa'] },
  patreon: { label: 'Patreon', path: siPatreon.path, keywords: ['support'] },
  kofi: { label: 'Ko-fi', path: siKofi.path, keywords: ['support', 'kofi'] },
  bandcamp: { label: 'Bandcamp', path: siBandcamp.path, keywords: ['music'] },
  soundcloud: { label: 'SoundCloud', path: siSoundcloud.path, keywords: ['music'] },
  spotify: { label: 'Spotify', path: siSpotify.path, keywords: ['music'] },
  steam: { label: 'Steam', path: siSteam.path, keywords: ['games'] },
  itch: { label: 'itch.io', path: siItchdotio.path, keywords: ['games', 'itchio'] },
  gitlab: { label: 'GitLab', path: siGitlab.path },
};

/** The picker entries for every brand, searchable by name. */
export const brandIconOptions: IconOption[] = Object.entries(BRANDS).filter(([, { hidden }]) => !hidden).map(([name, { label, keywords }]) => ({
  key: BRAND_ICON_PREFIX + name,
  label,
  group: BRANDS_GROUP,
  keywords: [name, 'brand', 'logo', 'social', ...(keywords ?? [])],
}));

/** The SVG path (24x24 viewBox) behind a `brand:<name>` key, or null when it is not a known brand. */
export function brandIconPath(key: string | null | undefined): string | null {
  if (!key || !key.startsWith(BRAND_ICON_PREFIX)) return null;

  return BRANDS[key.slice(BRAND_ICON_PREFIX.length)]?.path ?? null;
}

/** The viewBox a brand's path is drawn in (the whole 24x24 box unless the mark only fills part of it). */
export function brandIconViewBox(key: string | null | undefined): string {
  if (!key || !key.startsWith(BRAND_ICON_PREFIX)) return '0 0 24 24';

  return BRANDS[key.slice(BRAND_ICON_PREFIX.length)]?.viewBox ?? '0 0 24 24';
}
