<?php

namespace D3Creative\Sentinel\Tests\Unit;

use D3Creative\Sentinel\Http\Controllers\SentinelController;
use D3Creative\Sentinel\Services\SentMailService;
use D3Creative\Sentinel\Services\UpdateReportBuilder;
use D3Creative\Sentinel\Tests\TestCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Mockery;
use ReflectionMethod;

class MailAndControllerTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    /**
     * `email[]=...` or a JSON null used to hit a string type hint and 500.
     */
    public function test_recipient_input_of_the_wrong_type_is_a_validation_error_not_a_500(): void
    {
        $this->assertSame(422, $this->recipients(null)->getStatusCode());
        $this->assertSame(422, $this->recipients(['nested' => ['x']])->getStatusCode());
        $this->assertSame(['a@example.com', 'b@example.com'], $this->recipients(['a@example.com', 'b@example.com']));
        $this->assertSame(['a@example.com', 'b@example.com'], $this->recipients('a@example.com, b@example.com, a@example.com'));
    }

    public function test_the_invalid_address_message_names_the_address(): void
    {
        $response = $this->recipients('good@example.com, not-an-email');

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame('Invalid address: not-an-email', $response->getData(true)['message']);
    }

    public function test_a_failed_index_write_removes_the_html_snapshot(): void
    {
        Storage::fake('local');

        $service = Mockery::mock(SentMailService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('writeIndex')->andThrow(new \RuntimeException('disk full'));

        $this->assertNull($service->record(SentMailService::KIND_STATUS, ['a@example.com'], SentMailService::TRIGGER_MANUAL, SentMailService::OUTCOME_SENT, '<html></html>'));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /**
     * A forced resend replays an older report; it used to be dated today.
     */
    public function test_the_update_report_is_dated_by_its_snapshot(): void
    {
        $this->app['view']->addNamespace('statamic-sentinel', __DIR__ . '/../../resources/views');

        $report = UpdateReportBuilder::build(
            ['recorded_at' => '2026-08-03T14:05:00+00:00', 'statamic' => '6.1.0', 'composer_packages' => ['a/a' => '2.0.0']],
            ['recorded_at' => '2026-08-01T09:00:00+00:00', 'statamic' => '6.0.0', 'composer_packages' => ['a/a' => '1.0.0']]
        );

        $html = (string) view('statamic-sentinel::emails.update-report', [
            'report' => $report, 'host' => 'example.test', 'hosts' => ['example.test'], 'preheader' => 'Update',
        ]);

        $this->assertStringContainsString('3 Aug 2026, 14:05', $html);
    }

    /**
     * The opening said only "Your Statamic website has been updated." It now
     * says how many packages moved, by how much, and which platforms.
     */
    public function test_the_update_report_opening_counts_updates_by_tier(): void
    {
        $this->app['view']->addNamespace('statamic-sentinel', __DIR__ . '/../../resources/views');

        $before = ['recorded_at' => '2026-10-01T09:00:00+00:00', 'statamic' => '6.35.0', 'laravel' => '13.34.0',
            'composer_packages' => ['statamic/cms' => '6.35.0', 'laravel/framework' => '13.34.0', 'acme/big' => '1.4.0', 'acme/branch' => 'dev-main', 'acme/gone' => '1.0.0'],
            'npm_packages'      => ['vite' => 'v8.3.4', 'axios' => '1.20.0', 'alpinejs' => '3.17.4', 'tailwindcss' => '3.4.0']];
        $after  = ['recorded_at' => '2026-11-01T09:00:00+00:00', 'statamic' => '6.36.0', 'laravel' => '13.37.0',
            'composer_packages' => ['statamic/cms' => '6.36.0', 'laravel/framework' => '13.37.0', 'acme/big' => '2.0.0', 'acme/branch' => 'dev-main#abc', 'acme/new' => '1.0.0'],
            'npm_packages'      => ['vite' => 'v8.3.5', 'axios' => '1.21.0', 'alpinejs' => '3.17.5', 'tailwindcss' => '4.0.0']];

        $html = (string) view('statamic-sentinel::emails.update-report', [
            'report' => UpdateReportBuilder::build($after, $before), 'host' => 'example.test', 'hosts' => ['example.test'], 'preheader' => 'Update',
        ]);

        // Added and removed packages aren't updates; a branch install has no tier.
        $this->assertStringContainsString('4 npm packages (1 major, 1 minor, 2 patch) and 4 Composer packages (1 major, 2 minor) updated since the last report, including Statamic 6.35.0 → 6.36.0 and Laravel 13.34.0 → 13.37.0.', $html);

        $npmOnly = UpdateReportBuilder::build(
            ['npm_packages' => ['vite' => '8.3.5']] + $before,
            ['npm_packages' => ['vite' => '8.3.4']] + $before
        );
        $html = (string) view('statamic-sentinel::emails.update-report', ['report' => $npmOnly, 'host' => 'example.test', 'hosts' => ['example.test'], 'preheader' => 'Update']);
        $this->assertStringContainsString('1 npm package (1 patch) updated since the last report.</div>', $html);

        $none = UpdateReportBuilder::build($before, $before);
        $html = (string) view('statamic-sentinel::emails.update-report', ['report' => $none, 'host' => 'example.test', 'hosts' => ['example.test'], 'preheader' => 'Update']);
        $this->assertStringNotContainsString('updated since the last report', $html);
    }

    /**
     * Updating PHP past a php-src advisory's fix is a security fix, not a
     * routine update, and the report says so.
     */
    public function test_a_cleared_php_security_flag_reads_as_a_security_fix(): void
    {
        $this->app['view']->addNamespace('statamic-sentinel', __DIR__ . '/../../resources/views');

        $before = ['recorded_at' => '2026-10-22T09:00:00+00:00', 'php' => '8.5.11', 'php_security' => 'CRITICAL'];
        $after  = ['recorded_at' => '2026-10-23T09:00:00+00:00', 'php' => '8.5.12', 'php_security' => null];

        $report = UpdateReportBuilder::build($after, $before);

        $this->assertTrue($report['platform']['php']['security_fixed']);
        $this->assertTrue($report['has_changes']);

        $html = (string) view('statamic-sentinel::emails.update-report', [
            'report' => $report, 'host' => 'example.test', 'hosts' => ['example.test'], 'preheader' => 'Update',
        ]);
        $phpRow = substr($html, strpos($html, '>PHP<'));
        $phpRow = substr($phpRow, 0, strpos($phpRow, '</table>'));

        $this->assertMatchesRegularExpression('#<img src="data:image/png;base64,[^"]+"[^>]*><span>Security update applied</span>#', $phpRow);
        $this->assertStringNotContainsString('>Updated</span>', $phpRow);

        // A fix with no version change (the advisory narrowed) still counts.
        $this->assertTrue(UpdateReportBuilder::build(['php' => '8.5.11', 'php_security' => null], $before)['has_changes']);

        // Snapshots without the key (before the check, or with it off) don't.
        $this->assertFalse(UpdateReportBuilder::build(['php' => '8.5.11'], $before)['platform']['php']['security_fixed']);
        $this->assertFalse(UpdateReportBuilder::build(['php' => '8.5.11', 'php_security' => null], ['php' => '8.5.11'])['has_changes']);
    }

    /**
     * An update that crossed a Statamic security release read only "Updated".
     * The row now says the security update was applied, whether a scan saw
     * the advisory before the update or only the marketplace flags it.
     */
    public function test_a_statamic_security_update_is_marked_applied(): void
    {
        $this->app['view']->addNamespace('statamic-sentinel', __DIR__ . '/../../resources/views');

        $before = ['recorded_at' => '2026-12-01T09:00:00+00:00', 'statamic' => '6.44.1', 'laravel' => '13.45.0',
            'composer_packages' => ['statamic/cms' => '6.44.1', 'laravel/framework' => '13.45.0'], 'composer_vuln_packages' => []];
        $after  = ['recorded_at' => '2026-12-14T07:24:00+00:00', 'statamic' => '6.44.3', 'laravel' => '13.46.0',
            'composer_packages' => ['statamic/cms' => '6.44.3', 'laravel/framework' => '13.46.0'], 'composer_vuln_packages' => []];

        // A scan saw the advisory before the update, and the update cleared it.
        $osv = UpdateReportBuilder::build($after, ['composer_vuln_packages' => ['statamic/cms' => 1]] + $before);
        $this->assertTrue($osv['platform']['statamic']['security_update']);
        $this->assertFalse($osv['platform']['laravel']['security_update']);

        // No scan saw it: the marketplace flags a release in (from, to].
        $report = UpdateReportBuilder::build($after, $before);
        $this->assertFalse($report['platform']['statamic']['security_update']);

        $flagged = fn (array $releases, ?array $r = null) => UpdateReportBuilder::withAudit($r ?? $report, ['statamic' => ['current' => '6.44.3', 'security_releases' => $releases]]);

        $this->assertTrue($flagged(['6.44.2'])['platform']['statamic']['security_update']);
        $this->assertTrue($flagged(['6.44.3'])['platform']['statamic']['security_update']);
        $this->assertFalse($flagged(['6.44.1', '6.44.4'])['platform']['statamic']['security_update']);
        $this->assertFalse($flagged([])['platform']['statamic']['security_update']);
        $this->assertSame($report, UpdateReportBuilder::withSecurityReleases($report, ['statamic' => ['current' => '6.44.3']]));

        // An unchanged version or a branch install isn't a security update.
        $this->assertFalse($flagged(['6.44.2'], UpdateReportBuilder::build($after, $after))['platform']['statamic']['security_update']);
        $branch = UpdateReportBuilder::build(['statamic' => '6.x-dev'] + $after, $before);
        $this->assertFalse($flagged(['6.44.2'], $branch)['platform']['statamic']['security_update']);

        // The package list marks statamic/cms too.
        $marked = $flagged(['6.44.2']);
        $this->assertTrue(collect($marked['composer']['updated'])->firstWhere('name', 'statamic/cms')['security']);
        $this->assertArrayNotHasKey('security', collect($marked['composer']['updated'])->firstWhere('name', 'laravel/framework'));

        $html = (string) view('statamic-sentinel::emails.update-report', [
            'report' => $marked, 'host' => 'example.test', 'hosts' => ['example.test'], 'preheader' => 'Update',
        ]);
        $statamicRow = substr($html, strpos($html, 'Statamic<span'), 2500);

        // The tick replaces the "Updated" pill, which it implies.
        $statamicRow = substr($statamicRow, 0, strpos($statamicRow, '</table>'));
        $this->assertMatchesRegularExpression('#<span[^>]*color:\#047857[^>]*><img src="data:image/png;base64,[^"]+"[^>]*><span>Security update applied</span></span>#', $statamicRow);
        $this->assertStringNotContainsString('>Updated</span>', $statamicRow);
        $this->assertSame(1, substr_count($html, 'Security update applied'));
        $laravelRow = substr($html, strpos($html, '>Laravel<'), 1500);
        $this->assertStringContainsString('>Updated</span>', $laravelRow);

        // Sent with both rows flagged, the tick is attached once.
        $both = $osv;
        $both['platform']['laravel']['security_update'] = true;
        $email = new \Symfony\Component\Mime\Email;
        $sent  = (string) view('statamic-sentinel::emails.update-report', [
            'report' => $both, 'host' => 'example.test', 'hosts' => ['example.test'], 'preheader' => 'Update', 'message' => new \Illuminate\Mail\Message($email),
        ]);
        $this->assertSame(2, substr_count($sent, 'Security update applied'));
        $this->assertCount(2, $email->getAttachments()); // the Statamic logo and the tick
    }

    protected function recipients($input)
    {
        $method = new ReflectionMethod(SentinelController::class, 'validateRecipientsInput');
        $method->setAccessible(true);

        return $method->invoke(new SentinelController, $input);
    }
}
