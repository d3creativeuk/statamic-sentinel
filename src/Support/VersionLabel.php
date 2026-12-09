<?php

namespace D3Creative\Sentinel\Support;

/**
 * Text for a Statamic / Laravel / PHP version row: text() for the utility,
 * widget() for the dashboard widget's shorter pill.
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
    /**
     * @param  string|null  $severity    The advisory severity, named in a security update ("critical security update").
     * @param  bool         $branchPatched  PHP on the last patch of its own branch with a newer branch out (see PhpBranch).
     */
    public static function text(string $version, ?string $latest, ?string $status, bool $security = false, ?string $securityEnds = null, ?string $severity = null, bool $branchPatched = false): string
    {
        $outdated = ! empty($latest) && version_compare($version, $latest, '<');
        $text     = $outdated ? "{$version} → {$latest}" : $version;
        $notes    = [];

        if ($security && $outdated) {
            $severity = in_array(strtoupper((string) $severity), ['CRITICAL', 'HIGH', 'MEDIUM', 'LOW'], true) ? strtolower($severity) . ' ' : '';
            $notes[]  = "{$severity}security update";
        }

        if ($branchPatched && $outdated && $status !== 'eol') {
            $notes[] = 'up to date on ' . PhpBranch::cycle($version);
        }

        $ends = self::month($securityEnds);
        if ($status === 'eol') {
            $notes[] = $ends ? "security fixes ended {$ends}" : 'no security fixes';
        } elseif ($status === 'security') {
            $notes[] = $ends ? "security fixes until {$ends}" : 'security fixes only';
        }

        return $notes ? $text . ' (' . implode(', ', $notes) . ')' : $text;
    }

    /**
     * The widget's pill: version numbers, prefixed "EOL" once security fixes
     * have ended, or "EOL Feb 2027" while only security fixes remain. The
     * utility and status report spell out what it means.
     */
    public static function widget(string $version, ?string $latest, ?string $status, ?string $securityEnds = null): string
    {
        $outdated = ! empty($latest) && version_compare($version, $latest, '<');
        $text     = $outdated ? "{$version} → {$latest}" : $version;
        $ends     = self::month($securityEnds);

        if ($status === 'eol') {
            return "EOL {$text}";
        }

        return $status === 'security' && $ends ? "EOL {$ends} · {$text}" : $text;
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
