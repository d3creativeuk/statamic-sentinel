<?php

namespace D3Creative\Sentinel\Tests\Unit;

use D3Creative\Sentinel\Support\VersionLabel;
use D3Creative\Sentinel\Tests\TestCase;

/**
 * Version rows used to check "outdated" before "end of life". PHP's `latest`
 * spans every branch, so an EOL PHP always read as merely outdated, and the
 * widget printed only the latest version, in red, as if it were installed.
 */
class VersionLabelTest extends TestCase
{
    public function test_an_eol_version_with_an_update_shows_both(): void
    {
        $this->assertSame('8.0.30 → 8.5.7 (security fixes ended Nov 2023)', VersionLabel::text('8.0.30', '8.5.7', 'eol', false, '2023-11-26'));
    }

    /**
     * Audits cached before `security_ends` was stored have no date.
     */
    public function test_eol_without_a_stored_date_still_says_what_it_means(): void
    {
        $this->assertSame('8.0.30 → 8.5.7 (no security fixes)', VersionLabel::text('8.0.30', '8.5.7', 'eol'));
        $this->assertSame('8.0.30 → 8.5.7 (no security fixes)', VersionLabel::text('8.0.30', '8.5.7', 'eol', false, 'not a date'));
    }

    public function test_the_installed_version_is_always_shown(): void
    {
        $this->assertSame('6.0.0 → 6.5.0', VersionLabel::text('6.0.0', '6.5.0', 'outdated'));
        $this->assertSame('6.5.0', VersionLabel::text('6.5.0', '6.5.0', 'ok'));
        $this->assertSame('8.4.1', VersionLabel::text('8.4.1', null, 'active'));
    }

    public function test_eol_without_an_update(): void
    {
        $this->assertSame('11.2.0 (security fixes ended Feb 2026)', VersionLabel::text('11.2.0', '11.2.0', 'eol', false, '2026-02-01'));
    }

    public function test_a_security_update_is_named_only_when_an_update_exists(): void
    {
        $this->assertSame('11.0.0 → 13.0.0 (security update, no security fixes)', VersionLabel::text('11.0.0', '13.0.0', 'eol', true));
        $this->assertSame('13.0.0', VersionLabel::text('13.0.0', '13.0.0', 'active', true));
    }

    public function test_a_security_update_names_its_severity(): void
    {
        $this->assertSame('8.5.11 → 8.5.12 (critical security update)', VersionLabel::text('8.5.11', '8.5.12', 'active', true, null, 'CRITICAL'));
        $this->assertSame('8.5.11 → 8.5.12 (security update)', VersionLabel::text('8.5.11', '8.5.12', 'active', true, null, 'UNKNOWN'));
    }

    public function test_a_version_on_security_fixes_only_says_until_when(): void
    {
        $this->assertSame('12.40.0 → 13.46.0 (security fixes until Feb 2027)', VersionLabel::text('12.40.0', '13.46.0', 'security', false, '2027-02-01'));
        $this->assertSame('12.40.0 → 13.46.0 (security fixes only)', VersionLabel::text('12.40.0', '13.46.0', 'security'));
        $this->assertSame('8.3.30 → 8.6.0 (up to date on 8.3, security fixes until Dec 2027)', VersionLabel::text('8.3.30', '8.6.0', 'security', false, '2027-12-31', null, true));
    }

    public function test_the_widget_prefixes_eol(): void
    {
        $this->assertSame('EOL 8.1.34 → 8.6.0', VersionLabel::widget('8.1.34', '8.6.0', 'eol', '2025-12-31'));
        $this->assertSame('EOL Feb 2027 · 12.40.0 → 13.46.0', VersionLabel::widget('12.40.0', '13.46.0', 'security', '2027-02-01'));
        // Without a stored date there's nothing to say when.
        $this->assertSame('12.40.0 → 13.46.0', VersionLabel::widget('12.40.0', '13.46.0', 'security'));
        $this->assertSame('13.46.0', VersionLabel::widget('13.46.0', '13.46.0', 'active'));
    }

    public function test_php_on_its_branchs_last_patch_says_so(): void
    {
        $this->assertSame('8.5.13 → 8.6.0 (up to date on 8.5)', VersionLabel::text('8.5.13', '8.6.0', 'active', false, null, null, true));
    }
}
