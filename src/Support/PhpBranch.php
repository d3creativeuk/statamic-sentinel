<?php

namespace D3Creative\Sentinel\Support;

/**
 * Where the PHP row should point, shared by the status report and the
 * utility so the two can't drift.
 *
 * PHP's `latest` is the newest release on any branch, but each X.Y branch
 * gets its own patches. A site on the last 8.5 patch is fully patched even
 * with 8.6 out, and one behind on 8.5 should take the 8.5 patch first.
 */
class PhpBranch
{
    /**
     * The latest patch on the installed version's own branch, from the
     * branches stored with the audit. Null for an end-of-life branch (its
     * last patch fixes nothing new) or an audit without stored branches.
     */
    public static function latestPatch(array $php): ?string
    {
        $current = $php['version'] ?? null;

        if (! is_string($current) || ($php['status'] ?? null) === 'eol') {
            return null;
        }

        $cycle = self::cycle($current);

        foreach ((array) ($php['branches'] ?? []) as $branch) {
            if (($branch['cycle'] ?? null) === $cycle && is_string($branch['latest'] ?? null)) {
                return $branch['latest'];
            }
        }

        return null;
    }

    /**
     * The release the row points at: the fix for a security advisory (also
     * when a distro build may already carry it), else the installed
     * branch's next patch, else the newest release.
     */
    public static function target(array $php): ?string
    {
        $current = (string) ($php['version'] ?? '');
        $fixedIn = $php['security_fixed_in'] ?? null;

        if (is_string($fixedIn) && $fixedIn !== '' && (! empty($php['security_update_available']) || ! empty($php['security_backport_possible']))) {
            return $fixedIn;
        }

        $patch = self::latestPatch($php);
        if ($patch && version_compare($current, $patch, '<')) {
            return $patch;
        }

        return $php['latest'] ?? null;
    }

    /**
     * On the last patch of its own branch while a newer branch is out.
     */
    public static function patched(array $php): bool
    {
        $current = (string) ($php['version'] ?? '');
        $latest  = $php['latest'] ?? null;
        $patch   = self::latestPatch($php);

        return $patch && $latest
            && version_compare($current, $patch, '>=')
            && version_compare($current, $latest, '<');
    }

    /**
     * "8.5" from "8.5.13".
     */
    public static function cycle(string $version): string
    {
        return implode('.', array_slice(explode('.', ltrim($version, 'v')), 0, 2));
    }
}
