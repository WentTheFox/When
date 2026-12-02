/** Turns the owner's palette keys (App\Support\PublicPageTheme) into the calendar's CSS variables and icons. */
import { BLOCK_ALPHA, fcalTextVars, hexToRgba, hexToRgbTriplet, yiqTextColor } from './color-utils';
import { resolveSwatchHex } from './color-palette';
import { resolveIcon } from './icon-palette';
import { resolveNowColorHex } from './now-color-presets';

type BlockSlot = 'free' | 'busy' | 'work' | 'school' | 'public' | 'sleep' | 'highlighted';

export type PageColors = Record<BlockSlot | 'accent' | 'secondary' | 'now', string | null>;
export type PageIcons = Record<BlockSlot, string | null>;

export function pageStyle(colors: PageColors, theme: keyof typeof BLOCK_ALPHA): Record<string, string> {
  const accent = resolveSwatchHex(colors.accent, 'accent', theme);
  const secondary = resolveSwatchHex(colors.secondary, 'secondary', theme);
  const free = resolveSwatchHex(colors.free, 'free', theme);
  const busy = resolveSwatchHex(colors.busy, 'busy', theme);
  const work = resolveSwatchHex(colors.work, 'work', theme);
  const school = resolveSwatchHex(colors.school, 'school', theme);
  const publicColor = resolveSwatchHex(colors.public, 'public', theme);
  const sleep = resolveSwatchHex(colors.sleep, 'sleep', theme);
  const highlighted = resolveSwatchHex(colors.highlighted, 'highlighted', theme);
  const alpha = BLOCK_ALPHA[theme];

  return {
    '--app-accent': accent,
    '--app-accent-rgb': hexToRgbTriplet(accent),
    '--app-accent-text': yiqTextColor(accent),
    '--app-text-muted': secondary,
    '--app-color-free': hexToRgba(free, alpha.free),
    '--app-hue-free': free,
    '--app-color-busy': hexToRgba(busy, alpha.busy),
    '--app-color-work': hexToRgba(work, alpha.work),
    '--app-hue-work': work,
    '--app-color-school': hexToRgba(school, alpha.school),
    '--app-hue-school': school,
    '--app-color-public': hexToRgba(publicColor, alpha.public),
    '--app-hue-public': publicColor,
    '--app-color-sleep': hexToRgba(sleep, alpha.sleep),
    '--app-hue-sleep': sleep,
    '--app-color-highlighted': hexToRgba(highlighted, alpha.highlighted),
    '--app-hue-highlighted': highlighted,
    '--app-color-now': resolveNowColorHex(colors.now, theme),
    ...fcalTextVars(),
  };
}

// Icon shape doesn't vary by theme, so unlike pageStyle this takes none.
export function pageIcons(icons: PageIcons) {
  return {
    free: resolveIcon(icons.free, 'free'),
    busy: resolveIcon(icons.busy, 'busy'),
    work: resolveIcon(icons.work, 'work'),
    school: resolveIcon(icons.school, 'school'),
    public: resolveIcon(icons.public, 'public'),
    sleep: resolveIcon(icons.sleep, 'sleep'),
    highlighted: resolveIcon(icons.highlighted, 'highlighted'),
  };
}
