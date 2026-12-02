<?php

namespace App\Support;

use App\Models\User;

/** The owner's /free color and icon choices, also used by the dashboard agenda so both look the same. */
class PublicPageTheme
{
    /** @return array{colors: array<string, ?string>, icons: array<string, ?string>} */
    public static function for(?User $owner): array
    {
        return [
            // Every slot including now is a palette KEY, not a hex — the
            // frontend resolves it to an actual light/dark hex pair via
            // resources/js/free/color-palette.ts (now: now-color-presets.ts),
            // falling back to that slot's own default swatch when null.
            'colors' => [
                'accent' => $owner?->accent_color_key,
                'secondary' => $owner?->secondary_color_key,
                'free' => $owner?->free_color_key,
                'busy' => $owner?->busy_color_key,
                // No dedicated work/school setting any more — each block's
                // own color, if the owner customized it, comes from
                // whichever activity_localizations category row matched it
                // (AvailabilitySlot::$activityColor), not a per-user base
                // key; null here just leaves ColorPalette::DEFAULT_KEYS'
                // own work/school entries as the fallback for an
                // uncustomized match.
                'work' => null,
                'school' => null,
                'public' => $owner?->public_color_key,
                'sleep' => $owner?->sleep_color_key,
                'highlighted' => $owner?->highlight_color_key,
                'now' => $owner?->now_color_key,
            ],
            // Same KEY-not-render-value split as colors above — see
            // resources/js/free/icon-palette.ts's resolveIcon().
            'icons' => [
                'free' => $owner?->free_icon_key,
                'busy' => $owner?->busy_icon_key,
                // Same reasoning as 'work'/'school' under 'colors' above.
                'work' => null,
                'school' => null,
                'public' => $owner?->public_icon_key,
                'sleep' => $owner?->sleep_icon_key,
                'highlighted' => $owner?->highlight_icon_key,
            ],
        ];
    }
}
