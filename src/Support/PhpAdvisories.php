<?php

namespace D3Creative\Sentinel\Support;

/**
 * Matches the site's PHP version against php-src's GitHub security
 * advisories. No HTTP and no framework calls: AuditService fetches the feed,
 * stores compact() on the audit, and both the scan and the live reconcile
 * call affecting() + summarise(), so a PHP upgrade clears the flag on the
 * next page load.
 */
class PhpAdvisories
{
    // Same order as the OSV buckets (AuditService::groupBySeverity()).
    const RANK = ['CRITICAL' => 5, 'HIGH' => 4, 'MEDIUM' => 3, 'LOW' => 2, 'UNKNOWN' => 1];

    /**
     * The fields the audit renders, for each published advisory, with
     * `fixed` as a branch => patched version map (`['8.5' => '8.5.12']`).
     *
     * Every advisory in php-src's repository is about PHP itself, but the
     * package name on its entries is often blank or an extension
     * (`ext-soap`, `PHP-FPM`), so it isn't checked. `patched_versions` is
     * the reliable field: it can list several branches (`8.1.29, 8.2.20,
     * 8.3.8.`), while the ranges sometimes name a release that never
     * shipped. The range's `< X.Y.Z` is used only when nothing is patched.
     */
    public static function compact(array $items): array
    {
        $compact = [];

        foreach ($items as $item) {
            if (! is_array($item) || ! is_string($item['ghsa_id'] ?? null) || ! empty($item['withdrawn_at'])) {
                continue;
            }

            if (($item['state'] ?? 'published') !== 'published') {
                continue;
            }

            $fixed = [];

            foreach ((array) ($item['vulnerabilities'] ?? []) as $vuln) {
                if (! is_array($vuln)) {
                    continue;
                }

                preg_match_all('/\d+\.\d+\.\d+/', (string) ($vuln['patched_versions'] ?? ''), $patched);
                $versions = $patched[0];

                if (! $versions && preg_match('/^\s*<\s*(\d+\.\d+\.\d+)\s*$/', (string) ($vuln['vulnerable_version_range'] ?? ''), $m)) {
                    $versions = [$m[1]];
                }

                foreach ($versions as $version) {
                    $branch = self::branch($version);

                    // Lowest fix on a branch, should two entries disagree.
                    if (! isset($fixed[$branch]) || version_compare($version, $fixed[$branch], '<')) {
                        $fixed[$branch] = $version;
                    }
                }
            }

            if (! $fixed) {
                continue;
            }

            ksort($fixed, SORT_NATURAL);

            $severity = strtoupper((string) ($item['severity'] ?? ''));
            $url      = $item['html_url'] ?? null;

            $compact[] = [
                'id'        => $item['ghsa_id'],
                'cve'       => is_string($item['cve_id'] ?? null) ? $item['cve_id'] : null,
                'severity'  => isset(self::RANK[$severity]) ? $severity : 'UNKNOWN',
                'summary'   => is_string($item['summary'] ?? null) ? $item['summary'] : '',
                // Rendered as a link, so only GitHub's own pages.
                'url'       => is_string($url) && str_starts_with($url, 'https://github.com/') ? $url : null,
                'published' => is_string($item['published_at'] ?? null) ? $item['published_at'] : null,
                'fixed'     => $fixed,
            ];
        }

        return $compact;
    }

    /**
     * The advisories fixed on the site's branch in a later release than the
     * one installed. A branch an advisory doesn't list (an end-of-life one,
     * say) isn't flagged: end of life is reported on its own.
     */
    public static function affecting(array $compact, string $version): array
    {
        $version = self::normalise($version);

        if ($version === null) {
            return [];
        }

        $branch    = self::branch($version);
        $affecting = [];

        foreach ($compact as $advisory) {
            $fixed = $advisory['fixed'][$branch] ?? null;

            if (is_string($fixed) && version_compare($version, $fixed, '<')) {
                $affecting[] = $advisory;
            }
        }

        return $affecting;
    }

    /**
     * The security keys merged into the audit's PHP block. A distro build
     * (see isDistroBuild()) keeps the details but not the flag: its
     * maintainers backport fixes without changing the version number.
     */
    public static function summarise(array $affecting, string $phpVersion): array
    {
        $branch     = self::branch((string) self::normalise($phpVersion));
        $advisories = [];
        $severity   = null;
        $fixedIn    = null;

        foreach ($affecting as $advisory) {
            $fixed = $advisory['fixed'][$branch] ?? null;

            $advisories[] = [
                'id'       => $advisory['id'] ?? null,
                'cve'      => $advisory['cve'] ?? null,
                'severity' => $advisory['severity'] ?? 'UNKNOWN',
                'summary'  => $advisory['summary'] ?? '',
                'url'      => $advisory['url'] ?? null,
                'fixed_in' => $fixed,
            ];

            if ($severity === null || self::rank($advisory['severity'] ?? null) > self::rank($severity)) {
                $severity = $advisory['severity'] ?? 'UNKNOWN';
            }

            if (is_string($fixed) && ($fixedIn === null || version_compare($fixed, $fixedIn, '>'))) {
                $fixedIn = $fixed;
            }
        }

        // Worst first; the feed's order (newest first) breaks ties.
        $order = array_flip(array_keys($advisories));
        uksort($advisories, fn ($a, $b) => (self::rank($advisories[$b]['severity']) <=> self::rank($advisories[$a]['severity'])) ?: $order[$a] <=> $order[$b]);

        $distro = $advisories && self::isDistroBuild($phpVersion);

        return [
            'security_update_available'  => $advisories && ! $distro,
            'security_backport_possible' => $distro,
            'security_severity'          => $severity,
            'security_fixed_in'          => $fixedIn,
            'security_advisories'        => array_values($advisories),
        ];
    }

    /**
     * X.Y.Z from a PHP version string (`8.5.11-dev`, `8.3.6-1ubuntu1.2`), or
     * null when it doesn't start with one.
     */
    public static function normalise(string $version): ?string
    {
        return preg_match('/^(\d+\.\d+\.\d+)/', ltrim($version, 'v'), $m) ? $m[1] : null;
    }

    /**
     * Ubuntu's (`-1ubuntu1.2`) and Debian's (`-1~deb12u1`, `+deb11u5`) own
     * PHP packages backport security fixes without changing the upstream
     * version, so a patched 8.3.6 still reads as 8.3.6. Ondřej Surý's
     * packages follow upstream releases: `+ubuntu22.04.1+deb.sury.org+1`
     * and `+debian12~1.gbp…` match neither pattern.
     */
    public static function isDistroBuild(string $phpVersion): bool
    {
        $suffix = substr($phpVersion, strlen((string) self::normalise($phpVersion)));

        if ($suffix === '' || stripos($suffix, 'sury') !== false) {
            return false;
        }

        return (bool) preg_match('/-\d+ubuntu\d|[+~]deb\d+u\d/i', $suffix);
    }

    protected static function branch(string $version): string
    {
        return implode('.', array_slice(explode('.', $version), 0, 2));
    }

    protected static function rank(?string $severity): int
    {
        return self::RANK[$severity] ?? 0;
    }
}
