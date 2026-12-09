<?php

namespace D3Creative\Sentinel\Tests\Unit;

use Carbon\Carbon;
use D3Creative\Sentinel\Http\Controllers\FreezeController;
use D3Creative\Sentinel\Http\Controllers\SentinelController;
use D3Creative\Sentinel\Mail\FreezeCompletionMail;
use D3Creative\Sentinel\Mail\FreezeNotificationMail;
use D3Creative\Sentinel\Mail\SentinelMaintenanceReport;
use D3Creative\Sentinel\Mail\SentinelReport;
use D3Creative\Sentinel\Mail\SentinelUpdateReport;
use D3Creative\Sentinel\Services\MaintenanceReportBuilder;
use D3Creative\Sentinel\Services\UpdateReportBuilder;
use D3Creative\Sentinel\Tests\Support\RegistersViews;
use D3Creative\Sentinel\Tests\Support\ActsAsStatamicUser;
use D3Creative\Sentinel\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The test app never loaded the addon's views, so no test rendered an email
 * (SentOutcomeTest's send "passed" with a swallowed render error), and no
 * test checked that non-supers are refused by the CP endpoints.
 */
class EmailAndControllerAccessTest extends TestCase
{
    use RegistersViews, ActsAsStatamicUser;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array', 'app.url' => 'https://example.test']);
        Storage::fake('local');
        $this->registerViews();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_every_email_renders_with_current_data(): void
    {
        $freeze = [
            'id'                        => 'freeze_abc',
            'notify_at'                 => Carbon::now()->subDay()->toIso8601String(),
            'freeze_at'                 => Carbon::now()->toIso8601String(),
            'freeze_ends_at'            => Carbon::now()->addHours(3)->toIso8601String(),
            'expected_duration_minutes' => 90,
            'completed_at'              => Carbon::now()->addHours(2)->toIso8601String(),
            'recipients'                => ['editor@example.test'],
        ];

        $update = UpdateReportBuilder::build(
            ['recorded_at' => '2026-09-02T09:00:00Z', 'statamic' => '6.1.0', 'php' => '8.4.0', 'composer_packages' => ['a/a' => '2.0.0'], 'npm_packages' => ['x' => '1.1.0'], 'composer_vuln_packages' => []],
            ['recorded_at' => '2026-09-01T09:00:00Z', 'statamic' => '6.0.0', 'php' => '8.3.0', 'composer_packages' => ['a/a' => '1.0.0'], 'npm_packages' => ['x' => '1.0.0'], 'composer_vuln_packages' => ['a/a' => 1]]
        );

        // The Plan Summary's "In the last N months" counts from today.
        Carbon::setTestNow('2026-11-02');
        \Carbon\CarbonImmutable::setTestNow('2026-11-02');

        $maintenance = MaintenanceReportBuilder::build([
            ['recorded_at' => '2026-09-02T09:00:00Z', 'statamic' => '6.1.0', 'composer_packages' => ['a/a' => '2.0.0'], 'composer_vuln_packages' => []],
            ['recorded_at' => '2026-09-01T09:00:00Z', 'statamic' => '6.0.0', 'composer_packages' => ['a/a' => '1.0.0'], 'composer_vuln_packages' => ['a/a' => 1], 'composer_vuln_severities' => ['a/a' => 'HIGH']],
        ], ['plan_name' => 'Care Plan', 'start_date' => '2026-08-01']);

        $rendered = [
            'status'       => (new SentinelReport($this->audit()))->render(),
            'update'       => (new SentinelUpdateReport($update))->render(),
            'maintenance'  => (new SentinelMaintenanceReport($maintenance))->render(),
            'notification' => (new FreezeNotificationMail($freeze))->render(),
            'completion'   => (new FreezeCompletionMail($freeze))->render(),
        ];

        foreach ($rendered as $name => $html) {
            $this->assertStringContainsString('example.test', $html, $name);
            $this->assertMatchesRegularExpression('/(generated|sent) by .*\./s', $html, $name);
        }

        // The plan's name heads the report.
        $this->assertStringContainsString('>Care Plan summary</div>', $rendered['maintenance']);
        $this->assertStringContainsString('>Plan Summary</div>', (new SentinelMaintenanceReport(MaintenanceReportBuilder::build([], [])))->render());

        // The period from the plan start, rounded to the nearest month, and the updates by size.
        $this->assertStringContainsString('In the last 3 months example.test has received 2 updates (1 major, 1 minor), including 1 security update (1 high).', strip_tags($rendered['maintenance']));
        // With security issues, the pill is the whole row summary.
        $this->assertStringContainsString('1 security issue</span>', $rendered['status']);
        $this->assertStringNotContainsString('across 1 package', $rendered['status']);
        $this->assertStringNotContainsString('1 update available', $rendered['status']);

        $this->assertStringContainsString("Did you know?</strong> Your website isn't a single piece of software.", $rendered['status']);

        // No opening summary: the rows carry it, and repeating them above was
        // redundant. The context paragraph comes straight after the header.
        $this->assertMatchesRegularExpression('#<div style="padding:28px 32px;">\s*<div[^>]*><strong[^>]*>Did you know\?</strong>#', $rendered['status']);
        $this->assertStringNotContainsString('Your website is running Statamic', $rendered['status']);
        $this->assertStringNotContainsString('needs attention', $rendered['status']);

        // A failed update check says so instead of "Up to date".
        $failed = $this->audit();
        foreach (['composer', 'npm'] as $eco) {
            $failed[$eco] = array_merge($failed[$eco], ['status' => 'ok', 'total_vulns' => 0, 'counts' => [], 'severities' => [], 'by_package' => [], 'outdated' => ['total' => 0, 'packages' => [], 'error' => true]]);
        }
        $failedHtml = (new SentinelReport($failed))->render();
        $this->assertSame(2, substr_count($failedHtml, 'Update check failed'));

        // A security update trumps every other pill, even a major gap.
        $majorAudit = $this->audit();
        $majorAudit['statamic'] = ['current' => '5.73.2', 'latest' => '6.33.0', 'is_latest' => false, 'status' => 'outdated', 'security_update_available' => true, 'security_source' => 'osv'];
        $statamicRow = substr($majorHtml = (new SentinelReport($majorAudit))->render(), strpos($majorHtml, '>Statamic<'), 1500);
        $this->assertStringContainsString('5.73.2 → 6.33.0', $statamicRow);
        $this->assertMatchesRegularExpression('#>Security update</span>\s*</div>#', $statamicRow);
        $this->assertStringNotContainsString('>Major</span>', $statamicRow);
        $this->assertStringNotContainsString('update available', $statamicRow);

        // PHP compares against the newest release on any branch, and a new
        // X.Y branch counts as major.
        $phpAudit = $this->audit();
        $phpAudit['php'] = ['version' => '8.4.20', 'latest' => '8.5.10', 'status' => 'active', 'label' => 'Active Support'];
        $phpRow = substr($html = (new SentinelReport($phpAudit))->render(), strpos($html, '>PHP<'), 1500);
        $this->assertStringContainsString('8.4.20 → 8.5.10', $phpRow);
        $this->assertMatchesRegularExpression('#>Major</span>\s*<span[^>]*>update available</span>#', $phpRow);
        $this->assertStringNotContainsString('is also available', $phpRow);
        $this->assertStringNotContainsString('>Up to date</span>', $phpRow);

        // On the last patch of its own branch PHP is up to date, with the
        // newer branch still offered as a major update.
        $patched = $this->audit();
        $patched['php'] = ['version' => '8.5.13', 'latest' => '8.6.0', 'status' => 'active', 'label' => 'Active Support', 'branches' => [
            ['cycle' => '8.6', 'latest' => '8.6.0', 'support' => '2028-12-31', 'eol' => '2029-12-31'],
            ['cycle' => '8.5', 'latest' => '8.5.13', 'support' => '2027-12-31', 'eol' => '2028-12-31'],
        ]];
        $patchedRow = substr($html = (new SentinelReport($patched))->render(), strpos($html, '>PHP<'), 1500);
        $this->assertStringContainsString('8.5.13 → 8.6.0', $patchedRow);
        $this->assertMatchesRegularExpression('#>Up to date</span>\s*<span[^>]*>major update available</span>#', $patchedRow);
        $this->assertStringNotContainsString('>Major</span>', $patchedRow);

        // Behind on its own branch, it isn't, and the row points at that
        // branch's patch rather than the newer branch.
        $patched['php']['version'] = '8.5.12';
        $behindRow = substr($html = (new SentinelReport($patched))->render(), strpos($html, '>PHP<'), 1500);
        $this->assertStringNotContainsString('>Up to date</span>', $behindRow);
        $this->assertStringContainsString('8.5.12 → 8.5.13', $behindRow);
        $this->assertStringNotContainsString('8.6.0', $behindRow);
        $this->assertMatchesRegularExpression('#background:\#4f73b8;">Patch</span>\s*<span[^>]*>update available</span>#', $behindRow);
        $this->assertStringNotContainsString('ajor', $behindRow);

        // Nor is an end-of-life branch, whose last patch fixes nothing new.
        // It says when its security fixes ended, not "End of life".
        $patched['php'] = array_merge($patched['php'], ['version' => '8.1.34', 'status' => 'eol', 'security_ends' => '2025-12-31', 'branches' => [['cycle' => '8.1', 'latest' => '8.1.34', 'support' => '2023-11-25', 'eol' => '2025-12-31']]]);
        $eolRow = substr($html = (new SentinelReport($patched))->render(), strpos($html, '>PHP<'), 1500);
        $this->assertStringNotContainsString('>Up to date</span>', $eolRow);
        $this->assertMatchesRegularExpression('#background:\#dc2626;">Security fixes ended Dec 2025</span>\s*<span[^>]*>major update available</span>#', $eolRow);
        $this->assertStringNotContainsString('End of life', $eolRow);

        unset($patched['php']['security_ends']);
        $this->assertStringContainsString('>No security fixes</span>', (new SentinelReport($patched))->render());

        // A branch on security fixes only says until when, with the tier in
        // words beside it rather than a second pill.
        $securityOnly = $this->audit();
        $securityOnly['laravel'] = ['version' => '12.40.0', 'latest' => '13.46.0', 'status' => 'security', 'label' => 'Security Fixes Only', 'security_ends' => '2027-02-01'];
        $securityRow = substr($html = (new SentinelReport($securityOnly))->render(), strpos($html, '>Laravel<'), 1500);
        $this->assertMatchesRegularExpression('#>Security fixes until Feb 2027</span>\s*<span[^>]*>major update available</span>#', $securityRow);
        $this->assertStringNotContainsString('>Major</span>', $securityRow);

        // An audit cached before the date was stored still reads plainly.
        unset($securityOnly['laravel']['security_ends']);
        $this->assertStringContainsString('>Security fixes only</span>', (new SentinelReport($securityOnly))->render());

        // A patch is labelled as one, in the muted blue.
        $patch = $this->audit();
        $patch['php'] = ['version' => '8.5.10', 'latest' => '8.5.11', 'status' => 'active', 'label' => 'Active Support'];
        $patchRow = substr($html = (new SentinelReport($patch))->render(), strpos($html, '>PHP<'), 1500);
        $this->assertMatchesRegularExpression('#background:\#4f73b8;">Patch</span>\s*<span[^>]*>update available</span>#', $patchRow);

        // And a minor, in the stronger blue.
        $minor = $this->audit();
        $minor['laravel'] = ['version' => '13.30.0', 'latest' => '13.35.0', 'status' => 'active', 'label' => 'Active Support'];
        $minorRow = substr($html = (new SentinelReport($minor))->render(), strpos($html, '>Laravel<'), 1500);
        $this->assertMatchesRegularExpression('#background:\#2563eb;">Minor</span>\s*<span[^>]*>update available</span>#', $minorRow);

        // Platform versions sit beside the title, not in front of the pills,
        // with how many releases behind it is after them.
        $this->assertMatchesRegularExpression('/>Statamic<span[^>]*>6\.0\.0 → 6\.1\.0<\/span>\s*<span[^>]*>· 1 behind<\/span><\/div>/u', $rendered['status']);
        // None when it's current.
        $this->assertDoesNotMatchRegularExpression('/>Laravel<span[^>]*>[^<]*<\/span><span[^>]*>·/u', $rendered['status']);

        // The update report takes the count from the current audit, and only
        // for the version the row ends at.
        $audit = ['statamic' => ['current' => '6.1.0', 'releases_behind' => 4], 'laravel' => ['version' => '13.0.0', 'releases_behind' => 0], 'php' => ['version' => '8.4.1', 'releases_behind' => 9]];
        $behindHtml = (new SentinelUpdateReport(UpdateReportBuilder::withBehind($update, $audit)))->render();
        $this->assertMatchesRegularExpression('#>6\.1\.0</strong></span><span[^>]*>· 4 behind</span></div>#u', $behindHtml);
        $this->assertStringNotContainsString('9 behind', $behindHtml);
        $this->assertStringNotContainsString('behind', $rendered['update']);
        $this->assertStringContainsString('1 hour 30 minutes', $rendered['notification']);
    }

    /**
     * PHP2Shell: a site one patch behind read "Patch, update available".
     * The PHP row now shows the security update, the fix on the installed
     * branch and its severity.
     */
    public function test_a_php_security_update_shows_its_fix_and_severity(): void
    {
        $audit = $this->audit();
        $audit['statamic'] = ['current' => '6.1.0', 'latest' => '6.1.0', 'is_latest' => true, 'status' => 'ok'];
        $audit['license']  = ['supported' => true, 'status' => 'ok'];
        foreach (['composer', 'npm'] as $eco) {
            $audit[$eco] = ['status' => 'ok', 'total_vulns' => 0, 'counts' => [], 'severities' => [], 'by_package' => [], 'outdated' => ['total' => 0, 'packages' => []]];
        }
        $audit['php'] = [
            'version' => '8.4.26', 'latest' => '8.5.12', 'is_latest' => false, 'status' => 'active', 'label' => 'Active Support',
            'security_checked' => true, 'security_update_available' => true, 'security_backport_possible' => false,
            'security_severity' => 'CRITICAL', 'security_fixed_in' => '8.4.27',
            'security_advisories' => [['id' => 'GHSA-w8hw-w9fx-j79w', 'cve' => null, 'severity' => 'CRITICAL', 'summary' => 'RCE', 'url' => null, 'fixed_in' => '8.4.27']],
            'advisories' => [],
        ];

        $html = (new SentinelReport($audit))->render();

        // The row points at the fix on the installed branch, not the newest branch.
        $phpRow = substr($html, strpos($html, '>PHP<'), 1500);
        // The severity is in the pill, not on the version line.
        $this->assertMatchesRegularExpression('#>PHP<span[^>]*>8\.4\.26 → 8\.4\.27</span>#u', $phpRow);
        $this->assertMatchesRegularExpression('#>Critical security update</span>\s*</div>#', $phpRow);

        $medium = $audit;
        $medium['php']['security_severity'] = 'MEDIUM';
        $this->assertStringContainsString('>Medium security update</span>', (new SentinelReport($medium))->render());

        // Without a severity the pill stays plain.
        $unrated = $audit;
        unset($unrated['php']['security_severity']);
        $this->assertMatchesRegularExpression('#>Security update</span>\s*</div>#', (new SentinelReport($unrated))->render());

        // A distro build may already have the fix, so no red flag.
        $distro = $audit;
        $distro['php']['security_update_available']  = false;
        $distro['php']['security_backport_possible'] = true;
        $distroHtml = (new SentinelReport($distro))->render();
        $distroRow = substr($distroHtml, strpos($distroHtml, '>PHP<'), 1500);
        $this->assertStringContainsString('>Check with host</span>', $distroRow);
        $this->assertStringNotContainsString('>Security update</span>', $distroRow);
        $this->assertStringContainsString('your host may have backported this critical security fix</span>', $distroRow);
        $this->assertStringNotContainsString(', critical', $distroRow);
    }

    /**
     * Cached audits and freeze records written by older versions lack newer
     * keys; the emails must still render.
     */
    public function test_emails_render_with_minimal_older_data(): void
    {
        $audit = $this->audit();
        unset($audit['license'], $audit['composer']['outdated'], $audit['npm']['by_package'], $audit['statamic']['security_source']);

        $this->assertNotSame('', (new SentinelReport($audit))->render());
        $this->assertNotSame('', (new FreezeNotificationMail(['freeze_at' => Carbon::now()->toIso8601String()]))->render());
        $this->assertNotSame('', (new FreezeCompletionMail(['freeze_at' => Carbon::now()->toIso8601String()]))->render());
        $this->assertNotSame('', (new SentinelMaintenanceReport(MaintenanceReportBuilder::build([], [])))->render());
    }

    public function test_every_controller_endpoint_refuses_non_supers(): void
    {
        $this->actingAsStatamicUser(false);

        foreach ([SentinelController::class, FreezeController::class] as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->class !== $class || $method->isConstructor()) {
                    continue;
                }

                try {
                    $this->app->call([$this->app->make($class), $method->name], ['request' => Request::create('/'), 'id' => 'abcdefghijklmnop']);
                    $this->fail("{$class}::{$method->name} did not refuse a non-super.");
                } catch (HttpException $e) {
                    $this->assertSame(403, $e->getStatusCode(), "{$class}::{$method->name}");
                }
            }
        }
    }

    /**
     * On database-user sites auth()->user() is the host's Eloquent model. A
     * query scope named isSuper made `$model->isSuper()` return a truthy
     * Builder, so a truthy guard let any CP user through.
     */
    public function test_a_host_model_scope_named_is_super_does_not_open_the_endpoints(): void
    {
        $this->actingAsStatamicUser(false, 'editor@example.test', \D3Creative\Sentinel\Tests\Support\ScopedHostEloquentUser::class);

        foreach ([SentinelController::class, FreezeController::class] as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->class !== $class || $method->isConstructor()) {
                    continue;
                }

                try {
                    $this->app->call([$this->app->make($class), $method->name], ['request' => Request::create('/'), 'id' => 'abcdefghijklmnop']);
                    $this->fail("{$class}::{$method->name} let a non-super through.");
                } catch (HttpException $e) {
                    $this->assertSame(403, $e->getStatusCode(), "{$class}::{$method->name}");
                }
            }
        }
    }

    public function test_freeze_schedule_rejects_array_input_without_a_500(): void
    {
        $this->actingAsStatamicUser(true);

        $response = $this->app->call([$this->app->make(FreezeController::class), 'schedule'], [
            'request' => Request::create('/', 'POST', ['email' => ['a@example.test'], 'notify_at' => ['x'], 'freeze_at' => ['y']]),
        ]);

        $this->assertSame(422, $response->getStatusCode());
    }

    protected function audit(): array
    {
        $eco = [
            'status'         => 'vulnerable',
            'total_packages' => 10,
            'total_vulns'    => 1,
            'counts'         => ['CRITICAL' => 0, 'HIGH' => 1, 'MEDIUM' => 0, 'LOW' => 0, 'UNKNOWN' => 0],
            'severities'     => ['HIGH' => ['count' => 1, 'packages' => ['a/a'], 'vulns' => [['id' => 'GHSA-1', 'cve' => 'CVE-2026-1', 'severity' => 'HIGH', 'package' => 'a/a', 'summary' => 'Bad', 'fix_available' => true, 'url' => 'https://osv.dev/vulnerability/GHSA-1']]]],
            'by_package'     => [['name' => 'a/a', 'highest' => 'HIGH', 'count' => 1, 'vulns' => []]],
            'outdated'       => ['total' => 1, 'security_updates_total' => 1, 'packages' => [['name' => 'a/a', 'current' => '1.0.0', 'latest' => '2.0.0', 'security_update' => true, 'security_source' => 'osv']]],
        ];

        return [
            'statamic'   => ['current' => '6.0.0', 'latest' => '6.1.0', 'is_latest' => false, 'status' => 'outdated', 'security_update_available' => true, 'security_source' => 'osv', 'releases_behind' => 1],
            'laravel'    => ['version' => '13.0.0', 'latest' => '13.0.0', 'is_latest' => true, 'status' => 'active', 'label' => 'Active Support', 'security_update_available' => false],
            'php'        => ['version' => '8.1.0', 'latest' => '8.5.0', 'is_latest' => false, 'status' => 'eol', 'label' => 'End of Life'],
            'license'    => ['supported' => true, 'status' => 'renewal'],
            'composer'   => $eco,
            'npm'        => $eco,
            'audited_at' => '17 Sep 2026, 09:00',
        ];
    }
}
