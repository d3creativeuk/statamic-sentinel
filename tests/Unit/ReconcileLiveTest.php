<?php

namespace D3Creative\Sentinel\Tests\Unit;

use Carbon\Carbon;
use D3Creative\Sentinel\Services\AuditService;
use D3Creative\Sentinel\Tests\TestCase;
use ReflectionMethod;

/**
 * Between scans the cached audit is reconciled against the live install. A
 * partial update (past the security fix, short of the newest release) used
 * to keep the security pill, "N behind" and old support status until the
 * next scan, because only a jump to `latest` cleared them.
 */
class ReconcileLiveTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_statamic_flags_clear_per_source_as_the_live_version_passes_each_fix(): void
    {
        $cached = [
            'current'                   => '6.0.0',
            'latest'                    => '6.5.0',
            'is_latest'                 => false,
            'releases_behind'           => 5,
            'status'                    => 'outdated',
            'security_update_available' => true,
            'security_source'           => 'both',
            'security_fixed_in'         => ['osv' => '6.2.0', 'vendor' => '6.4.0'],
            'newer_versions'            => ['6.5.0', '6.4.0', '6.3.0', '6.2.0', '6.1.0'],
        ];

        $midway = $this->invokeProtected('reconcileStatamicAgainstLive', $cached, '6.3.0');
        $this->assertTrue($midway['security_update_available']);
        $this->assertSame('vendor', $midway['security_source']);
        $this->assertSame(2, $midway['releases_behind']);

        $pastFixes = $this->invokeProtected('reconcileStatamicAgainstLive', $cached, '6.4.1');
        $this->assertFalse($pastFixes['security_update_available']);
        $this->assertNull($pastFixes['security_source']);
        $this->assertSame(1, $pastFixes['releases_behind']);
        $this->assertSame('outdated', $pastFixes['status']);
    }

    public function test_a_source_with_no_stored_fix_stays_flagged(): void
    {
        $cached = [
            'current'                   => '6.0.0',
            'latest'                    => '6.5.0',
            'security_update_available' => true,
            'security_source'           => 'osv',
            'security_fixed_in'         => ['osv' => null, 'vendor' => null],
        ];

        $this->assertTrue($this->invokeProtected('reconcileStatamicAgainstLive', $cached, '6.4.9')['security_update_available']);
    }

    public function test_audits_cached_before_fixed_in_existed_keep_their_flags(): void
    {
        $cached = [
            'current'                   => '6.0.0',
            'latest'                    => '6.5.0',
            'releases_behind'           => 5,
            'security_update_available' => true,
            'security_source'           => 'osv',
        ];

        $result = $this->invokeProtected('reconcileStatamicAgainstLive', $cached, '6.4.9');

        $this->assertTrue($result['security_update_available']);
        $this->assertSame(5, $result['releases_behind']);
    }

    public function test_laravel_upgrade_recomputes_support_status_and_security(): void
    {
        Carbon::setTestNow('2026-09-16');

        $cached = [
            'version'                   => '11.0.0',
            'latest'                    => '13.5.0',
            'status'                    => 'eol',
            'label'                     => 'End of Life',
            'security_update_available' => true,
            'security_fixed_in'         => ['osv' => '12.1.0', 'vendor' => null],
            'newer_versions'            => ['13.5.0', '13.0.0', '12.1.0'],
        ];

        $result = $this->invokeProtected('reconcileLaravelAgainstLive', $cached, '13.0.0');

        $this->assertSame('active', $result['status']);
        $this->assertSame('Active Support', $result['label']);
        // Laravel 13 ships ~Feb 2026, so security fixes run to ~Feb 2028.
        $this->assertSame('2028-02-01', $result['security_ends']);
        $this->assertFalse($result['security_update_available']);
        $this->assertSame(1, $result['releases_behind']);
    }

    /**
     * PHP counts patches behind on its own branch only; a newer branch is a
     * major update, not "behind".
     */
    public function test_php_behind_counts_only_its_own_branch(): void
    {
        Carbon::setTestNow('2026-12-09');

        $branches = [
            ['cycle' => '8.6', 'latest' => '8.6.0', 'support' => '2028-12-31', 'eol' => '2029-12-31', 'releaseDate' => '2026-11-20'],
            ['cycle' => '8.5', 'latest' => '8.5.13', 'support' => '2027-12-31', 'eol' => '2028-12-31', 'releaseDate' => '2025-11-20'],
            ['cycle' => '8.1', 'latest' => '8.1.34', 'support' => '2023-11-25', 'eol' => '2025-12-31', 'releaseDate' => '2021-11-25'],
        ];
        $cached = ['version' => '8.5.13', 'latest' => '8.6.0', 'status' => 'active', 'label' => 'Active Support', 'branches' => $branches];

        $this->assertSame(1, $this->invokeProtected('reconcilePhpAgainstLive', $cached, '8.5.12')['releases_behind']);
        $this->assertSame(0, $this->invokeProtected('reconcilePhpAgainstLive', $cached, '8.5.13')['releases_behind']);
        $this->assertSame(0, $this->invokeProtected('reconcilePhpAgainstLive', $cached, '8.1.34')['releases_behind']);
        $this->assertSame(4, $this->invokeProtected('reconcilePhpAgainstLive', $cached, '8.1.30')['releases_behind']);
    }

    public function test_php_status_is_recomputed_from_stored_branches(): void
    {
        Carbon::setTestNow('2026-09-16');

        $branches = [
            ['cycle' => '8.5', 'latest' => '8.5.7', 'support' => '2027-12-31', 'eol' => '2029-12-31', 'releaseDate' => '2025-11-20'],
            ['cycle' => '8.1', 'latest' => '8.1.33', 'support' => '2023-11-25', 'eol' => '2025-12-31', 'releaseDate' => '2021-11-25'],
        ];

        $cached = ['version' => '8.1.33', 'latest' => '8.5.7', 'status' => 'eol', 'label' => 'End of Life', 'branches' => $branches];

        $result = $this->invokeProtected('reconcilePhpAgainstLive', $cached, '8.5.5');

        $this->assertSame('active', $result['status']);
        $this->assertSame(2, $result['releases_behind']);
        $this->assertFalse($result['is_latest']);
        $this->assertSame('2029-12-31', $result['security_ends']);
    }

    /**
     * A PHP block as a scan on 8.5.11 stores it, with PHP2Shell's fixes.
     */
    protected function phpWithAdvisories(array $extra = []): array
    {
        Carbon::setTestNow('2026-10-23');

        $advisories = [
            ['id' => 'GHSA-w8hw-w9fx-j79w', 'cve' => null, 'severity' => 'CRITICAL', 'summary' => 'RCE via OOM corruption', 'url' => null, 'published' => null, 'fixed' => ['8.4' => '8.4.27', '8.5' => '8.5.12']],
            ['id' => 'GHSA-7875-c8px-7q5f', 'cve' => null, 'severity' => 'MEDIUM', 'summary' => 'Out-of-bounds read', 'url' => null, 'published' => null, 'fixed' => ['8.4' => '8.4.26', '8.5' => '8.5.11']],
        ];

        return array_merge([
            'version' => '8.5.11', 'latest' => '8.5.12', 'status' => 'active', 'label' => 'Active Support',
            'branches' => [
                ['cycle' => '8.5', 'latest' => '8.5.12', 'support' => '2027-12-31', 'eol' => '2029-12-31', 'releaseDate' => '2025-11-20'],
                ['cycle' => '8.4', 'latest' => '8.4.27', 'support' => '2026-12-31', 'eol' => '2028-12-31', 'releaseDate' => '2024-11-21'],
            ],
            'security_checked'          => true,
            'advisories'                => $advisories,
            'security_update_available' => true,
            'security_severity'         => 'CRITICAL',
            'security_fixed_in'         => '8.5.12',
        ], $extra);
    }

    public function test_php_security_flag_clears_once_live_reaches_the_fix(): void
    {
        $result = $this->invokeProtected('reconcilePhpAgainstLive', $this->phpWithAdvisories(), '8.5.12');

        $this->assertSame('8.5.12', $result['version']);
        $this->assertFalse($result['security_update_available']);
        $this->assertNull($result['security_severity']);
        $this->assertSame([], $result['security_advisories']);
        $this->assertCount(2, $result['advisories']);
    }

    public function test_php_security_flag_stays_while_live_is_still_below(): void
    {
        $result = $this->invokeProtected('reconcilePhpAgainstLive', $this->phpWithAdvisories(), '8.5.10');

        $this->assertTrue($result['security_update_available']);
        $this->assertSame('CRITICAL', $result['security_severity']);
        $this->assertSame('8.5.12', $result['security_fixed_in']);
        $this->assertSame(['GHSA-w8hw-w9fx-j79w', 'GHSA-7875-c8px-7q5f'], array_column($result['security_advisories'], 'id'));
    }

    public function test_a_php_branch_change_is_judged_on_the_new_branch(): void
    {
        $result = $this->invokeProtected('reconcilePhpAgainstLive', $this->phpWithAdvisories(), '8.4.26');

        $this->assertSame('8.4.27', $result['security_fixed_in']);
        $this->assertSame(['GHSA-w8hw-w9fx-j79w'], array_column($result['security_advisories'], 'id'));
    }

    public function test_the_version_only_fallback_keeps_the_php_security_check(): void
    {
        $result = $this->invokeProtected('reconcilePhpAgainstLive', $this->phpWithAdvisories(['branches' => []]), '8.5.12');

        $this->assertSame('8.5.12', $result['version']);
        $this->assertTrue($result['security_checked']);
        $this->assertFalse($result['security_update_available']);
    }

    public function test_a_php_block_cached_before_the_security_check_is_unchanged(): void
    {
        $cached = ['version' => '8.5.11', 'latest' => '8.5.12', 'is_latest' => false, 'status' => 'active', 'label' => 'Active Support'];

        $this->assertSame($cached, $this->invokeProtected('reconcilePhpAgainstLive', $cached, '8.5.11'));
    }

    public function test_an_unchecked_php_block_stays_unchecked(): void
    {
        $result = $this->invokeProtected('reconcilePhpAgainstLive', ['version' => '8.5.11', 'security_checked' => false], '8.5.11');

        $this->assertFalse($result['security_checked']);
        $this->assertArrayNotHasKey('security_update_available', $result);
    }

    public function test_outdated_package_flag_clears_once_live_reaches_the_fix(): void
    {
        $ecosystem = ['outdated' => ['packages' => [
            ['name' => 'acme/a', 'current' => '1.0.0', 'latest' => '2.0.0', 'security_update' => true, 'security_source' => 'osv', 'security_fixed_in' => ['osv' => '1.2.0', 'vendor' => null]],
            ['name' => 'acme/b', 'current' => '1.0.0', 'latest' => '2.0.0', 'security_update' => true, 'security_source' => 'vendor', 'security_fixed_in' => ['osv' => null, 'vendor' => '1.9.0']],
        ]]];

        $result = $this->invokeProtected('pruneOutdatedAgainstLive', $ecosystem, ['acme/a' => '1.2.0', 'acme/b' => '1.5.0']);

        $this->assertSame([false, true], array_column($result['outdated']['packages'], 'security_update'));
        $this->assertSame(1, $result['outdated']['security_updates_total']);
        $this->assertSame(1, $result['outdated']['vendor_security_updates_total']);
    }

    public function test_fixed_in_is_the_highest_of_each_advisorys_lowest_fix(): void
    {
        $audit = ['severities' => [
            'HIGH' => ['vulns' => [
                ['package' => 'acme/a', 'fix_available' => true, 'fixed_versions' => ['0.9.0', '1.2.0']],
                ['package' => 'acme/a', 'fix_available' => true, 'fixed_versions' => ['2.0.1', '1.3.5']],
                ['package' => 'acme/other', 'fix_available' => true, 'fixed_versions' => ['9.0.0']],
            ]],
        ]];

        $this->assertSame('1.3.5', $this->invokeProtected('osvFixedIn', 'acme/a', '1.1.0', $audit));

        $audit['severities']['HIGH']['vulns'][] = ['package' => 'acme/a', 'fix_available' => true, 'fixed_versions' => ['0.5.0']];
        $this->assertNull($this->invokeProtected('osvFixedIn', 'acme/a', '1.1.0', $audit));
    }

    public function test_summaries_keep_fixed_versions_per_package_but_not_git_commits(): void
    {
        $summary = $this->invokeProtected('summariseVuln', ['affected' => [
            ['package' => ['name' => 'acme/a'], 'ranges' => [
                ['type' => 'ECOSYSTEM', 'events' => [['introduced' => '0'], ['fixed' => 'v1.2.0']]],
                ['type' => 'GIT', 'events' => [['introduced' => '0'], ['fixed' => 'a1b2c3d']]],
            ]],
        ]]);

        $this->assertTrue($summary['fix_available']);
        $this->assertSame(['acme/a' => ['1.2.0']], $summary['fixed']);
    }

    protected function invokeProtected(string $method, ...$args)
    {
        $service    = new AuditService;
        $reflection = new ReflectionMethod($service, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($service, ...$args);
    }
}
