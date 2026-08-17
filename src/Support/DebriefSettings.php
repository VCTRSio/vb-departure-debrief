<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Support;

use App\Plugins\PluginSettings;

/**
 * Typed reader over the declarative manifest settings. Every accessor is
 * defensive: a tenant that has never opened the settings screen has no stored
 * values at all, so each falls back to the manifest default.
 */
final class DebriefSettings
{
    private const SLUG = 'vb-departure-debrief';

    /** @return array<string, mixed> */
    private static function all(): array
    {
        // PluginSettings::resolve() cascades group → tenant and needs a bound
        // TenantContext; outside a tenant-scoped request it throws, so every
        // accessor degrades to the manifest defaults rather than fataling.
        try {
            return app(PluginSettings::class)->resolve(self::SLUG);
        } catch (\Throwable) {
            return [];
        }
    }

    public static function chaseEnabled(): bool
    {
        return (bool) (self::all()['chaseEnabled'] ?? true);
    }

    /**
     * Days-before-last-day reminder thresholds, sorted descending and unique.
     * Non-numeric and negative entries are discarded — a negative value would
     * collide with the THRESHOLD_TERMINATED sentinel.
     *
     * @return array<int, int>
     */
    public static function thresholds(): array
    {
        $raw = (string) (self::all()['chaseThresholdsCsv'] ?? '14,7,1');

        $parsed = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if ($part === '' || ! ctype_digit($part)) {
                continue;
            }
            $parsed[] = (int) $part;
        }

        if ($parsed === []) {
            $parsed = [14, 7, 1];
        }

        $parsed = array_values(array_unique($parsed));
        rsort($parsed);

        return $parsed;
    }

    public static function aiEnabled(): bool
    {
        return (bool) (self::all()['aiEnabled'] ?? true);
    }

    /** Empty string means "AI disabled" — the proxy has no server-side default. */
    public static function aiProvider(): string
    {
        $provider = (string) (self::all()['aiProvider'] ?? 'anthropic');

        return in_array($provider, ['openai', 'anthropic', 'openrouter', 'xai'], true)
            ? $provider
            : '';
    }

    public static function includeCandidFeedback(): bool
    {
        return (bool) (self::all()['includeCandidFeedback'] ?? true);
    }
}
