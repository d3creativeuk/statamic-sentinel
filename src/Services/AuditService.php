<?php

namespace D3Creative\Sentinel\Services;

use D3Creative\Sentinel\Support\AtomicFile;
use D3Creative\Sentinel\Support\CvssScore;
use D3Creative\Sentinel\Support\PhpAdvisories;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class AuditService
{
    const OSV_BATCH_API     = 'https://api.osv.dev/v1/querybatch';
    const PACKAGIST_STATAMIC_API = 'https://repo.packagist.org/p2/statamic/cms.json';
    const PACKAGIST_LARAVEL_API  = 'https://repo.packagist.org/p2/laravel/framework.json';
    const CACHE_KEY = 'd3creative_sentinel_audit';

    // Slim OSV advisory summaries reused across scans (see vulnSummaries()).
    // Losing it to cache:clear only costs one slower scan, so no disk mirror.
    const OSV_SUMMARY_CACHE_KEY = 'd3creative_sentinel_osv_summaries';

    // Bump when summariseVuln() or extractSeverity() change what a summary
    // holds. A hit is otherwise trusted until OSV bumps that advisory's
    // `modified`, which may be never, so logic fixes would stay invisible.
    const OSV_SUMMARY_SCHEMA = 3;

    // Disk mirror of the cache so the last scan survives `cache:clear`
    // (which Statamic / Laravel sites routinely run after `composer update`).
    const DISK_PATH     = 'statamic-sentinel/audit.json';

    /**
     * Set for an hour when the cache refused the audit (too large for the
     * store, read-only, out of memory), so reads stop retrying the write.
     */
    const CACHE_UNWRITABLE_KEY = 'd3creative_sentinel_audit_unwritable';

    const EOL_DATE_PHP_API = 'https://endoflife.date/api/php.json';

    // php-src's published security advisories, matched against the site's
    // PHP version by Support\PhpAdvisories. Paged by a Link header cursor.
    const GITHUB_PHP_ADVISORIES_API = 'https://api.github.com/repos/php/php-src/security-advisories?state=published&per_page=100';
    const GITHUB_HEADERS = ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'];
    const PHP_ADVISORIES_MAX_PAGES = 5;

    // The compact advisory list and its ETag, so a scan sends a conditional
    // request (a 304 skips the download, though unauthenticated it still
    // counts against GitHub's 60 an hour per IP) and an outage or rate limit
    // keeps the last list instead of clearing the flag.
    const PHP_ADVISORIES_CACHE_KEY = 'd3creative_sentinel_php_advisories';
    const PHP_ADVISORIES_SCHEMA    = 1;

    // A plain stable release: 1.2.3, no pre-release or build suffix.
    const STABLE_VERSION_PATTERN = '/^[0-9]+\.[0-9]+\.[0-9]+$/';

    /**
     * Sent on every outbound request. Guzzle doesn't ask for compression by
     * default, so registries answer uncompressed: Packagist's laravel/framework
     * feed is ~1 MB raw vs ~100 KB gzipped. Guzzle decodes it transparently.
     */
    const ACCEPT_GZIP = ['Accept-Encoding' => 'gzip'];

    /**
     * Seconds to wait for a connection (DNS, TCP and TLS) before giving up,
     * well under the 5-10 s total timeouts: a host that's down or behind a
     * firewall that drops packets fails fast instead of holding the scan,
     * which runs inside the page request for Scan now.
     */
    const CONNECT_TIMEOUT = 4;

    /**
     * Largest response body decoded, in bytes, after gzip. Decoding a whole
     * document costs several times its size (a 39 MB npm document needed
     * about 97 MB, fatal at a 128M memory_limit), and a 200 KB gzip body can
     * inflate to hundreds of MB. Larger bodies count as a failed lookup.
     * The biggest real ones Sentinel reads are about 1.6 MB.
     */
    const MAX_BODY_BYTES = 10 * 1024 * 1024;

    /**
     * Per-instance lockfile cache. Each scan reads composer.lock /
     * package-lock.json from several methods (audit + installed-direct +
     * outdated); decoding once and reusing keeps a multi-MB JSON parse from
     * running 3x per refresh.
     */
    protected array $lockfileCache = [];

    /**
     * Files that exist but couldn't be decoded, keyed by absolute path, with
     * the JSON error. Kept apart from "missing" so an unreadable lock file
     * reports a failed check rather than "not found" (which read as "this
     * site has no npm" and recorded every vulnerability as resolved).
     */
    protected array $unreadableFiles = [];

    /**
     * Hosts that refused or dropped a connection this scan. Later calls to
     * them fail straight away as a failed check, instead of each waiting
     * out its own timeout against a host already known to be down.
     */
    protected array $downHosts = [];

    /**
     * Packagist p2 responses already fetched this scan, keyed by package
     * name. fetchPlatformLatestVersions() needs statamic/cms and
     * laravel/framework, and composerOutdated() needs them again because
     * nearly every site requires both directly.
     */
    protected array $packagistResponses = [];

    /**
     * One marketplace client per scan, so its per-instance release cache is
     * shared between annotateOutdatedSecurity() and statamicInfo() instead of
     * each app() call starting cold.
     */
    protected ?MarketplaceService $marketplace = null;

    /**
     * OSV advisory summaries keyed by ID, loaded from the cache on first use
     * (null = not loaded yet), plus the IDs this scan actually reported.
     */
    protected ?array $vulnSummaryCache = null;
    protected array $vulnIdsSeen = [];

    /**
     * Read + decode a JSON file once per service instance. Returns null if
     * the file is missing or malformed; a malformed one is also recorded in
     * $unreadableFiles. Internal use only.
     *
     * npm writes lock files PHP's default decoder rejects: a UTF-8 BOM (npm
     * itself tolerates one) and manifest fields copied verbatim from any
     * installed package, which can nest deeper than 512 levels.
     */
    protected function readJsonFile(string $absolutePath): ?array
    {
        if (array_key_exists($absolutePath, $this->lockfileCache)) {
            return $this->lockfileCache[$absolutePath];
        }

        if (! file_exists($absolutePath)) {
            return $this->lockfileCache[$absolutePath] = null;
        }

        $raw = @file_get_contents($absolutePath);

        if ($raw === false) {
            $this->unreadableFiles[$absolutePath] = 'the file could not be read';

            return $this->lockfileCache[$absolutePath] = null;
        }

        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $decoded = json_decode($raw, true, 4096);

        if (! is_array($decoded)) {
            $this->unreadableFiles[$absolutePath] = json_last_error_msg();

            return $this->lockfileCache[$absolutePath] = null;
        }

        return $this->lockfileCache[$absolutePath] = $decoded;
    }

    /**
     * True when the file exists but couldn't be decoded (after a read).
     */
    protected function isUnreadable(string $absolutePath): bool
    {
        return isset($this->unreadableFiles[$absolutePath]);
    }

    /**
     * The audit result for a lock file that exists but couldn't be decoded:
     * a failed check, so the CP shows it in red, history keeps the previous
     * figures and sentinel:scan exits non-zero.
     */
    protected function unreadableLockResult(string $file): array
    {
        return [
            'status'          => 'error',
            'message'         => "{$file} could not be read, so it wasn't checked.",
            'lock_unreadable' => true,
            'severities'      => [],
            'counts'          => [],
            'total_packages'  => 0,
            'total_vulns'     => 0,
        ];
    }

    /**
     * Last cached audit result, or null if nothing is cached yet.
     * Never triggers a scan.
     *
     * Falls back to the disk mirror if the cache has been cleared - common
     * after `composer update` since most sites run `cache:clear` afterwards.
     * On a disk hit we rehydrate the cache so subsequent reads stay hot.
     *
     * The cached snapshot is reconciled against live platform + lockfile
     * versions before being returned (see reconcileAgainstLive), so a
     * `composer update` that lands between scheduled scans doesn't leave a
     * red "security update available" pill for a release the user already
     * installed.
     */
    public function cached(): ?array
    {
        // Runs on every dashboard render: a cache backend that's down (Redis
        // restarting, say) falls back to the disk mirror instead of an error.
        try {
            $cached = Cache::get(self::CACHE_KEY);
        } catch (\Throwable $e) {
            $cached = null;
        }

        // A newer scan on disk than in the cache means the cache refused the
        // last write but kept serving the old value (a root-owned cache file,
        // DynamoDB's item size limit, a read-only replica), so Refresh looked
        // like it did nothing. One stat; audits from before scanned_at
        // existed skip it.
        if (is_array($cached) && $this->diskIsNewerThan($cached)) {
            $cached = null;
        }

        if ($cached === null) {
            $cached = $this->readFromDisk();

            if ($cached !== null && ! $this->cacheIsUnwritable()) {
                try {
                    Cache::forever(self::CACHE_KEY, $cached);
                } catch (\Throwable $e) {
                    // Rehydrating the cache is best-effort; disk still has it.
                }
            }
        }

        return is_array($cached) ? $this->reconcileAgainstLive($cached) : null;
    }

    /**
     * A cache failure must not throw away a finished scan: the disk mirror
     * still keeps it, and cached() reads from there. Clear the old value too,
     * or readers keep getting the previous scan, and note the failure so
     * reads stop retrying the write for a while.
     */
    protected function storeInCache(array $result): void
    {
        $written = false;

        try {
            $written = Cache::forever(self::CACHE_KEY, $result) !== false;
        } catch (\Throwable $e) {
            // Fall through to the disk mirror.
        }

        try {
            if ($written) {
                Cache::forget(self::CACHE_UNWRITABLE_KEY);
            } else {
                Cache::forget(self::CACHE_KEY);
                Cache::put(self::CACHE_UNWRITABLE_KEY, true, 3600);
            }
        } catch (\Throwable $e) {
            // cached() still prefers a newer disk mirror.
        }
    }

    protected function diskIsNewerThan(array $cached): bool
    {
        if (! isset($cached['scanned_at']) || ! is_int($cached['scanned_at'])) {
            return false;
        }

        try {
            $disk = Storage::disk('local');

            return $disk->exists(self::DISK_PATH)
                && $disk->lastModified(self::DISK_PATH) > $cached['scanned_at'] + 5;
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function cacheIsUnwritable(): bool
    {
        try {
            return Cache::has(self::CACHE_UNWRITABLE_KEY);
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function readFromDisk(): ?array
    {
        try {
            $disk = Storage::disk('local');

            if (! $disk->exists(self::DISK_PATH)) {
                return null;
            }

            $decoded = json_decode((string) $disk->get(self::DISK_PATH), true);

            return is_array($decoded) ? $decoded : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Atomically write the audit to disk. Mirrors HistoryService::write() -
     * tmp + rename so readers never see a half-written file. Silent on
     * failure: the cache write has already succeeded by the time we get here.
     */
    protected function writeToDisk(array $result): void
    {
        try {
            AtomicFile::putJson(self::DISK_PATH, $result);
        } catch (\Throwable $e) {
            // Silent fail
        }
    }

    /**
     * Return cached result; if nothing is cached, run a scan and cache it.
     */
    public function run(): array
    {
        return $this->cached() ?? $this->refresh();
    }

    // -------------------------------------------------------------------------
    // Live-state reconciliation
    //
    // The cached snapshot is captured at scan time. When the user later runs
    // `composer update`, the snapshot's platform versions and outdated lists
    // go stale - the widget would render a red "security update available"
    // pill for a release they already installed. Reconcile against live
    // platform versions + live composer.lock / package-lock.json on every
    // read so the UI stays honest between scheduled scans. No HTTP - this
    // path must stay cheap enough to run on every dashboard render.
    //
    // OSV vulnerability lists are NOT reconciled - validating advisory
    // ranges needs more data than we cache. Most security updates also
    // appear in outdated.packages (which IS pruned), so the Security Issues
    // count stays in sync with what the user has actually installed.
    // -------------------------------------------------------------------------

    protected function reconcileAgainstLive(array $audit): array
    {
        // Runs on every dashboard and utility render. A lock file unchanged
        // since the scan can't change anything below (the scan read the same
        // file), so skip decoding it: composer.lock twice and all of
        // package-lock.json on each render otherwise. Audits from before the
        // fingerprints existed reconcile as before.
        $fingerprints = is_array($audit['lock_fingerprints'] ?? null) ? $audit['lock_fingerprints'] : [];
        $composerSame = isset($fingerprints['composer']) && $fingerprints['composer'] === $this->lockFingerprint('composer.lock');
        $npmSame      = isset($fingerprints['npm']) && $fingerprints['npm'] === $this->lockFingerprint('package-lock.json');

        if (! $composerSame && ! empty($audit['statamic']) && class_exists(\Statamic\Statamic::class)) {
            $audit['statamic'] = $this->reconcileStatamicAgainstLive(
                $audit['statamic'],
                // The composer.lock map is decoded once per request and reused
                // for the prune below; Statamic::version() decodes it again.
                $this->liveComposerVersions()['statamic/cms'] ?? \Statamic\Statamic::version()
            );
        }

        if (! empty($audit['laravel'])) {
            $audit['laravel'] = $this->reconcileLaravelAgainstLive(
                $audit['laravel'],
                app()->version()
            );
        }

        if (! empty($audit['php'])) {
            $audit['php'] = $this->reconcilePhpAgainstLive(
                $audit['php'],
                PHP_VERSION
            );
        }

        if (! $composerSame && ! empty($audit['composer']['outdated']['packages'])) {
            $audit['composer'] = $this->pruneOutdatedAgainstLive(
                $audit['composer'],
                $this->liveComposerVersions()
            );
        }

        if (! $npmSame && ! empty($audit['npm']['outdated']['packages'])) {
            $audit['npm'] = $this->pruneOutdatedAgainstLive(
                $audit['npm'],
                $this->liveNpmVersions()
            );
        }

        return $audit;
    }

    /**
     * Size and modified time of a lock file in the project root, or
     * 'missing'. Cheap enough for every render (one stat).
     */
    protected function lockFingerprint(string $file): string
    {
        $path = base_path($file);

        clearstatcache(true, $path);

        if (! is_file($path)) {
            return 'missing';
        }

        return @filesize($path) . ':' . @filemtime($path);
    }

    protected function reconcileStatamicAgainstLive(array $info, string $live): array
    {
        if (($info['current'] ?? null) === $live) {
            return $info;
        }

        $latest   = $info['latest'] ?? null;
        $isLatest = $latest && version_compare($live, $latest, '>=');

        $info['current']   = $live;
        $info['is_latest'] = $isLatest;
        $info['status']    = $isLatest ? 'ok' : ($latest ? 'outdated' : 'unknown');

        if ($isLatest) {
            $info['security_update_available'] = false;
            $info['security_source']           = null;
            $info['releases_behind']           = 0;

            return $info;
        }

        // Partial update: recompute from what the scan stored. Audits cached
        // before these keys existed keep their flags until the next scan.
        if (array_key_exists('security_fixed_in', $info)) {
            $source = $info['security_source'] ?? null;

            [$osv, $vendor] = $this->reconcileSecurityFlags(
                in_array($source, ['osv', 'both'], true),
                in_array($source, ['vendor', 'both'], true),
                $info['security_fixed_in'],
                $live
            );

            $info['security_update_available'] = $osv || $vendor;
            $info['security_source']           = $this->resolveSecuritySource($osv, $vendor);
        }

        if (is_array($info['newer_versions'] ?? null)) {
            $info['releases_behind'] = $this->releasesBehindLive($info['newer_versions'], $live);
        }

        return $info;
    }

    protected function reconcileLaravelAgainstLive(array $info, string $live): array
    {
        if (($info['version'] ?? null) === $live) {
            return $info;
        }

        $latest   = $info['latest'] ?? null;
        $isLatest = $latest && version_compare($live, $latest, '>=');

        $info['version']   = $live;
        $info['is_latest'] = $isLatest;

        // Support status follows the major, so a Laravel upgrade must not keep
        // the old version's "End of Life" label.
        $info = array_merge($info, $this->laravelLifecycle($live));

        if ($isLatest) {
            $info['security_update_available'] = false;
            $info['releases_behind']           = 0;

            return $info;
        }

        if (array_key_exists('security_fixed_in', $info)) {
            [$osv] = $this->reconcileSecurityFlags(
                ! empty($info['security_update_available']),
                false,
                $info['security_fixed_in'],
                $live
            );

            $info['security_update_available'] = $osv;
        }

        if (is_array($info['newer_versions'] ?? null)) {
            $info['releases_behind'] = $this->releasesBehindLive($info['newer_versions'], $live);
        }

        return $info;
    }

    // Rebuilding the block drops the advisory check's keys, so it's
    // re-applied from the stored list for the live version: a PHP upgrade
    // past the fix clears the flag, and a branch change is judged on the
    // new branch's fixes. Audits from before the check pass through as is.
    protected function reconcilePhpAgainstLive(array $info, string $live): array
    {
        $php = $this->reconcilePhpVersionAgainstLive($info, $live);

        if (! array_key_exists('security_checked', $info)) {
            return $php;
        }

        try {
            return $this->withPhpSecurity(
                $php,
                ! empty($info['security_checked']) && is_array($info['advisories'] ?? null) ? $info['advisories'] : null,
                $live
            );
        } catch (\Throwable $e) {
            return $info;
        }
    }

    // Status + label for PHP come from endoflife.date branch lifecycle, not
    // version comparison, so they stay as captured. Only the version pill
    // (current + is_latest) needs reconciling here.
    protected function reconcilePhpVersionAgainstLive(array $info, string $live): array
    {
        // With the branch lifecycle stored, recompute everything for the live
        // version: status, label and "N behind" after a PHP upgrade, and the
        // status as support end dates pass.
        if (! empty($info['branches']) && is_array($info['branches'])) {
            try {
                return $this->phpInfo($info['branches'], $live);
            } catch (\Throwable $e) {
                // Fall back to the version-only reconcile below.
            }
        }

        if (($info['version'] ?? null) === $live) {
            return $info;
        }

        $latest = $info['latest'] ?? null;

        $info['version']   = $live;
        $info['is_latest'] = $latest && version_compare($live, $latest, '>=');

        if ($info['is_latest']) {
            $info['releases_behind'] = 0;
        }

        return $info;
    }

    /**
     * `['vendor/pkg' => '1.2.3', ...]` from the live composer.lock. Reads
     * both packages + packages-dev so dev-only upgrades are pruned too.
     * Empty array if the lock can't be read.
     */
    /**
     * Installed versions of the named packages, from the lock file: `[name =>
     * '1.2.3']`, or `'1.2.3, 2.0.1'` for an npm package installed at several
     * versions. Packages that aren't installed are left out. The history
     * snapshot stores these for vulnerable packages, so the update report can
     * show the versions a resolved package moved between.
     */
    public function lockVersions(string $ecosystem, array $names): array
    {
        if (empty($names)) {
            return [];
        }

        $wanted = array_flip($names);
        $found  = [];

        try {
            if ($ecosystem === 'composer') {
                foreach ($this->liveComposerVersions() as $name => $version) {
                    if (isset($wanted[$name])) {
                        $found[$name][] = $version;
                    }
                }
            } elseif ($ecosystem === 'npm') {
                $lock = $this->readJsonFile(base_path('package-lock.json'));

                foreach ($lock ? $this->npmLockPackages($lock) : [] as $pkg) {
                    if (isset($wanted[$pkg['name']])) {
                        $found[$pkg['name']][] = $pkg['version'];
                    }
                }
            }
        } catch (\Throwable $e) {
            return [];
        }

        ksort($found);

        return array_map(function ($versions) {
            $versions = array_values(array_unique($versions));
            usort($versions, 'version_compare');

            return implode(', ', $versions);
        }, $found);
    }

    protected function liveComposerVersions(): array
    {
        $versions = [];

        foreach ($this->composerLockPackages() as $pkg) {
            if (! empty($pkg['version'])) {
                $versions[$pkg['name']] = ltrim((string) $pkg['version'], 'v');
            }
        }

        return $versions;
    }

    /**
     * Every package entry in composer.lock (packages + packages-dev) that has
     * a name. Pass a decoded lock, or omit it to read the project's.
     */
    protected function composerLockPackages(?array $lock = null): array
    {
        $lock = $lock ?? $this->readJsonFile(base_path('composer.lock')) ?? [];

        return array_values(array_filter(
            array_merge((array) ($lock['packages'] ?? []), (array) ($lock['packages-dev'] ?? [])),
            fn ($pkg) => is_array($pkg) && ! empty($pkg['name'])
        ));
    }

    /**
     * `['alpinejs' => '3.13.0', ...]` for the top-level installs in the live
     * package-lock.json, keyed by the name package.json uses. Supports lock v1
     * (`dependencies`) and v2/v3 (`packages`). Nested copies are left out;
     * npmLockPackages() covers the whole tree for the vulnerability check.
     * Empty array if the lock can't be read.
     */
    protected function liveNpmVersions(): array
    {
        $lock = $this->readJsonFile(base_path('package-lock.json'));

        if ($lock === null) return [];

        $versions = [];

        if (! empty($lock['packages'])) {
            foreach ($lock['packages'] as $path => $data) {
                $path = (string) $path;

                if (! str_starts_with($path, 'node_modules/') || substr_count($path, 'node_modules/') > 1 || empty($data['version'])) continue;

                $versions[substr($path, strlen('node_modules/'))] = $data['version'];
            }
        } elseif (! empty($lock['dependencies'])) {
            foreach ($lock['dependencies'] as $name => $data) {
                $versions[$name] = ltrim($data['version'] ?? '', 'v^~');
            }
        }

        return $versions;
    }

    /**
     * Drop outdated.packages entries whose live installed version is already
     * at or past the cached `latest`, and refresh each kept entry's `current`
     * to match the live install. Recomputes total + the two security counts
     * (OSV-flagged and vendor-flagged) the widget/utility depend on.
     */
    protected function pruneOutdatedAgainstLive(array $ecosystem, array $liveVersions): array
    {
        if (empty($liveVersions)) return $ecosystem;

        $packages   = $ecosystem['outdated']['packages'] ?? [];
        $kept       = [];
        $secTotal   = 0;
        $vendorOnly = 0;

        foreach ($packages as $pkg) {
            $name   = $pkg['name']   ?? null;
            $latest = $pkg['latest'] ?? null;
            $live   = $name ? ($liveVersions[$name] ?? null) : null;

            if ($live && $latest && version_compare($live, $latest, '>=')) {
                continue;
            }

            if ($live && $live !== ($pkg['current'] ?? null)) {
                if (! empty($pkg['security_update']) && array_key_exists('security_fixed_in', $pkg)) {
                    $source = $pkg['security_source'] ?? null;

                    [$osv, $vendor] = $this->reconcileSecurityFlags(
                        in_array($source, ['osv', 'both'], true),
                        in_array($source, ['vendor', 'both'], true),
                        $pkg['security_fixed_in'],
                        $live
                    );

                    $pkg['security_update'] = $osv || $vendor;
                    $pkg['security_source'] = $this->resolveSecuritySource($osv, $vendor);
                }

                $pkg['current'] = $live;
            }

            $kept[] = $pkg;

            if (! empty($pkg['security_update'])) {
                $secTotal++;
            }
            if (($pkg['security_source'] ?? null) === 'vendor') {
                $vendorOnly++;
            }
        }

        $ecosystem['outdated']['packages']                      = $kept;
        $ecosystem['outdated']['total']                         = count($kept);
        $ecosystem['outdated']['security_updates_total']        = $secTotal;
        $ecosystem['outdated']['vendor_security_updates_total'] = $vendorOnly;

        return $ecosystem;
    }

    // -------------------------------------------------------------------------
    // Laravel
    // -------------------------------------------------------------------------

    protected function laravelInfo(array $composerAudit, ?string $latest, ?int $behind = null, array $newer = []): array
    {
        $current  = app()->version();
        $isLatest = $latest && version_compare($current, $latest, '>=');
        $osvFlag  = ! $isLatest && $this->hasSecurityUpdateFor('laravel/framework', $composerAudit);

        return [
            'version'                   => $current,
            'latest'                    => $latest,
            'is_latest'                 => $isLatest,
            'releases_behind'           => $isLatest ? 0 : $behind,
            'security_update_available' => $osvFlag,
            'security_fixed_in'         => [
                'osv'    => $osvFlag ? $this->osvFixedIn('laravel/framework', $current, $composerAudit) : null,
                'vendor' => null,
            ],
            'newer_versions'            => $newer,
        ] + $this->laravelLifecycle($current);
    }

    /**
     * Support status for a Laravel version. No HTTP, so reconcile can rerun it
     * against the live version.
     */
    protected function laravelLifecycle(string $version): array
    {
        $major = (int) explode('.', ltrim($version, 'v'))[0];

        // Laravel releases one major version per year in approximately February,
        // starting with Laravel 9 in February 2022.
        // Active support lasts 18 months; security fixes last 24 months.
        // By extrapolating the release year from the major version number, this
        // calculation handles future versions without any code changes.
        //
        // Older versions (< 9) had irregular schedules, so we hard-code those.
        $legacyEol = [6 => '2022-09-06', 7 => '2021-03-03', 8 => '2023-01-24'];

        if (isset($legacyEol[$major])) {
            $eolDate      = \Carbon\Carbon::parse($legacyEol[$major]);
            $securityEnds = $eolDate;
            $status       = now()->lt($eolDate) ? 'security' : 'eol';
        } else {
            // Approximate release date: 1 February of the corresponding year.
            // Laravel 9 -> 2022, Laravel 10 -> 2023, Laravel 11 -> 2024, etc.
            $releaseYear  = 2022 + ($major - 9);
            $releaseDate  = \Carbon\Carbon::create($releaseYear, 2, 1);
            $activeEnds   = $releaseDate->copy()->addMonths(18);
            $securityEnds = $releaseDate->copy()->addMonths(24);

            if (now()->lt($activeEnds)) {
                $status = 'active';
            } elseif (now()->lt($securityEnds)) {
                $status = 'security';
            } else {
                $status = 'eol';
            }
        }

        $labels = [
            'active'   => 'Active Support',
            'security' => 'Security Fixes Only',
            'eol'      => 'End of Life',
        ];

        // When security fixes stop, so the status report can say "Security
        // fixes until Feb 2027". Approximate for L9+, like the status.
        return ['status' => $status, 'label' => $labels[$status], 'security_ends' => $securityEnds->toDateString()];
    }

    /**
     * Run a scan and overwrite the cache. Used by the scheduler, the
     * sentinel:scan command, and the manual "Scan now" / "Refresh" buttons.
     * Cached forever - the scheduler owns freshness.
     */
    public function refresh(): array
    {
        // Per-scan state: a reused instance must not serve last scan's data.
        $this->packagistResponses = [];
        $this->marketplace        = null;
        $this->lockfileCache      = [];
        $this->unreadableFiles    = [];
        $this->downHosts          = [];
        $this->privateSources     = null;
        $this->scopeRegistries    = null;

        // Taken before the scan reads the lock files, so one rewritten
        // mid-scan reads as changed and is reconciled on the next render.
        $lockFingerprints = [
            'composer' => $this->lockFingerprint('composer.lock'),
            'npm'      => $this->lockFingerprint('package-lock.json'),
        ];
        $this->vulnSummaryCache   = null;
        $this->vulnIdsSeen        = [];

        $platform = $this->fetchPlatformLatestVersions();

        $composer = $this->annotateOutdatedSecurity(
            array_merge($this->composerAudit(), [
                'outdated'  => $this->composerOutdated(),
                'installed' => $this->composerInstalledDirect(),
            ]),
            'composer'
        );

        $npm = $this->annotateOutdatedSecurity(
            array_merge($this->npmAudit(), [
                'outdated'  => $this->npmOutdated(),
                'installed' => $this->npmInstalledDirect(),
            ]),
            'npm'
        );

        // Attribute each vulnerable transitive package to the direct dependency
        // that pulls it in, so the utility can nest it under that parent.
        $composer = $this->annotateDependencyParents($composer, base_path('composer.lock'), 'composer');
        $npm      = $this->annotateDependencyParents($npm, base_path('package-lock.json'), 'npm');

        // Only prune advisories that dropped out when both OSV lookups
        // succeeded; after an outage, "not seen" doesn't mean "gone".
        $this->persistVulnSummaries(
            ($composer['status'] ?? null) !== 'error' && ($npm['status'] ?? null) !== 'error'
        );

        $result = [
            'statamic'   => $this->statamicInfo($composer, $platform['statamic'], $platform['statamic_behind'] ?? null, $platform['statamic_newer'] ?? []),
            'laravel'    => $this->laravelInfo($composer, $platform['laravel'], $platform['laravel_behind'] ?? null, $platform['laravel_newer'] ?? []),
            'php'        => $this->phpSecurityCheckEnabled()
                ? $this->withPhpSecurity($this->phpInfo($platform['php']), $platform['php_advisories'] ?? null, PHP_VERSION)
                : $this->phpInfo($platform['php']),
            'license'    => $this->licenseInfo(),
            'composer'   => $composer,
            'npm'        => $npm,
            'audited_at' => now()->format('j M Y, H:i'),
            'scanned_at' => time(),
            'lock_fingerprints' => $lockFingerprints,
        ];

        $this->storeInCache($result);

        $this->writeToDisk($result);

        app(HistoryService::class)->recordIfChanged($result);

        return $result;
    }

    /**
     * Fire the platform-version HTTP requests (Statamic, Laravel, PHP EOL,
     * PHP security advisories) concurrently. Returns a map of parsed values;
     * any individual endpoint that fails comes back as null without
     * affecting the others, and a total pool failure (network adapter
     * level) returns nulls across the board. The advisories fall back to
     * the stored list instead (see phpAdvisories()).
     */
    protected function fetchPlatformLatestVersions(): array
    {
        $checkPhp = $this->phpSecurityCheckEnabled();
        $stored   = $checkPhp ? $this->storedPhpAdvisories() : null;

        try {
            $responses = Http::pool(fn ($pool) => [
                self::prepare($pool->as('statamic'), 5)->get(self::PACKAGIST_STATAMIC_API),
                self::prepare($pool->as('laravel'), 5)->get(self::PACKAGIST_LARAVEL_API),
                self::prepare($pool->as('php'), 5)->get(self::EOL_DATE_PHP_API),
                $checkPhp
                    ? self::prepare($pool->as('php_advisories'), 5)
                        ->withHeaders(self::GITHUB_HEADERS + (! empty($stored['etag']) ? ['If-None-Match' => $stored['etag']] : []))
                        ->get(self::GITHUB_PHP_ADVISORIES_API)
                    : null,
            ]);
        } catch (\Throwable $e) {
            return ['statamic' => null, 'laravel' => null, 'php' => null, 'php_advisories' => $stored['advisories'] ?? null];
        }

        // Both Packagist slots failing to connect means Packagist is down for
        // this scan; composerOutdated() then reports a failed check at once.
        if (! ($responses['statamic'] ?? null) instanceof \Illuminate\Http\Client\Response
            && ! ($responses['laravel'] ?? null) instanceof \Illuminate\Http\Client\Response) {
            $this->downHosts['repo.packagist.org'] = true;
        }

        // Hand the two Packagist feeds on to composerOutdated().
        foreach (['statamic' => 'statamic/cms', 'laravel' => 'laravel/framework'] as $key => $package) {
            if ($this->isOkResponse($responses[$key] ?? null)) {
                $this->packagistResponses[$package] = $responses[$key];
            }
        }

        return [
            'statamic' => $this->extractLatestStableVersion($responses['statamic'] ?? null, 'statamic/cms'),
            'laravel'  => $this->extractLatestStableVersion($responses['laravel']  ?? null, 'laravel/framework'),
            'php'      => $this->extractEolBranches($responses['php'] ?? null),
            'php_advisories' => $checkPhp ? $this->phpAdvisories($responses['php_advisories'] ?? null, $stored) : null,
            // How many stable releases the installed version is behind the newest.
            'statamic_behind' => $this->countStableReleasesNewerThan($responses['statamic'] ?? null, 'statamic/cms', \Statamic\Statamic::version()),
            'laravel_behind'  => $this->countStableReleasesNewerThan($responses['laravel']  ?? null, 'laravel/framework', app()->version()),
            // Kept so reconcile can recount "N behind" after a partial update.
            'statamic_newer'  => $this->stableReleasesNewerThan($responses['statamic'] ?? null, 'statamic/cms', \Statamic\Statamic::version()),
            'laravel_newer'   => $this->stableReleasesNewerThan($responses['laravel']  ?? null, 'laravel/framework', app()->version()),
        ];
    }

    /**
     * True only for a genuine, successful HTTP response.
     *
     * `Http::pool()` does not throw on a per-request connection failure - the
     * failing slot holds an `Illuminate\Http\Client\ConnectionException` object
     * instead of a `Response`, so the surrounding try/catch never fires. Calling
     * `->ok()` on that object is a fatal `Call to undefined method`. Guarding on
     * `instanceof Response` skips both null and exception slots cleanly.
     */
    /**
     * True for a tagged release (1.2.3, v1.2.3, 1.2.3-beta1). False for Composer
     * branch installs (dev-main, 2.x-dev) and anything else that isn't a
     * version number, which can't be compared with releases.
     */
    protected function isReleaseVersion(string $version): bool
    {
        $version = ltrim($version, 'v');

        return ! str_starts_with($version, 'dev-')
            && ! str_ends_with($version, '-dev')
            && (bool) preg_match('/^\d+(\.\d+)*/', $version);
    }

    /**
     * Every outbound request goes through here: gzip, a total timeout, a
     * short connect timeout, and no redirects. Guzzle follows up to five
     * redirects to any host by default, so a compromised upstream could send
     * the scan to internal addresses; none of these APIs redirect, so a 3xx
     * just reads as a failed lookup.
     */
    public static function prepare(\Illuminate\Http\Client\PendingRequest $request, int $timeout): \Illuminate\Http\Client\PendingRequest
    {
        return $request
            ->withHeaders(self::ACCEPT_GZIP)
            ->timeout($timeout)
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->withoutRedirecting();
    }

    protected function isOkResponse($response): bool
    {
        return $response instanceof \Illuminate\Http\Client\Response
            && $response->ok()
            && ! static::bodyTooLarge($response);
    }

    /**
     * Checked before anything decodes the body. The size comes from the
     * stream (spooled to disk past 2 MB), so checking costs no memory; an
     * unknown size counts as too large.
     */
    public static function bodyTooLarge(\Illuminate\Http\Client\Response $response): bool
    {
        try {
            $size = $response->toPsrResponse()->getBody()->getSize();
        } catch (\Throwable $e) {
            return true;
        }

        return $size === null || $size > self::MAX_BODY_BYTES;
    }

    /**
     * A package's version list from a Packagist p2 response. Indexed directly
     * rather than with json("packages.{$name}"), whose dot notation splits
     * names like mtdowling/jmespath.php into a path and finds nothing.
     */
    protected function packagistVersions($response, string $name): array
    {
        $packages = $response->json('packages');
        $versions = is_array($packages) ? ($packages[$name] ?? []) : [];

        return is_array($versions) ? $versions : [];
    }

    /**
     * Pluck the newest stable (X.Y.Z) version from a Packagist p2 response.
     * The p2 API returns versions newest-first; dev / RC / beta releases are
     * filtered out by the regex.
     */
    protected function extractLatestStableVersion($response, string $packageKey): ?string
    {
        if (! $this->isOkResponse($response)) {
            return null;
        }

        foreach ($this->packagistVersions($response, $packageKey) as $version) {
            $v = ltrim($version['version'] ?? '', 'v');
            if (preg_match(self::STABLE_VERSION_PATTERN, $v)) {
                return $v;
            }
        }

        return null;
    }

    /**
     * Count stable (X.Y.Z) releases in a Packagist p2 response that are newer
     * than the installed version - i.e. how many releases behind it is. Counts
     * across majors (up to the newest), so the number can exceed what the core
     * updater shows (which is scoped to the composer constraint).
     */
    protected function countStableReleasesNewerThan($response, string $packageKey, ?string $current): int
    {
        return count($this->stableReleasesNewerThan($response, $packageKey, $current));
    }

    /**
     * The stable (X.Y.Z) versions in a Packagist p2 response newer than the
     * installed one, newest first.
     */
    protected function stableReleasesNewerThan($response, string $packageKey, ?string $current): array
    {
        if (! $this->isOkResponse($response) || ! $current) {
            return [];
        }

        $current = ltrim($current, 'v');
        $newer   = [];

        foreach ($this->packagistVersions($response, $packageKey) as $version) {
            $v = ltrim($version['version'] ?? '', 'v');
            if (preg_match(self::STABLE_VERSION_PATTERN, $v) && version_compare($v, $current, '>')) {
                $newer[] = $v;
            }
        }

        return array_values(array_unique($newer));
    }

    /**
     * Decode the endoflife.date branches array, or null on failure.
     */
    protected function extractEolBranches($response): ?array
    {
        if (! $this->isOkResponse($response)) {
            return null;
        }

        $branches = $response->json();

        return is_array($branches) ? $branches : null;
    }

    /**
     * The compact php-src advisory list for this scan. A 304 reuses the
     * stored list; a new one is stored with its ETag. Anything else (no
     * response, a 403 or 429 rate limit, a 5xx, an oversized or malformed
     * body, a later page failing) keeps the stored list, so an outage never
     * clears the flag. Null only when nothing has ever been fetched.
     */
    protected function phpAdvisories($response, ?array $stored): ?array
    {
        $fallback = $stored['advisories'] ?? null;

        try {
            if ($response instanceof \Illuminate\Http\Client\Response && $response->status() === 304) {
                return $fallback;
            }

            $items = $this->advisoryPage($response);

            if ($items === null) {
                return $fallback;
            }

            $next = $this->nextPageUrl($response);

            for ($page = 1; $next !== null && $page < self::PHP_ADVISORIES_MAX_PAGES; $page++) {
                $more = self::prepare(Http::withOptions([]), 5)->withHeaders(self::GITHUB_HEADERS)->get($next);

                // A partial list could miss the advisory that matters.
                if (($moreItems = $this->advisoryPage($more)) === null) {
                    return $fallback;
                }

                $items = array_merge($items, $moreItems);
                $next  = $this->nextPageUrl($more);
            }

            $advisories = PhpAdvisories::compact($items);

            try {
                Cache::forever(self::PHP_ADVISORIES_CACHE_KEY, [
                    'schema'     => self::PHP_ADVISORIES_SCHEMA,
                    'etag'       => $response->header('ETag') ?: null,
                    'fetched_at' => time(),
                    'advisories' => $advisories,
                ]);
            } catch (\Throwable $e) {
                // The next scan just fetches the whole list again.
            }

            return $advisories;
        } catch (\Throwable $e) {
            return $fallback;
        }
    }

    /**
     * A page of advisories, or null when the request failed. isOkResponse()
     * accepts only a 200, so GitHub's rate-limit 403 counts as a failure.
     */
    protected function advisoryPage($response): ?array
    {
        if (! $this->isOkResponse($response)) {
            return null;
        }

        $items = $response->json();

        return is_array($items) && array_is_list($items) ? $items : null;
    }

    /**
     * The Link header's rel="next" URL, only on api.github.com over HTTPS.
     */
    protected function nextPageUrl($response): ?string
    {
        if (! preg_match('/<([^>]+)>\s*;\s*rel="next"/', (string) $response->header('Link'), $m)) {
            return null;
        }

        $parts = parse_url($m[1]);

        return ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? null) === 'api.github.com' ? $m[1] : null;
    }

    /**
     * The stored advisory cache entry, or failing that the list on the audit
     * mirrored to disk (which survives `cache:clear`), without an ETag.
     */
    protected function storedPhpAdvisories(): ?array
    {
        try {
            $stored = Cache::get(self::PHP_ADVISORIES_CACHE_KEY);
        } catch (\Throwable $e) {
            $stored = null;
        }

        if (is_array($stored) && ($stored['schema'] ?? null) === self::PHP_ADVISORIES_SCHEMA && is_array($stored['advisories'] ?? null)) {
            return $stored;
        }

        $mirrored = $this->readFromDisk()['php']['advisories'] ?? null;

        return is_array($mirrored) ? ['etag' => null, 'advisories' => $mirrored] : null;
    }

    protected function phpSecurityCheckEnabled(): bool
    {
        return (bool) config('statamic-sentinel.php_security_check', true);
    }

    /**
     * Merge the advisory check into a PHP block: the compact list (so
     * reconcile can judge another version or branch without the network)
     * and PhpAdvisories::summarise()'s keys. With no list at all, the check
     * is marked as not done rather than read as "no update".
     */
    protected function withPhpSecurity(array $php, ?array $advisories, string $version): array
    {
        if ($advisories === null) {
            return array_merge($php, ['security_checked' => false]);
        }

        return array_merge(
            $php,
            ['security_checked' => true, 'advisories' => $advisories],
            PhpAdvisories::summarise(PhpAdvisories::affecting($advisories, $version), $version)
        );
    }

    /**
     * For each package in the ecosystem's `outdated.packages`, set a
     * `security_update` flag indicating whether updating it would resolve a
     * known OSV advisory OR a marketplace-flagged security release (Composer
     * only). Adds `outdated.security_updates_total` and `vendor_security_updates_total`
     * alongside, where the latter counts vendor-flagged updates that have no
     * matching OSV advisory yet - useful for distinguishing the two in the UI.
     */
    protected function annotateOutdatedSecurity(array $ecosystem, string $ecosystemType): array
    {
        $packages    = $ecosystem['outdated']['packages'] ?? [];
        $count       = 0;
        $vendorOnly  = 0;
        $marketplace = $ecosystemType === 'composer' ? $this->marketplace() : null;

        // One concurrent round for every marketplace lookup this pass needs.
        if ($marketplace) {
            $marketplace->prefetch(array_values(array_filter(
                array_map(fn ($pkg) => ($pkg['name'] ?? '') !== '' && ($pkg['current'] ?? '') !== '' ? $pkg['name'] : null, $packages),
                fn ($name) => $name !== null && $this->isMarketplacePackage($name)
            )));
        }

        foreach ($packages as $i => $pkg) {
            $name    = $pkg['name'] ?? '';
            $current = $pkg['current'] ?? '';

            $osvFlag    = $this->hasSecurityUpdateFor($name, $ecosystem);
            $vendorFlag = $marketplace && $name !== '' && $current !== '' && $this->isMarketplacePackage($name)
                ? $marketplace->hasSecurityReleaseAfter($name, $current)
                : false;

            $packages[$i]['security_update']        = $osvFlag || $vendorFlag;
            $packages[$i]['security_source']        = $this->resolveSecuritySource($osvFlag, $vendorFlag);
            $packages[$i]['security_fixed_in']      = [
                'osv'    => $osvFlag ? $this->osvFixedIn($name, $current, $ecosystem) : null,
                'vendor' => $vendorFlag ? $this->vendorFixedIn($name, $current) : null,
            ];

            if ($osvFlag || $vendorFlag) {
                $count++;
            }
            if ($vendorFlag && ! $osvFlag) {
                $vendorOnly++;
            }
        }

        $ecosystem['outdated']['packages']                        = $packages;
        $ecosystem['outdated']['security_updates_total']          = $count;
        $ecosystem['outdated']['vendor_security_updates_total']   = $vendorOnly;

        return $ecosystem;
    }

    protected function marketplace(): MarketplaceService
    {
        return $this->marketplace ??= app(MarketplaceService::class);
    }

    /**
     * Only Statamic itself and Statamic addons can be on the marketplace, so
     * only they are worth a lookup. Everything else (laravel/framework,
     * spatie/*, ...) 404s, one sequential request per outdated package.
     * Addons are identified the way Statamic's own addon manifest does it: an
     * `extra.statamic` block on the package in composer.lock.
     */
    protected function isMarketplacePackage(string $name): bool
    {
        if ($this->isPrivateComposerPackage($name)) {
            return false;
        }

        if ($name === 'statamic/cms') {
            return true;
        }

        foreach ($this->composerLockPackages() as $pkg) {
            if ($pkg['name'] === $name) {
                return isset($pkg['extra']['statamic']);
            }
        }

        return false;
    }

    // -------------------------------------------------------------------------
    // Dependency parent attribution
    //
    // The Security Issues list scans the whole dependency tree, so it surfaces
    // vulnerable transitive (indirect) packages the user can't `require`
    // directly. For each such package we resolve the direct dependency that
    // pulls it in, so the utility can nest it one level under that parent and
    // make the relationship visible. Stored as
    // `dependency_parents = ['indirect/pkg' => 'direct/parent', ...]`.
    // -------------------------------------------------------------------------

    protected function annotateDependencyParents(array $ecosystem, string $lockPath, string $type): array
    {
        $ecosystem['dependency_parents'] = [];

        try {
            $byPackage  = $ecosystem['by_package']
                ?? self::groupBySeverity($ecosystem['severities'] ?? []);
            $vulnerable = array_column($byPackage, 'name');
            $direct     = array_keys($ecosystem['installed'] ?? []);

            if (empty($vulnerable) || empty($direct)) {
                return $ecosystem;
            }

            $lock = $this->readJsonFile($lockPath);

            if ($lock === null) {
                return $ecosystem;
            }

            $graph = $type === 'composer'
                ? $this->composerRequireGraph($lock)
                : $this->npmRequireGraph($lock);

            if (empty($graph)) {
                return $ecosystem;
            }

            $ecosystem['dependency_parents'] = $this->attributeIndirectToDirect(
                $vulnerable, $direct, $graph
            );
        } catch (\Throwable $e) {
            $ecosystem['dependency_parents'] = [];
        }

        return $ecosystem;
    }

    /**
     * `name => [required names]` from composer.lock. Requires are filtered to
     * packages that actually exist in the lock, dropping `php`, `ext-*` and
     * other platform/meta requirements that aren't real packages.
     */
    protected function composerRequireGraph(array $lock): array
    {
        $all = $this->composerLockPackages($lock);

        $known = [];
        foreach ($all as $pkg) {
            if (! empty($pkg['name'])) {
                $known[$pkg['name']] = true;
            }
        }

        $graph = [];
        foreach ($all as $pkg) {
            $name = $pkg['name'] ?? null;
            if ($name === null) continue;

            $graph[$name] = array_values(array_filter(
                array_keys($pkg['require'] ?? []),
                fn($dep) => isset($known[$dep])
            ));
        }

        return $graph;
    }

    /**
     * `name => [dependency names]` from package-lock.json. Supports lock v2/v3
     * (`packages` keyed by node_modules path) and v1 (nested `dependencies`
     * with `requires`). A package appearing at several paths has its edges
     * merged.
     */
    protected function npmRequireGraph(array $lock): array
    {
        $graph = [];

        if (! empty($lock['packages'])) {
            foreach ($lock['packages'] as $path => $data) {
                if ($path === '') continue; // root project

                // Strip every nesting prefix so "a/node_modules/@scope/b" -> "@scope/b".
                $name = preg_replace('#^.*node_modules/#', '', $path);

                $deps = array_merge(
                    array_keys($data['dependencies'] ?? []),
                    array_keys($data['optionalDependencies'] ?? [])
                );

                $graph[$name] = array_values(array_unique(
                    array_merge($graph[$name] ?? [], $deps)
                ));
            }
        } elseif (! empty($lock['dependencies'])) {
            $walk = function ($deps) use (&$walk, &$graph) {
                foreach ($deps as $name => $data) {
                    $graph[$name] = array_values(array_unique(array_merge(
                        $graph[$name] ?? [],
                        array_keys($data['requires'] ?? [])
                    )));

                    if (! empty($data['dependencies'])) {
                        $walk($data['dependencies']);
                    }
                }
            };
            $walk($lock['dependencies']);
        }

        return $graph;
    }

    /**
     * Map each vulnerable *indirect* package to the direct dependency that
     * pulls it in. Runs a BFS from every direct dependency; a target is
     * attributed to the direct dep with the shortest path to it, tie-broken
     * alphabetically so the result is deterministic. Targets unreachable from
     * any direct dependency are left out (they render top-level).
     */
    protected function attributeIndirectToDirect(array $vulnerable, array $direct, array $graph): array
    {
        $directSet = array_flip($direct);

        $targets = array_flip(array_filter(
            $vulnerable,
            fn($name) => ! isset($directSet[$name])
        ));

        if (empty($targets)) {
            return [];
        }

        // best[child] = ['parent' => name, 'dist' => int]
        $best = [];

        foreach ($direct as $root) {
            if (! isset($graph[$root])) continue;

            $visited = [$root => true];
            $queue   = [[$root, 0]];

            while ($queue) {
                [$node, $dist] = array_shift($queue);

                foreach ($graph[$node] ?? [] as $dep) {
                    if (isset($visited[$dep])) continue;
                    $visited[$dep] = true;

                    $childDist = $dist + 1;

                    if (isset($targets[$dep])) {
                        $current = $best[$dep] ?? null;
                        if ($current === null
                            || $childDist < $current['dist']
                            || ($childDist === $current['dist'] && strcmp($root, $current['parent']) < 0)) {
                            $best[$dep] = ['parent' => $root, 'dist' => $childDist];
                        }
                    }

                    $queue[] = [$dep, $childDist];
                }
            }
        }

        $map = [];
        foreach ($best as $child => $info) {
            $map[$child] = $info['parent'];
        }

        return $map;
    }

    // -------------------------------------------------------------------------
    // Statamic
    // -------------------------------------------------------------------------

    protected function statamicInfo(array $composerAudit, ?string $latest, ?int $behind = null, array $newer = []): array
    {
        $current  = \Statamic\Statamic::version();
        $isLatest = $latest && version_compare($current, $latest, '>=');

        $osvFlag    = $this->hasSecurityUpdateFor('statamic/cms', $composerAudit);
        $vendorFlag = ! $isLatest && $this->isReleaseVersion($current) && $this->marketplace()
            ->hasSecurityReleaseAfter('statamic/cms', $current);

        return [
            'current'                   => $current,
            'latest'                    => $latest,
            'is_latest'                 => $isLatest,
            'releases_behind'           => $isLatest ? 0 : $behind,
            'status'                    => $isLatest ? 'ok' : ($latest ? 'outdated' : 'unknown'),
            'security_update_available' => ! $isLatest && ($osvFlag || $vendorFlag),
            'security_source'           => $this->resolveSecuritySource($osvFlag, $vendorFlag),
            'security_fixed_in'         => [
                'osv'    => $osvFlag ? $this->osvFixedIn('statamic/cms', $current, $composerAudit) : null,
                'vendor' => $vendorFlag ? $this->vendorFixedIn('statamic/cms', $current) : null,
            ],
            'newer_versions'            => $newer,
        ];
    }

    /**
     * Where the Statamic security signal came from. Reported on the platform
     * row so the CP can show why it's flagged - "vendor" means the Statamic
     * team marked the release as security in the marketplace; "osv" means a
     * public advisory matched; "both" means the advisory caught up with the
     * vendor flag. null means no signal.
     */
    protected function resolveSecuritySource(bool $osv, bool $vendor): ?string
    {
        if ($osv && $vendor) return 'both';
        if ($osv)            return 'osv';
        if ($vendor)         return 'vendor';
        return null;
    }

    // -------------------------------------------------------------------------
    // Statamic licence
    //
    // Statamic models "renewal" as a version range, not a calendar date: when a
    // Pro licence no longer covers the running version, the Outpost response
    // carries reason `outside_license_range` and StatamicLicense::needsRenewal()
    // returns true. There is no renewal-date field in the API - the actual date
    // lives in the customer's statamic.com account, which SiteLicense::url()
    // deep-links to. We read from Statamic's own cached Outpost response
    // (Cache::store('outpost'), 1-hour TTL); reading is normally offline, but a
    // cold cache can trigger one POST to outpost.statamic.com - acceptable here
    // since refresh() is already the network path. Everything is guarded so the
    // addon degrades to an "unsupported" shell on installs where the licensing
    // classes/methods are absent (very old Statamic) or licensing isn't booted.
    //
    // The derived `status` collapses the flags into one value the views switch on:
    //   free    - site isn't running Statamic Pro (nothing to license)
    //   trial   - Pro on a test/development domain (Statamic's own trial mode)
    //   unknown - could not verify (Outpost request failed / offline)
    //   renewal - licence valid, but doesn't cover the installed version
    //   invalid - licence invalid for another reason
    //   ok       - licensed and covering the installed version
    // -------------------------------------------------------------------------

    protected function licenseInfo(): array
    {
        if (! class_exists(\Statamic\Licensing\LicenseManager::class) || ! class_exists(\Statamic\Statamic::class)) {
            return ['supported' => false];
        }

        try {
            $manager  = app(\Statamic\Licensing\LicenseManager::class);
            $statamic = $manager->statamic();

            $pro           = \Statamic\Statamic::pro();
            $requestFailed = method_exists($manager, 'requestFailed')   ? (bool) $manager->requestFailed()   : false;
            $onTestDomain  = method_exists($manager, 'isOnTestDomain')  ? (bool) $manager->isOnTestDomain()  : false;
            $needsRenewal  = method_exists($statamic, 'needsRenewal')   ? (bool) $statamic->needsRenewal()   : false;
            $valid         = method_exists($manager, 'statamicValid')   ? (bool) $manager->statamicValid()
                           : (method_exists($manager, 'valid')         ? (bool) $manager->valid() : true);

            // The licensed version window (versions, not dates). Present only
            // when the licence explicitly falls outside its covered range.
            $range = null;
            $raw   = method_exists($manager, 'response') ? $manager->response('statamic', []) : [];
            if (is_array($raw) && ($raw['reason'] ?? null) === 'outside_license_range' && ! empty($raw['range'])) {
                $range = ['start' => $raw['range'][0] ?? null, 'end' => $raw['range'][1] ?? null];
            }

            // Deep link to the statamic.com account page, where the real
            // renewal date lives. Guarded - SiteLicense may be absent.
            $accountUrl = null;
            try {
                $site = method_exists($manager, 'site') ? $manager->site() : null;
                if ($site && method_exists($site, 'url')) {
                    $accountUrl = $site->url();
                }
            } catch (\Throwable $e) {
                // No account URL - not fatal.
            }

            if (! $pro) {
                $status = 'free';
            } elseif ($onTestDomain) {
                $status = 'trial';
            } elseif ($requestFailed) {
                $status = 'unknown';
            } elseif ($needsRenewal) {
                $status = 'renewal';
            } elseif (! $valid) {
                $status = 'invalid';
            } else {
                $status = 'ok';
            }

            return [
                'supported'      => true,
                'status'         => $status,
                'pro'            => $pro,
                'valid'          => $valid,
                'needs_renewal'  => $needsRenewal,
                'request_failed' => $requestFailed,
                'on_test_domain' => $onTestDomain,
                'version'        => \Statamic\Statamic::version(),
                'range'          => $range,
                'account_url'    => $accountUrl,
            ];
        } catch (\Throwable $e) {
            return ['supported' => false];
        }
    }

    /**
     * Does the given package have at least one OSV advisory with a fix available?
     * OSV only catalogs security advisories, so any hit here is by definition
     * a security update - never a cosmetic/bug-fix upgrade.
     */
    protected function hasSecurityUpdateFor(string $packageName, array $composerAudit): bool
    {
        foreach ($composerAudit['severities'] ?? [] as $severity) {
            foreach ($severity['vulns'] ?? [] as $vuln) {
                if (($vuln['package'] ?? null) === $packageName && ! empty($vuln['fix_available'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Lowest version that clears every fixable OSV advisory on a package, so
     * reconcile can drop the flag after a partial update without rescanning.
     * Per advisory that's the smallest fixed version above the installed one;
     * overall it's the highest of those. Null when an advisory has no usable
     * fixed version above the installed one - the flag then waits for a scan.
     */
    protected function osvFixedIn(string $name, string $current, array $audit): ?string
    {
        $current = ltrim($current, 'v');
        $needed  = null;

        foreach ($audit['severities'] ?? [] as $severity) {
            foreach ($severity['vulns'] ?? [] as $vuln) {
                if (($vuln['package'] ?? null) !== $name || empty($vuln['fix_available'])) {
                    continue;
                }

                $candidates = array_values(array_filter(
                    (array) ($vuln['fixed_versions'] ?? []),
                    fn ($v) => is_string($v) && version_compare($v, $current, '>')
                ));

                if (empty($candidates)) {
                    return null;
                }

                usort($candidates, 'version_compare');

                if ($needed === null || version_compare($candidates[0], $needed, '>')) {
                    $needed = $candidates[0];
                }
            }
        }

        return $needed;
    }

    /**
     * Highest marketplace security release above the installed version: once
     * the live install reaches it, no newer security release remains.
     */
    protected function vendorFixedIn(string $name, string $current): ?string
    {
        $highest = null;

        foreach ($this->marketplace()->releasesAfter($name, $current) as $release) {
            if (! empty($release['security']) && ($highest === null || version_compare($release['version'], $highest, '>'))) {
                $highest = $release['version'];
            }
        }

        return $highest;
    }

    /**
     * Security flags for a live version that differs from the scanned one,
     * from the fixed-in versions stored at scan time. A source without a
     * stored fixed-in version stays flagged until the next scan.
     *
     * @return array{0: bool, 1: bool} [osv, vendor]
     */
    protected function reconcileSecurityFlags(bool $osv, bool $vendor, $fixedIn, string $live): array
    {
        $fixedIn = is_array($fixedIn) ? $fixedIn : [];
        $live    = ltrim($live, 'v');
        $cleared = fn ($version) => is_string($version) && $version !== '' && version_compare($live, $version, '>=');

        return [
            $osv && ! $cleared($fixedIn['osv'] ?? null),
            $vendor && ! $cleared($fixedIn['vendor'] ?? null),
        ];
    }

    /**
     * "N behind" recounted from the newer versions stored at scan time.
     */
    protected function releasesBehindLive(array $newer, string $live): int
    {
        $live = ltrim($live, 'v');

        return count(array_filter($newer, fn ($v) => is_string($v) && version_compare($v, $live, '>')));
    }

    // -------------------------------------------------------------------------
    // PHP
    // -------------------------------------------------------------------------

    protected function phpInfo(?array $branches, ?string $version = null): array
    {
        $full       = $version ?? PHP_VERSION;
        $majorMinor = implode('.', array_slice(explode('.', $full), 0, 2));

        // Absolute newest stable across all branches, not just the user's own.
        // Without this, a site on 8.4.20 (latest 8.4 patch) would read as
        // "up to date" even when 8.5.x has shipped - matches how Statamic and
        // Laravel surface cross-major upgrades.
        $latest = $this->latestStablePhpVersion($branches);
        $behind = $this->phpReleasesBehind($branches, $full);

        if ($branches) {
            try {
                $branch = collect($branches)->firstWhere('cycle', $majorMinor);

                if ($branch) {
                    $today        = now();
                    $activeEnds   = \Carbon\Carbon::parse($branch['support']);
                    $securityEnds = \Carbon\Carbon::parse($branch['eol']);

                    if ($today->gt($securityEnds)) {
                        $status = 'eol';
                        $label  = 'End of Life';
                    } elseif ($today->gt($activeEnds)) {
                        $status = 'security';
                        $label  = 'Security Fixes Only';
                    } else {
                        $status = 'active';
                        $label  = 'Active Support';
                    }

                    return [
                        'version'         => $full,
                        'latest'          => $latest,
                        'is_latest'       => $latest && version_compare($full, $latest, '>='),
                        'releases_behind' => $behind,
                        'status'          => $status,
                        'label'           => $label,
                        'security_ends'   => $securityEnds->toDateString(),
                        'branches'        => $this->compactPhpBranches($branches),
                    ];
                }
            } catch (\Throwable $e) {
                // Fall through to unknown
            }
        }

        return [
            'version'         => $full,
            'latest'          => $latest,
            'is_latest'       => $latest && version_compare($full, $latest, '>='),
            'releases_behind' => $behind,
            'status'          => 'unknown',
            'label'           => 'Unknown',
            'branches'        => $this->compactPhpBranches($branches),
        ];
    }

    /**
     * The endoflife.date fields phpInfo() reads, kept in the audit so
     * reconcile can recompute PHP status for the live version (and as
     * support dates pass) without a network call.
     */
    protected function compactPhpBranches(?array $branches): array
    {
        return array_values(array_map(fn ($branch) => array_intersect_key(
            (array) $branch,
            array_flip(['cycle', 'latest', 'support', 'eol', 'releaseDate'])
        ), $branches ?? []));
    }

    /**
     * Best-effort count of PHP releases the installed version is behind the
     * newest. endoflife.date gives only each branch's latest patch (no full
     * release list), so we derive counts from patch numbers: the remaining
     * patches in the installed branch, plus every release (`latest patch + 1`,
     * since patches start at .0) in each newer branch up to the latest. Exact
     * for the common same-branch case (8.5.5 -> 8.5.7 = 2), approximate across
     * branches. Skips future/unreleased branches like latestStablePhpVersion().
     */
    protected function phpReleasesBehind(?array $branches, string $current): int
    {
        if (! $branches) return 0;

        $current  = ltrim($current, 'v');
        $curParts = explode('.', $current);
        if (count($curParts) < 3) return 0;

        $curMinor = $curParts[0] . '.' . $curParts[1];
        $curPatch = (int) $curParts[2];

        $latest = $this->latestStablePhpVersion($branches);
        if (! $latest) return 0;

        $today  = now();
        $behind = 0;

        foreach ($branches as $branch) {
            $cycle   = $branch['cycle']  ?? null;   // e.g. "8.5"
            $bLatest = $branch['latest'] ?? null;   // e.g. "8.5.7"

            if (! $cycle || ! $bLatest || ! preg_match(self::STABLE_VERSION_PATTERN, $bLatest)) {
                continue;
            }

            if (! empty($branch['releaseDate'])) {
                try {
                    if (\Carbon\Carbon::parse($branch['releaseDate'])->gt($today)) continue;
                } catch (\Throwable $e) {
                    // Bad date - fall through and consider the branch.
                }
            }

            // Only branches from the installed one up to the latest count.
            if (version_compare($cycle . '.0', $curMinor . '.0', '<')) continue;
            if (version_compare($bLatest, $latest, '>')) continue;

            $bLatestPatch = (int) explode('.', $bLatest)[2];

            if ($cycle === $curMinor) {
                $behind += max(0, $bLatestPatch - $curPatch);
            } else {
                $behind += $bLatestPatch + 1;
            }
        }

        return $behind;
    }

    /**
     * Highest stable X.Y.Z across all endoflife.date branches. Skips branches
     * whose `releaseDate` is in the future (upcoming versions that haven't
     * shipped yet) and any non-stable `latest` strings.
     */
    protected function latestStablePhpVersion(?array $branches): ?string
    {
        if (! $branches) return null;

        $today   = now();
        $highest = null;

        foreach ($branches as $branch) {
            $latest = $branch['latest'] ?? null;
            if (! $latest || ! preg_match(self::STABLE_VERSION_PATTERN, $latest)) {
                continue;
            }

            if (! empty($branch['releaseDate'])) {
                try {
                    if (\Carbon\Carbon::parse($branch['releaseDate'])->gt($today)) {
                        continue;
                    }
                } catch (\Throwable $e) {
                    // Bad date - fall through and consider the version
                }
            }

            if ($highest === null || version_compare($latest, $highest, '>')) {
                $highest = $latest;
            }
        }

        return $highest;
    }

    // -------------------------------------------------------------------------
    // Composer audit via OSV
    // -------------------------------------------------------------------------

    protected function composerAudit(): array
    {
        $lock = $this->readJsonFile(base_path('composer.lock'));

        if ($lock === null && $this->isUnreadable(base_path('composer.lock'))) {
            return $this->unreadableLockResult('composer.lock');
        }

        if ($lock === null) {
            return ['status' => 'unavailable', 'message' => 'composer.lock not found.', 'severities' => [], 'counts' => [], 'total_packages' => 0, 'total_vulns' => 0];
        }

        $packages = $this->composerLockPackages($lock);

        if (empty($packages)) {
            return ['status' => 'ok', 'message' => 'No packages found.', 'severities' => [], 'counts' => [], 'total_packages' => 0, 'total_vulns' => 0];
        }

        // OSV can't place a branch install in a version range and reports
        // every historic advisory for it (laravel/framework at dev-master
        // matches 12), so only tagged releases are checked.
        $packages = array_values(array_filter($packages, fn ($p) =>
            ! empty($p['name']) && $this->isReleaseVersion((string) ($p['version'] ?? '')) && ! $this->isConfiguredPrivate($p['name'])
        ));

        $queries = array_map(fn($p) => [
            'package' => ['name' => $p['name'], 'ecosystem' => 'Packagist'],
            'version' => ltrim($p['version'], 'v'),
        ], $packages);

        return $this->queryOsv($queries, count($packages));
    }

    // -------------------------------------------------------------------------
    // npm audit via OSV
    // -------------------------------------------------------------------------

    protected function npmAudit(): array
    {
        $lock = $this->readJsonFile(base_path('package-lock.json'));

        if ($lock === null && $this->isUnreadable(base_path('package-lock.json'))) {
            return $this->unreadableLockResult('package-lock.json');
        }

        if ($lock === null) {
            return ['status' => 'unavailable', 'message' => 'package-lock.json not found.', 'severities' => [], 'counts' => [], 'total_packages' => 0, 'total_vulns' => 0];
        }

        $packages = $this->npmLockPackages($lock);

        if (empty($packages)) {
            return ['status' => 'ok', 'message' => 'No packages found.', 'severities' => [], 'counts' => [], 'total_packages' => 0, 'total_vulns' => 0];
        }

        $packages = array_values(array_filter($packages, fn ($pkg) => ! $this->isConfiguredPrivate($pkg['name'])));

        $queries = array_map(fn ($pkg) => [
            'package' => ['name' => $pkg['name'], 'ecosystem' => 'npm'],
            'version' => $pkg['version'],
        ], $packages);

        return $this->queryOsv($queries, count($packages));
    }

    /**
     * Every installed npm package as a unique name@version pair, for the OSV
     * query. Keyed by "name@version" so a package installed at two versions is
     * checked at both.
     *
     * - v2/v3 `packages` keys are install paths. Nested copies
     *   (`node_modules/a/node_modules/semver`) are named by the segment after
     *   the last `node_modules/`, not the whole path, which OSV never matched.
     *   An alias (`node_modules/string-width-cjs`) carries the real package in
     *   `name`. Paths outside node_modules are workspace folders and `link`
     *   entries point at them, so neither is a registry package.
     * - v1 `dependencies` nest, so they're walked recursively. Aliases there
     *   put the real package in the version, as `npm:name@1.2.3`.
     *
     * Versions that aren't plain semver (git, file, tarball specs) are skipped
     * since OSV can't match them.
     */
    protected function npmLockPackages(array $lock): array
    {
        $packages = [];

        $add = function (?string $name, $version) use (&$packages) {
            $version = ltrim((string) $version, 'v^~');

            if (str_starts_with($version, 'npm:')) {
                $spec    = substr($version, 4);
                $at      = strrpos($spec, '@');
                $name    = $at > 0 ? substr($spec, 0, $at) : $name;
                $version = $at > 0 ? substr($spec, $at + 1) : '';
            }

            if ($name === null || $name === '' || ! preg_match('/^\d+\.\d+\.\d+/', $version)) {
                return;
            }

            $packages["{$name}@{$version}"] = ['name' => $name, 'version' => $version];
        };

        if (! empty($lock['packages']) && is_array($lock['packages'])) {
            foreach ($lock['packages'] as $path => $data) {
                $path = (string) $path;
                $pos  = strrpos($path, 'node_modules/');

                if ($pos === false || ! is_array($data) || ! empty($data['link'])) {
                    continue;
                }

                $add($data['name'] ?? substr($path, $pos + strlen('node_modules/')), $data['version'] ?? '');
            }
        } elseif (! empty($lock['dependencies']) && is_array($lock['dependencies'])) {
            $walk = function (array $deps) use (&$walk, $add) {
                foreach ($deps as $name => $data) {
                    if (! is_array($data)) {
                        continue;
                    }

                    $add((string) $name, $data['version'] ?? '');

                    if (! empty($data['dependencies']) && is_array($data['dependencies'])) {
                        $walk($data['dependencies']);
                    }
                }
            };

            $walk($lock['dependencies']);
        }

        return $packages;
    }

    // -------------------------------------------------------------------------
    // Shared OSV query
    // -------------------------------------------------------------------------

    protected function queryOsv(array $queries, int $totalPackages): array
    {
        $severities = [
            'CRITICAL' => ['count' => 0, 'packages' => [], 'vulns' => []],
            'HIGH'     => ['count' => 0, 'packages' => [], 'vulns' => []],
            'MEDIUM'   => ['count' => 0, 'packages' => [], 'vulns' => []],
            'LOW'      => ['count' => 0, 'packages' => [], 'vulns' => []],
            'UNKNOWN'  => ['count' => 0, 'packages' => [], 'vulns' => []],
        ];

        $failed = fn () => [
            'status'         => 'error',
            'message'        => 'Could not reach vulnerability database.',
            'severities'     => $severities,
            'counts'         => array_map(fn($s) => $s['count'], $severities),
            'total_packages' => $totalPackages,
            'total_vulns'    => 0,
        ];

        // Composer's lookup already couldn't connect: don't make npm's wait
        // out the same timeout.
        if (isset($this->downHosts['api.osv.dev'])) {
            return $failed();
        }

        // querybatch returns only vuln IDs + modified timestamps (no severity,
        // summary, or affected ranges). Collect pairs here, then hydrate below.
        $pairs = [];

        $chunks = array_chunk($queries, 500);

        // Large lock files need several 500-query chunks; send them together
        // rather than waiting for each in turn (3,000 npm packages: about
        // 5.5 s one after another, about 1 s at once). Any failed chunk still
        // fails the whole check.
        try {
            $responses = count($chunks) > 1
                ? Http::pool(fn ($pool) => array_map(
                    fn ($i) => self::prepare($pool->as((string) $i), 10)->post(self::OSV_BATCH_API, ['queries' => $chunks[$i]]),
                    array_keys($chunks)
                ))
                : [0 => self::prepare(Http::withOptions([]), 10)->post(self::OSV_BATCH_API, ['queries' => $chunks[0] ?? []])];
        } catch (\Throwable $e) {
            if ($e instanceof \Illuminate\Http\Client\ConnectionException) {
                $this->downHosts['api.osv.dev'] = true;
            }

            return $failed();
        }

        foreach ($chunks as $i => $chunk) {
            try {
                $response = $responses[$i] ?? null;

                if ($response instanceof \Throwable) {
                    throw $response;
                }

                // A 429 / 5xx must read as a failed check, not as a chunk with
                // no advisories - otherwise an outage caches "0 vulnerabilities".
                if (! $this->isOkResponse($response)) {
                    throw new \RuntimeException('OSV querybatch returned HTTP ' . ($response instanceof \Illuminate\Http\Client\Response ? $response->status() : 'no response'));
                }

                // A 200 that isn't a querybatch answer (a proxy's HTML page,
                // truncated JSON) would otherwise read as "no advisories".
                $results = $response->json('results');

                if (! is_array($results)) {
                    throw new \RuntimeException('OSV querybatch returned no results list');
                }

                foreach ($results as $index => $result) {
                    // OSV pages a result with more matches than fit in one
                    // response. Counting only the first page would understate
                    // the vulnerabilities, so treat it as a failed check.
                    if (! empty($result['next_page_token'])) {
                        throw new \RuntimeException('OSV returned partial results');
                    }

                    if (empty($result['vulns'])) continue;

                    $pkg = $chunk[$index]['package']['name'];

                    foreach ($result['vulns'] as $vuln) {
                        // Keyed by package + advisory so a package installed at
                        // two affected versions counts each advisory once.
                        if (! empty($vuln['id'])) {
                            $pairs[$pkg . '|' . $vuln['id']] = ['package' => $pkg, 'id' => $vuln['id'], 'modified' => $vuln['modified'] ?? null];
                        }
                    }
                }
            } catch (\Throwable $e) {
                if ($e instanceof \Illuminate\Http\Client\ConnectionException) {
                    $this->downHosts['api.osv.dev'] = true;
                }

                return $failed();
            }
        }

        if (empty($pairs)) {
            return [
                'status'         => 'ok',
                'severities'     => $severities,
                'counts'         => array_map(fn($s) => $s['count'], $severities),
                'total_packages' => $totalPackages,
                'total_vulns'    => 0,
            ];
        }

        $summaries = $this->vulnSummaries(array_column($pairs, 'modified', 'id'));

        foreach ($pairs as $pair) {
            $summary  = $summaries[$pair['id']] ?? $this->summariseVuln(['id' => $pair['id']]);
            $severity = $summary['severity'];

            $severities[$severity]['count']++;

            if (! in_array($pair['package'], $severities[$severity]['packages'])) {
                $severities[$severity]['packages'][] = $pair['package'];
            }

            $severities[$severity]['vulns'][] = [
                'id'            => $pair['id'],
                'cve'           => $summary['cve'],
                'severity'      => $severity,
                'package'       => $pair['package'],
                'summary'       => $summary['summary'],
                'fix_available' => $summary['fix_available'],
                'fixed_versions' => array_values($summary['fixed'][$pair['package']] ?? []),
                'url'           => 'https://osv.dev/vulnerability/' . $pair['id'],
            ];
        }

        $totalVulns = array_sum(array_column($severities, 'count'));

        return [
            'status'         => $totalVulns > 0 ? 'vulnerable' : 'ok',
            'severities'     => $severities,
            'counts'         => array_map(fn($s) => $s['count'], $severities),
            'total_packages' => $totalPackages,
            'total_vulns'    => $totalVulns,
            'by_package'     => self::groupBySeverity($severities),
        ];
    }

    /**
     * Roll up the per-severity vuln list into a per-package summary, sorted
     * by highest severity then name. Computed at scan time so the utility
     * view can render a cached snapshot without re-grouping on every load.
     * Public + static so views can fall back to it for cache rows written
     * before this method existed.
     */
    public static function groupBySeverity(array $severities): array
    {
        $rank = ['CRITICAL' => 5, 'HIGH' => 4, 'MEDIUM' => 3, 'LOW' => 2, 'UNKNOWN' => 1];

        $byPackage = [];
        foreach (['CRITICAL', 'HIGH', 'MEDIUM', 'LOW', 'UNKNOWN'] as $sev) {
            foreach ($severities[$sev]['vulns'] ?? [] as $v) {
                $name = $v['package'];
                if (! isset($byPackage[$name])) {
                    $byPackage[$name] = ['name' => $name, 'highest' => $sev, 'count' => 0, 'vulns' => []];
                }
                if ($rank[$sev] > $rank[$byPackage[$name]['highest']]) {
                    $byPackage[$name]['highest'] = $sev;
                }
                $byPackage[$name]['count']++;

                // Per-advisory detail so the utility can drill into a package's
                // issues. Iterating severities high-to-low keeps this ordered.
                $byPackage[$name]['vulns'][] = [
                    'id'       => $v['id'] ?? null,
                    'cve'      => $v['cve'] ?? null,
                    'severity' => $v['severity'] ?? $sev,
                    'url'      => $v['url'] ?? null,
                ];
            }
        }

        uasort($byPackage, function ($a, $b) use ($rank) {
            $cmp = $rank[$b['highest']] - $rank[$a['highest']];
            return $cmp !== 0 ? $cmp : strcmp($a['name'], $b['name']);
        });

        return array_values($byPackage);
    }

    /**
     * Slim summary for each advisory, keyed by ID. querybatch returns only IDs
     * plus a `modified` timestamp, and the per-advisory detail fetch is most of
     * a scan's requests (230+ on a stale site). So summaries are cached across
     * scans and an advisory is only refetched when it is new or its `modified`
     * has moved. Failed lookups are left out, so they fall back to UNKNOWN for
     * this scan and are retried on the next.
     *
     * @param  array<string, ?string>  $modifiedById
     */
    protected function vulnSummaries(array $modifiedById): array
    {
        if ($this->vulnSummaryCache === null) {
            try {
                $cached = Cache::get(self::OSV_SUMMARY_CACHE_KEY);
            } catch (\Throwable $e) {
                $cached = null;
            }

            $this->vulnSummaryCache = is_array($cached)
                && ($cached['schema'] ?? null) === self::OSV_SUMMARY_SCHEMA
                && is_array($cached['summaries'] ?? null)
                    ? $cached['summaries']
                    : [];
        }

        $summaries = [];
        $toFetch   = [];

        foreach ($modifiedById as $id => $modified) {
            $hit = $this->vulnSummaryCache[$id] ?? null;

            if ($modified !== null && $this->isValidVulnSummary($hit) && $hit['modified'] === $modified) {
                $summaries[$id] = $hit;
            } else {
                $toFetch[] = $id;
            }
        }

        foreach ($this->fetchVulnDetails($toFetch) as $id => $vuln) {
            $summaries[$id] = $this->summariseVuln($vuln) + ['modified' => $modifiedById[$id] ?? null];
        }

        $this->vulnSummaryCache = $summaries + $this->vulnSummaryCache;
        $this->vulnIdsSeen      = array_merge($this->vulnIdsSeen, array_keys($summaries));

        return $summaries;
    }

    /**
     * Persist the advisory summaries. With $prune, only the ones this scan
     * reported are kept, so the cache can't grow without bound. Silent on
     * failure: the worst case is a slower next scan.
     */
    protected function persistVulnSummaries(bool $prune): void
    {
        if ($this->vulnSummaryCache === null) {
            return;
        }

        try {
            Cache::forever(self::OSV_SUMMARY_CACHE_KEY, [
                'schema'    => self::OSV_SUMMARY_SCHEMA,
                'summaries' => $prune
                    ? array_intersect_key($this->vulnSummaryCache, array_flip($this->vulnIdsSeen))
                    : $this->vulnSummaryCache,
            ]);
        } catch (\Throwable $e) {
            // Silent fail
        }
    }

    /**
     * A cached summary is only reused when it has every field queryOsv()
     * reads, with a severity that maps to a known bucket. Anything else (a
     * hand-edited cache, a partial write) is refetched rather than throwing
     * mid-scan or creating a stray severity key.
     */
    protected function isValidVulnSummary($hit): bool
    {
        return is_array($hit)
            && array_key_exists('modified', $hit)
            && in_array($hit['severity'] ?? null, ['CRITICAL', 'HIGH', 'MEDIUM', 'LOW', 'UNKNOWN'], true)
            && is_string($hit['summary'] ?? null)
            && array_key_exists('cve', $hit) && ($hit['cve'] === null || is_string($hit['cve']))
            && is_bool($hit['fix_available'] ?? null)
            && is_array($hit['fixed'] ?? null);
    }

    /**
     * Reduce a full OSV advisory to the fields the audit renders.
     */
    protected function summariseVuln(array $vuln): array
    {
        // `fixed` keeps each package's fixed versions so reconcile can clear
        // a security flag once the live install reaches one. GIT ranges fix
        // at a commit hash, not a version, so they only count towards
        // fix_available.
        $fixAvailable = false;
        $fixed        = [];

        foreach ((array) ($vuln['affected'] ?? []) as $affected) {
            $name = $affected['package']['name'] ?? null;

            foreach ((array) ($affected['ranges'] ?? []) as $range) {
                foreach ((array) ($range['events'] ?? []) as $event) {
                    if (! isset($event['fixed'])) {
                        continue;
                    }

                    $fixAvailable = true;
                    $version      = ltrim((string) $event['fixed'], 'v');

                    if (is_string($name) && ($range['type'] ?? null) !== 'GIT' && preg_match('/^\d+(\.\d+)*/', $version)) {
                        $fixed[$name][] = $version;
                    }
                }
            }
        }

        $fixed = array_map(fn ($versions) => array_values(array_unique($versions)), $fixed);

        // OSV `id` is usually a GHSA; the CVE (when one exists) lives in
        // `aliases`. Surface it so the utility can label each issue by CVE.
        $cve = null;
        foreach ($vuln['aliases'] ?? [] as $alias) {
            if (is_string($alias) && str_starts_with($alias, 'CVE-')) {
                $cve = $alias;
                break;
            }
        }

        return [
            'severity'      => $this->extractSeverity($vuln),
            'summary'       => $vuln['summary'] ?? 'No description available.',
            'cve'           => $cve,
            'fix_available' => $fixAvailable,
            'fixed'         => $fixed,
        ];
    }

    /**
     * Fetch full vulnerability details for the given IDs, concurrently.
     * Failed lookups are silently omitted - those vulns fall back to UNKNOWN.
     */
    protected function fetchVulnDetails(array $ids): array
    {
        $details = [];

        foreach (array_chunk($ids, 50) as $chunk) {
            try {
                $responses = Http::pool(function ($pool) use ($chunk) {
                    return array_map(
                        fn($id) => self::prepare($pool->as($id), 10)->get('https://api.osv.dev/v1/vulns/' . $id),
                        $chunk
                    );
                });
            } catch (\Throwable $e) {
                continue;
            }

            foreach ($chunk as $id) {
                $response = $responses[$id] ?? null;
                if (! $this->isOkResponse($response)) continue;

                // Only the record asked for counts. A 200 whose body was cut
                // off mid-transfer, or isn't an OSV record at all, would
                // otherwise be summarised as UNKNOWN with no fix and cached
                // until OSV next changes the advisory. Left out, it's simply
                // retried on the next scan.
                $json = $response->json();

                if (is_array($json) && ($json['id'] ?? null) === $id) {
                    $details[$id] = $json;
                }
            }
        }

        return $details;
    }

    protected function extractSeverity(array $vuln): string
    {
        // GitHub advisories use database_specific.severity with values like MODERATE
        $dbSeverity = strtoupper($vuln['database_specific']['severity'] ?? '');
        $map = ['CRITICAL' => 'CRITICAL', 'HIGH' => 'HIGH', 'MODERATE' => 'MEDIUM', 'MEDIUM' => 'MEDIUM', 'LOW' => 'LOW'];
        if (isset($map[$dbSeverity])) {
            return $map[$dbSeverity];
        }

        // OSV `severity[].score` is a CVSS vector with no score in it, so
        // compute the base score. Prefer a v3 vector; CVSS 2.0 has no
        // Critical band, so a v2 score tops out at HIGH. v4 isn't scored.
        $v2 = null;

        foreach ((array) ($vuln['severity'] ?? []) as $s) {
            $score = is_array($s) ? (string) ($s['score'] ?? '') : '';

            if (is_numeric($score)) {
                return $this->cvssScoreToSeverity((float) $score);
            }

            $base = CvssScore::baseScore($score);

            if ($base === null) {
                continue;
            }

            if (str_starts_with($score, 'CVSS:3')) {
                return $this->cvssScoreToSeverity($base);
            }

            $v2 = $v2 ?? $base;
        }

        if ($v2 !== null) {
            return $v2 >= 7.0 ? 'HIGH' : $this->cvssScoreToSeverity($v2);
        }

        return 'UNKNOWN';
    }

    protected function cvssScoreToSeverity(float $score): string
    {
        if ($score >= 9.0) return 'CRITICAL';
        if ($score >= 7.0) return 'HIGH';
        if ($score >= 4.0) return 'MEDIUM';
        return 'LOW';
    }

    // -------------------------------------------------------------------------
    // Outdated package checks (direct dependencies only)
    // -------------------------------------------------------------------------

    /**
     * Direct composer dependencies and their installed versions:
     * `['vendor/pkg' => '1.2.3', ...]`. Empty array on any read failure.
     * Used both by composerOutdated() and by HistoryService for diffing.
     */
    // -------------------------------------------------------------------------
    // Private packages
    //
    // A package installed from a private source isn't the package of the
    // same name on Packagist, npm or the Statamic marketplace. Comparing the
    // two let whoever owns the public name set the "latest version" Sentinel
    // reported, and even a red vendor "security update", which is the first
    // step of a dependency-confusion attack. Only positively private sources
    // are skipped (a mirror such as Tencent or npmmirror is still checked).
    // -------------------------------------------------------------------------

    /**
     * statamic-sentinel.private_packages: Str::is patterns ('acme/*',
     * '@acme/*') for packages from Private Packagist, Satis or a private
     * default npm registry, which the lock files can't reveal. These are
     * also kept out of the OSV lookup, so their names never leave the site.
     */
    protected function isConfiguredPrivate(string $name): bool
    {
        foreach ((array) config('statamic-sentinel.private_packages', []) as $pattern) {
            if (is_string($pattern) && $pattern !== '' && \Illuminate\Support\Str::is($pattern, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Configured private, installed from a path repository, or from a
     * VCS/path/artifact repository listed in composer.json.
     */
    protected function isPrivateComposerPackage(string $name): bool
    {
        return $this->isConfiguredPrivate($name) || isset($this->privateComposerSources()[$name]);
    }

    protected ?array $privateSources = null;

    /**
     * Lock packages installed from a path or a private repository, keyed by
     * name. Built once, as the outdated and marketplace checks ask per package.
     */
    protected function privateComposerSources(): array
    {
        if ($this->privateSources !== null) {
            return $this->privateSources;
        }

        $repos   = $this->composerPrivateRepoUrls();
        $private = [];

        foreach ($this->composerLockPackages() as $pkg) {
            $source = $this->normaliseRepoUrl((string) ($pkg['source']['url'] ?? ''));

            if (($pkg['dist']['type'] ?? null) === 'path' || ($source !== '' && in_array($source, $repos, true))) {
                $private[$pkg['name']] = true;
            }
        }

        return $this->privateSources = $private;
    }

    protected function composerPrivateRepoUrls(): array
    {
        $urls = [];
        $repositories = $this->readJsonFile(base_path('composer.json'))['repositories'] ?? [];

        foreach (is_array($repositories) ? $repositories : [] as $repo) {
            if (is_array($repo)
                && in_array($repo['type'] ?? null, ['vcs', 'git', 'github', 'gitlab', 'bitbucket', 'path', 'artifact'], true)
                && is_string($repo['url'] ?? null)) {
                $urls[] = $this->normaliseRepoUrl($repo['url']);
            }
        }

        return array_values(array_filter($urls));
    }

    /**
     * host/owner/repo, so git@github.com:acme/x.git, https://github.com/acme/x
     * and ssh://git@github.com/acme/x.git compare equal.
     */
    protected function normaliseRepoUrl(string $url): string
    {
        $url = strtolower(trim($url));
        $url = preg_replace('#^[a-z+]+://#', '', $url);
        $url = preg_replace('#^[^@/]+@#', '', $url);
        $url = preg_replace('#^([^/:]+):(?!\d)#', '$1/', $url);

        return rtrim(preg_replace('#\.git$#', '', rtrim($url, '/')), '/');
    }

    /**
     * Configured private, or a scope mapped to a registry other than npm's in
     * the project or user .npmrc (`@acme:registry=https://npm.acme.dev/`).
     */
    protected function isPrivateNpmPackage(string $name): bool
    {
        if ($this->isConfiguredPrivate($name)) {
            return true;
        }

        if (! str_starts_with($name, '@') || ! str_contains($name, '/')) {
            return false;
        }

        $registry = $this->npmScopeRegistries()[strtolower(substr($name, 0, strpos($name, '/')))] ?? null;

        return $registry !== null && ! preg_match('#^https?://registry\.npmjs\.(org|com)/?$#i', $registry);
    }

    protected ?array $scopeRegistries = null;

    /**
     * `@scope:registry=` lines from the project .npmrc, then the user's; the
     * project's wins. Read quietly, like min-release-age.
     */
    protected function npmScopeRegistries(): array
    {
        if ($this->scopeRegistries !== null) {
            return $this->scopeRegistries;
        }

        $found = [];

        try {
            $files = [base_path('.npmrc')];
            $home  = getenv('HOME');

            if (is_string($home) && $home !== '') {
                $files[] = rtrim($home, '/') . '/.npmrc';
            }

            foreach ($files as $path) {
                if (! @is_file($path) || ! @is_readable($path)) {
                    continue;
                }

                foreach (@file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                    if (preg_match('#^\s*(@[^:\s]+):registry\s*=\s*(\S+)#i', $line, $m)) {
                        $found[strtolower($m[1])] ??= trim($m[2], '"\'');
                    }
                }
            }
        } catch (\Throwable $e) {
            // No scope mappings known: nothing treated as private.
        }

        return $this->scopeRegistries = $found;
    }

    public function composerInstalledDirect(): array
    {
        $manifest = $this->readJsonFile(base_path('composer.json'));
        $lock     = $this->readJsonFile(base_path('composer.lock'));

        if ($manifest === null || $lock === null) {
            return [];
        }

        $direct = array_keys(array_merge(
            $manifest['require']     ?? [],
            $manifest['require-dev'] ?? []
        ));

        $direct = array_values(array_filter($direct, fn($n) =>
            str_contains($n, '/') && ! str_starts_with($n, 'ext-')
        ));

        if (empty($direct)) return [];

        $installed = $this->liveComposerVersions();

        $result = [];
        foreach ($direct as $name) {
            if (isset($installed[$name])) {
                $result[$name] = $installed[$name];
            }
        }

        return $result;
    }

    protected function composerOutdated(): array
    {
        $installed = $this->composerInstalledDirect();

        if (empty($installed) && $this->isUnreadable(base_path('composer.lock'))) {
            return ['total' => 0, 'packages' => [], 'error' => true];
        }

        if (empty($installed)) return ['total' => 0, 'packages' => []];

        $private = array_values(array_filter(array_keys($installed), fn ($n) => $this->isPrivateComposerPackage($n)));
        $toCheck = array_values(array_diff(array_keys($installed), $private));
        $toFetch = array_values(array_diff($toCheck, array_keys($this->packagistResponses)));

        if (! empty($toFetch) && isset($this->downHosts['repo.packagist.org'])) {
            return $this->outdatedResult([], $toCheck, $private);
        }

        // Fetch latest versions from Packagist concurrently, skipping any feed
        // fetchPlatformLatestVersions() already downloaded this scan.
        try {
            $responses = empty($toFetch) ? [] : Http::pool(function ($pool) use ($toFetch) {
                return array_map(
                    fn($name) => self::prepare($pool->as($name), 5)->get("https://repo.packagist.org/p2/{$name}.json"),
                    $toFetch
                );
            });
        } catch (\Throwable $e) {
            return ['total' => 0, 'packages' => [], 'error' => true];
        }

        $responses = $this->packagistResponses + $responses;

        $outdated  = [];
        $unchecked = [];

        foreach ($toCheck as $name) {
            $response = $responses[$name] ?? null;

            if (! $this->isOkResponse($response)) {
                if ($this->lookupFailed($response)) {
                    $unchecked[] = $name;
                }

                continue;
            }

            $latest = null;
            foreach ($this->packagistVersions($response, $name) as $v) {
                $ver = ltrim($v['version'] ?? '', 'v');
                if (preg_match(self::STABLE_VERSION_PATTERN, $ver)) {
                    $latest = $ver;
                    break;
                }
            }

            if (! $latest) continue;

            $current = $installed[$name];

            // A branch install (dev-main, 2.x-dev) can't be compared with a
            // tagged release; version_compare() calls it older than anything.
            if (! $this->isReleaseVersion($current)) {
                continue;
            }

            if (version_compare($current, $latest, '<')) {
                $outdated[] = ['name' => $name, 'current' => $current, 'latest' => $latest];
            }
        }

        return $this->outdatedResult($outdated, $unchecked, $private);
    }

    /**
     * True when a registry lookup failed rather than answered: no response at
     * all (connection error), or a rate limit / server error. A 404 or 401/403
     * is an answer (the package isn't public there) and is skipped as before.
     */
    protected function lookupFailed($response): bool
    {
        if (! $response instanceof \Illuminate\Http\Client\Response) {
            return true;
        }

        try {
            $status = $response->status();
        } catch (\Throwable $e) {
            return true;
        }

        return $status === 429 || $status >= 500;
    }

    /**
     * An outdated-lookup result. Any failed lookup marks the whole check as
     * failed (like an OSV outage) so the CP and reports don't read a registry
     * outage as "up to date", history keeps the previous figures and
     * sentinel:scan exits non-zero; the packages that did answer are kept.
     */
    protected function outdatedResult(array $outdated, array $unchecked, array $private = []): array
    {
        $result = ['total' => count($outdated), 'packages' => $outdated];

        // Installed from a private source, so not compared with the public
        // registry (see isPrivateComposerPackage / isPrivateNpmPackage).
        if (! empty($private)) {
            $result['private'] = array_values($private);
        }

        if (! empty($unchecked)) {
            $result['error']     = true;
            $result['unchecked'] = array_values($unchecked);
        }

        return $result;
    }

    /**
     * Direct npm dependencies and their installed versions:
     * `['alpinejs' => '3.13.0', ...]`. Empty array on any read failure.
     * Supports lock v1 (dependencies) and v2/v3 (packages).
     */
    public function npmInstalledDirect(): array
    {
        $manifest = $this->readJsonFile(base_path('package.json'));
        $lock     = $this->readJsonFile(base_path('package-lock.json'));

        if ($manifest === null || $lock === null) {
            return [];
        }

        $direct = array_keys(array_merge(
            $manifest['dependencies']    ?? [],
            $manifest['devDependencies'] ?? []
        ));

        if (empty($direct)) return [];

        $installed = $this->liveNpmVersions();

        $result = [];
        foreach ($direct as $name) {
            if (isset($installed[$name])) {
                $result[$name] = $installed[$name];
            }
        }

        return $result;
    }

    /**
     * Registry package name for each direct dependency, keyed by the name in
     * package.json. An alias (`"vue2": "npm:vue@^2"`) is checked as `vue`,
     * not as whatever package happens to be called `vue2`. Dependencies that
     * don't come from the registry (file:, link:, workspace:, git and URL
     * specs) are left out: the registry has nothing to compare them with.
     */
    protected function npmRegistryNames(array $names): array
    {
        $manifest = $this->readJsonFile(base_path('package.json')) ?? [];
        $specs    = array_merge($manifest['dependencies'] ?? [], $manifest['devDependencies'] ?? []);
        $result   = [];

        foreach ($names as $name) {
            $spec = is_string($specs[$name] ?? null) ? trim($specs[$name]) : '';

            if (str_starts_with($spec, 'npm:')) {
                $target = substr($spec, 4);
                $at     = strrpos($target, '@');
                $result[$name] = $at > 0 ? substr($target, 0, $at) : $target;

                continue;
            }

            if (preg_match('#^(file:|link:|workspace:|portal:|git\+|git:|github:|https?:|[.~/])#', $spec) || preg_match('#^[\w.-]+/[\w.-]+(\#.*)?$#', $spec)) {
                continue;
            }

            $result[$name] = $name;
        }

        return $result;
    }

    protected function npmOutdated(): array
    {
        $installed = $this->npmInstalledDirect();

        if (empty($installed) && $this->isUnreadable(base_path('package-lock.json'))) {
            return ['total' => 0, 'packages' => [], 'error' => true];
        }

        if (empty($installed)) return ['total' => 0, 'packages' => []];

        $private       = array_values(array_filter(array_keys($installed), fn ($n) => $this->isPrivateNpmPackage($n)));
        $registryNames = $this->npmRegistryNames(array_values(array_diff(array_keys($installed), $private)));
        $toCheck       = array_keys($registryNames);

        if (empty($toCheck)) return $this->outdatedResult([], [], $private);

        // Fetch latest versions from npm registry concurrently
        // Scoped packages (@scope/name) are supported natively by the registry URL
        try {
            $responses = Http::pool(function ($pool) use ($toCheck, $registryNames) {
                return array_map(
                    fn($name) => self::prepare($pool->as($name), 5)->get("https://registry.npmjs.org/{$registryNames[$name]}/latest"),
                    $toCheck
                );
            });
        } catch (\Throwable $e) {
            return ['total' => 0, 'packages' => [], 'error' => true];
        }

        $outdated  = [];
        $unchecked = [];

        foreach ($toCheck as $name) {
            $response = $responses[$name] ?? null;

            if (! $this->isOkResponse($response)) {
                if ($this->lookupFailed($response)) {
                    $unchecked[] = $name;
                }

                continue;
            }

            $latest  = $response->json('version');
            if (! $latest) continue;

            $current = ltrim($installed[$name], 'v^~');

            if (! $this->isReleaseVersion($current)) {
                continue;
            }

            if (version_compare($current, $latest, '<')) {
                $row = [
                    'name'         => $name,
                    'current'      => $current,
                    'latest'       => $latest,
                    // Fast path for annotateReleaseAge(), which would otherwise
                    // need the full registry document (tens of MB for vite).
                    'published_at' => $this->npmPublishedAtFromManifest($response->json('_npmOperationalInternal.tmp')),
                ];

                if ($registryNames[$name] !== $name) {
                    $row['registry_name'] = $registryNames[$name];
                }

                $outdated[] = $row;
            }
        }

        // Annotate each outdated package with npm's min-release-age guard so the
        // UI can explain why `npm update` leaves them behind.
        $outdated = $this->annotateReleaseAge($outdated);

        return $this->outdatedResult($outdated, $unchecked, $private);
    }

    /**
     * Read npm's `min-release-age` guard (in days) from the nearest .npmrc.
     * Project .npmrc wins over the user's ~/.npmrc, mirroring npm's own
     * precedence; an absent key falls through to the next file. Returns 0 when
     * the guard is missing or disabled, in which case nothing is ever blocked.
     *
     * Parsed in pure PHP on purpose: Sentinel never shells out to npm, so it
     * keeps working under Herd's PHP-FPM where Node is off the PATH.
     */
    protected function npmMinReleaseAgeDays(): int
    {
        // The home .npmrc can sit outside open_basedir (e.g. HestiaCP's
        // default pool), where is_file() raises a warning that Laravel turns
        // into an exception and the whole scan fails. Probe quietly, skip an
        // empty HOME, and fall back to "no guard" on any error.
        try {
            $candidates = [base_path('.npmrc')];

            $home = getenv('HOME');

            if (is_string($home) && $home !== '') {
                $candidates[] = rtrim($home, '/') . '/.npmrc';
            }

            return $this->readMinReleaseAge($candidates);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * @param array<int, string> $candidates
     */
    protected function readMinReleaseAge(array $candidates): int
    {
        foreach ($candidates as $path) {
            if (! @is_file($path) || ! @is_readable($path)) {
                continue;
            }

            $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

            foreach ($lines === false ? [] : $lines as $line) {
                $line = trim($line);

                if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                    continue;
                }

                if (! str_contains($line, '=')) {
                    continue;
                }

                [$key, $value] = array_map('trim', explode('=', $line, 2));

                if ($key === 'min-release-age') {
                    return max(0, (int) $value);
                }
            }
        }

        return 0;
    }

    /**
     * Read the publish time from a `/latest` manifest's
     * `_npmOperationalInternal.tmp`, e.g. "tmp/vite_8.3.0_1789039826195_0.158...",
     * whose second-to-last segment is the publish time in Unix milliseconds.
     * Scoped packages use the unscoped basename there, so the parse anchors on
     * the tail rather than the package name.
     *
     * The field is undocumented and internal to npm, so this is a fast path
     * only: anything that isn't a plausible timestamp (after 2010 and not in
     * the future, allowing an hour of clock skew) returns null and
     * annotateReleaseAge() falls back to the full registry document.
     */
    protected function npmPublishedAtFromManifest($tmp): ?string
    {
        if (! is_string($tmp) || ! preg_match('/_(\d{13})_[\d.]+$/', $tmp, $m)) {
            return null;
        }

        $published = \Carbon\CarbonImmutable::createFromTimestampUTC(intdiv((int) $m[1], 1000));

        if ($published->year < 2010 || $published->greaterThan(\Carbon\CarbonImmutable::now('UTC')->addHour())) {
            return null;
        }

        return $published->toIso8601String();
    }

    /**
     * Flag outdated npm packages whose latest release is younger than the
     * project's `min-release-age` guard. npm refuses to install these until they
     * age past the window, so `npm update` no-ops and Sentinel would otherwise
     * look wrong. The publish time normally comes from the `/latest` manifest
     * (see npmPublishedAtFromManifest()); only packages without one fall back to
     * the full registry document's `time` map. That document is tens of MB for
     * large packages like vite and can outrun the timeout, which is why it is
     * the fallback and not the default.
     *
     * Fails open: a disabled guard or any registry error leaves every package
     * unblocked, so a genuine update is never hidden. When the guard is on but
     * no publish time could be found, the row is marked `release_age_unknown`
     * so the view can say the check didn't run instead of implying "installable".
     */
    protected function annotateReleaseAge(array $packages): array
    {
        // Default everything to "not blocked" first.
        foreach ($packages as &$pkg) {
            $pkg['blocked']             = false;
            $pkg['blocked_until']       = null;
            $pkg['available_in_days']   = null;
            $pkg['release_age_unknown'] = false;
        }
        unset($pkg);

        $days = $this->npmMinReleaseAgeDays();

        if ($days < 1 || empty($packages)) {
            return $packages;
        }

        $needDoc = array_values(array_filter($packages, fn ($pkg) => empty($pkg['published_at'])));

        $docs = [];

        if (! empty($needDoc)) {
            try {
                $docs = Http::pool(fn ($pool) => array_map(
                    fn ($pkg) => self::prepare($pool->as($pkg['name']), 5)->get('https://registry.npmjs.org/' . ($pkg['registry_name'] ?? $pkg['name'])),
                    $needDoc
                ));
            } catch (\Throwable $e) {
                $docs = [];
            }
        }

        $now    = \Carbon\CarbonImmutable::now('UTC');
        $cutoff = $now->subDays($days);

        foreach ($packages as &$pkg) {
            $publishedAt = $pkg['published_at'] ?? null;

            if (! $publishedAt) {
                $doc = $docs[$pkg['name']] ?? null;

                // Release each document as soon as it's read: a Response keeps
                // its decoded body, and these can be tens of MB each.
                unset($docs[$pkg['name']]);

                if ($this->isOkResponse($doc)) {
                    // Version keys contain dots, so index the array directly rather than
                    // using dot-notation data_get, which would treat "4.3.3" as a path.
                    $time        = $doc->json('time');
                    $publishedAt = is_array($time) ? ($time[$pkg['latest']] ?? null) : null;
                }

                $doc = $time = null;
            }

            try {
                $published = $publishedAt ? \Carbon\CarbonImmutable::parse($publishedAt)->utc() : null;
            } catch (\Throwable $e) {
                $published = null;
            }

            if (! $published) {
                $pkg['release_age_unknown'] = true;
                continue;
            }

            $pkg['published_at'] = $published->toIso8601String();

            if ($published->greaterThan($cutoff)) {
                $available   = $published->addDays($days);
                $secondsLeft = $available->getTimestamp() - $now->getTimestamp();

                $pkg['blocked']           = true;
                $pkg['blocked_until']     = $available->toDateString();
                $pkg['available_in_days'] = max(1, (int) ceil($secondsLeft / 86400));
            }
        }
        unset($pkg);

        return $packages;
    }
}
