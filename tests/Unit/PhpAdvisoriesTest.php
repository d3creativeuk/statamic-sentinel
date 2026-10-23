<?php

namespace D3Creative\Sentinel\Tests\Unit;

use D3Creative\Sentinel\Support\PhpAdvisories;
use D3Creative\Sentinel\Tests\TestCase;

/**
 * PHP was only compared with the newest release, so a site one patch behind
 * PHP2Shell's fix read as a routine update. These fixtures follow the shape
 * of php-src's GitHub security advisories, including its untidy fields.
 */
class PhpAdvisoriesTest extends TestCase
{
    protected function advisory(string $id, ?string $severity, array $patched, array $extra = []): array
    {
        return array_merge([
            'ghsa_id'      => $id,
            'cve_id'       => null,
            'html_url'     => "https://github.com/php/php-src/security/advisories/{$id}",
            'summary'      => "Summary of {$id}",
            'severity'     => $severity,
            'state'        => 'published',
            'published_at' => '2026-10-21T12:00:00Z',
            'withdrawn_at' => null,
            'vulnerabilities' => array_map(fn ($v) => [
                'package'                  => ['ecosystem' => 'php', 'name' => 'php-src'],
                'vulnerable_version_range' => "< {$v}",
                'patched_versions'         => $v,
                'vulnerable_functions'     => [],
            ], $patched),
        ], $extra);
    }

    protected function php2shell(): array
    {
        return [
            $this->advisory('GHSA-w8hw-w9fx-j79w', 'critical', ['8.2.35', '8.3.36', '8.4.27', '8.5.12']),
            $this->advisory('GHSA-6wmf-4rv5-p3rp', 'critical', ['8.2.35', '8.3.36', '8.4.27', '8.5.12']),
        ];
    }

    protected function check(array $items, string $version): array
    {
        $compact = PhpAdvisories::compact($items);

        return PhpAdvisories::summarise(PhpAdvisories::affecting($compact, $version), $version);
    }

    public function test_a_site_one_patch_behind_php2shell_is_flagged_critical(): void
    {
        $result = $this->check($this->php2shell(), '8.5.11');

        $this->assertTrue($result['security_update_available']);
        $this->assertSame('CRITICAL', $result['security_severity']);
        $this->assertSame('8.5.12', $result['security_fixed_in']);
        $this->assertSame(['GHSA-w8hw-w9fx-j79w', 'GHSA-6wmf-4rv5-p3rp'], array_column($result['security_advisories'], 'id'));
        $this->assertSame('8.5.12', $result['security_advisories'][0]['fixed_in']);
    }

    public function test_the_fixed_version_is_clear(): void
    {
        $result = $this->check($this->php2shell(), '8.5.12');

        $this->assertFalse($result['security_update_available']);
        $this->assertNull($result['security_severity']);
        $this->assertNull($result['security_fixed_in']);
        $this->assertSame([], $result['security_advisories']);
    }

    public function test_each_branch_is_judged_on_its_own_fix(): void
    {
        $this->assertTrue($this->check($this->php2shell(), '8.4.26')['security_update_available']);
        $this->assertFalse($this->check($this->php2shell(), '8.4.27')['security_update_available']);
        $this->assertSame('8.4.27', $this->check($this->php2shell(), '8.4.26')['security_fixed_in']);
    }

    public function test_a_branch_the_advisory_does_not_cover_is_not_flagged(): void
    {
        // 8.1 is end of life, which is reported separately.
        $this->assertFalse($this->check($this->php2shell(), '8.1.30')['security_update_available']);
    }

    public function test_withdrawn_advisories_are_ignored(): void
    {
        $items = [$this->advisory('GHSA-aaaa-bbbb-cccc', 'high', ['8.5.12'], ['withdrawn_at' => '2026-10-22T00:00:00Z'])];

        $this->assertSame([], PhpAdvisories::compact($items));
        $this->assertFalse($this->check($items, '8.5.11')['security_update_available']);
    }

    public function test_a_missing_severity_maps_to_unknown(): void
    {
        $result = $this->check([$this->advisory('GHSA-aaaa-bbbb-cccc', null, ['8.5.12'])], '8.5.11');

        $this->assertSame('UNKNOWN', $result['security_severity']);
    }

    public function test_the_worst_severity_wins_and_the_highest_fix_is_needed(): void
    {
        $result = $this->check([
            $this->advisory('GHSA-low0-0000-0000', 'low', ['8.5.12']),
            $this->advisory('GHSA-high-0000-0000', 'high', ['8.5.10']),
            $this->advisory('GHSA-med0-0000-0000', 'medium', ['8.5.11']),
        ], '8.5.9');

        $this->assertSame('HIGH', $result['security_severity']);
        $this->assertSame('8.5.12', $result['security_fixed_in']);
        $this->assertSame(['GHSA-high-0000-0000', 'GHSA-med0-0000-0000', 'GHSA-low0-0000-0000'], array_column($result['security_advisories'], 'id'));
    }

    public function test_suffixed_versions_are_normalised(): void
    {
        $this->assertSame('8.5.11', PhpAdvisories::normalise('8.5.11-dev'));
        $this->assertSame('8.3.6', PhpAdvisories::normalise('8.3.6-1ubuntu1.2'));
        $this->assertNull(PhpAdvisories::normalise('8.5'));
        $this->assertTrue($this->check($this->php2shell(), '8.5.11-dev')['security_update_available']);
    }

    /**
     * The real feed: package names vary or are blank, patched_versions can
     * list several branches with stray spaces and a trailing dot, and the
     * range sometimes names a version that was never released.
     */
    public function test_untidy_vulnerability_entries_are_read_from_patched_versions(): void
    {
        $item = $this->advisory('GHSA-w8qr-v226-r27w', 'medium', [], ['vulnerabilities' => [
            ['package' => ['ecosystem' => '', 'name' => ''], 'vulnerable_version_range' => '8.2.0 - 8.2.19, 8.3.0 - 8.3.7', 'patched_versions' => '8.1.29, 8.2.20, 8.3.8.'],
            ['package' => ['ecosystem' => 'other', 'name' => 'ext-soap'], 'vulnerable_version_range' => '< 8.4.5', 'patched_versions' => ' 8.4.6'],
            ['package' => ['ecosystem' => 'php', 'name' => 'PHP'], 'vulnerable_version_range' => '< 8.5.3', 'patched_versions' => ''],
            ['package' => ['ecosystem' => 'php', 'name' => 'php'], 'vulnerable_version_range' => '8.0.12', 'patched_versions' => null],
        ]]);

        $this->assertSame(
            ['8.1' => '8.1.29', '8.2' => '8.2.20', '8.3' => '8.3.8', '8.4' => '8.4.6', '8.5' => '8.5.3'],
            PhpAdvisories::compact([$item])[0]['fixed']
        );
    }

    public function test_compact_keeps_only_what_the_audit_renders(): void
    {
        $item = $this->advisory('GHSA-w8hw-w9fx-j79w', 'critical', ['8.5.12'], ['cve_id' => 'CVE-2026-1', 'html_url' => 'javascript:alert(1)']);

        $this->assertSame([[
            'id'        => 'GHSA-w8hw-w9fx-j79w',
            'cve'       => 'CVE-2026-1',
            'severity'  => 'CRITICAL',
            'summary'   => 'Summary of GHSA-w8hw-w9fx-j79w',
            'url'       => null,
            'published' => '2026-10-21T12:00:00Z',
            'fixed'     => ['8.5' => '8.5.12'],
        ]], PhpAdvisories::compact([$item, 'not an advisory', ['ghsa_id' => 'GHSA-no-vulns']]));
    }

    public function test_distro_builds_soften_the_flag(): void
    {
        $result = $this->check($this->php2shell(), '8.3.6-1ubuntu1.2');

        $this->assertFalse($result['security_update_available']);
        $this->assertTrue($result['security_backport_possible']);
        $this->assertSame('CRITICAL', $result['security_severity']);
        $this->assertSame('8.3.36', $result['security_fixed_in']);
    }

    public function test_distro_builds_are_told_apart_from_sury_and_upstream(): void
    {
        $this->assertTrue(PhpAdvisories::isDistroBuild('8.3.6-1ubuntu1.2'));
        $this->assertTrue(PhpAdvisories::isDistroBuild('8.1.2-1ubuntu2.14'));
        $this->assertTrue(PhpAdvisories::isDistroBuild('8.2.29-1~deb12u1'));
        $this->assertTrue(PhpAdvisories::isDistroBuild('7.4.33-1+deb11u5'));

        $this->assertFalse(PhpAdvisories::isDistroBuild('8.3.12-1+ubuntu22.04.1+deb.sury.org+1'));
        $this->assertFalse(PhpAdvisories::isDistroBuild('8.3.12-1+0~20240927.43+debian12~1.gbpad3b8c'));
        $this->assertFalse(PhpAdvisories::isDistroBuild('8.3.12'));
        $this->assertFalse(PhpAdvisories::isDistroBuild('8.5.11-dev'));

        $this->assertTrue($this->check($this->php2shell(), '8.3.12-1+ubuntu22.04.1+deb.sury.org+1')['security_update_available']);
    }
}
