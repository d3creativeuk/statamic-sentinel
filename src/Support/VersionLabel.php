<?php

namespace D3Creative\Sentinel\Support;

/**
 * Text for a Statamic / Laravel / PHP version row, shared by the widget and
 * the utility so the two can't drift. The widget passes no status, so it
 * shows the version numbers alone.
 *
 * End of life is shown alongside an available update rather than instead of
 * it. PHP's `latest` is the newest release across all branches, so an EOL
 * PHP is always "outdated" too, and checking outdated first used to hide the
 * EOL label entirely.
 *
 * End of life reads as "security fixes ended Dec 2025" rather than "EOL",
 * which clients didn't understand, matching the status report's pill.
 */
class VersionLabel
{
    public static function text(string $version, ?string $latest, ?string $status, bool $security = false, ?string $securityEnds = null): string
    {
        $outdated = ! empty($latest) && version_compare($version, $latest, '<');
        $text     = $outdated ? "{$version} → {$latest}" : $version;

        if ($status === 'eol') {
            $ended = self::month($securityEnds);
            $text .= $ended ? " (security fixes ended {$ended})" : ' (no security fixes)';
        }

        return $security && $outdated ? "Security: {$text}" : $text;
    }

    /**
     * A stored `security_ends` date as "Dec 2025", or null when it's missing
     * (audits from before it was stored) or unreadable.
     */
    public static function month(?string $date): ?string
    {
        if (! $date) {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($date)->format('M Y');
        } catch (\Throwable $e) {
            return null;
        }
    }
}
