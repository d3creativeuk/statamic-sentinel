<?php

namespace D3Creative\Sentinel\Tests\Unit;

use D3Creative\Sentinel\Services\AuditService;
use D3Creative\Sentinel\Tests\TestCase;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\RejectedPromise;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * php-src's advisories come from GitHub, which allows 60 unauthenticated
 * requests an hour. A rate limit or outage must keep the last list rather
 * than clear the flag, and a repeat scan should skip the download with a 304.
 */
class PhpAdvisoriesFetchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);

        // Statamic reads its own version from the host's composer.lock, which
        // the test app doesn't have.
        \Facades\Statamic\Version::shouldReceive('get')->andReturn('6.0.0');
    }

    protected function item(string $id, string $patched): array
    {
        return [
            'ghsa_id' => $id, 'cve_id' => null, 'severity' => 'critical', 'summary' => $id,
            'html_url' => "https://github.com/php/php-src/security/advisories/{$id}",
            'published_at' => '2026-10-21T12:00:00Z', 'withdrawn_at' => null,
            'vulnerabilities' => [['package' => ['ecosystem' => 'php', 'name' => 'php-src'], 'vulnerable_version_range' => "< {$patched}", 'patched_versions' => $patched]],
        ];
    }

    protected function fakePlatform(array $github): void
    {
        Http::fake(array_merge([
            'repo.packagist.org/*' => Http::response(['packages' => []]),
            'endoflife.date/*'     => Http::response([]),
        ], $github));
    }

    protected function fetch(): ?array
    {
        $service = new AuditService;
        $method  = new ReflectionMethod($service, 'fetchPlatformLatestVersions');
        $method->setAccessible(true);

        return $method->invoke($service)['php_advisories'];
    }

    protected function store(array $advisories, ?string $etag = 'W/"abc"'): void
    {
        Cache::forever(AuditService::PHP_ADVISORIES_CACHE_KEY, [
            'schema' => AuditService::PHP_ADVISORIES_SCHEMA, 'etag' => $etag, 'fetched_at' => 1, 'advisories' => $advisories,
        ]);
    }

    public function test_a_fetched_list_is_stored_with_its_etag_and_reused_on_a_304(): void
    {
        $this->fakePlatform(['api.github.com/*' => Http::sequence()
            ->push([$this->item('GHSA-aaaa-aaaa-aaaa', '8.5.12')], 200, ['ETag' => 'W/"v1"'])
            ->push('', 304)]);

        $first = $this->fetch();

        $this->assertSame('GHSA-aaaa-aaaa-aaaa', $first[0]['id']);
        $this->assertSame('W/"v1"', Cache::get(AuditService::PHP_ADVISORIES_CACHE_KEY)['etag']);

        $this->assertSame($first, $this->fetch());

        $github = Http::recorded(fn (Request $r) => str_contains($r->url(), 'api.github.com'))->pluck(0)->values();
        $this->assertFalse($github[0]->hasHeader('If-None-Match'));
        $this->assertSame(['W/"v1"'], $github[1]->header('If-None-Match'));
        $this->assertSame(['application/vnd.github+json'], $github[1]->header('Accept'));
        $this->assertSame(['2022-11-28'], $github[1]->header('X-GitHub-Api-Version'));
    }

    public static function failures(): array
    {
        return [
            'rate limit 403' => [fn () => Http::response(['message' => 'API rate limit exceeded'], 403)],
            'rate limit 429' => [fn () => Http::response('', 429)],
            'server error'   => [fn () => Http::response('', 502)],
            'not a list'     => [fn () => Http::response(['message' => 'Not Found'])],
            'no connection'  => [fn () => fn ($request) => new RejectedPromise(new ConnectException('refused', $request->toPsrRequest()))],
        ];
    }

    /**
     * @dataProvider failures
     */
    #[DataProvider('failures')]
    public function test_a_failed_fetch_keeps_the_stored_list(callable $response): void
    {
        $stored = [['id' => 'GHSA-kept', 'severity' => 'HIGH', 'fixed' => ['8.5' => '8.5.12']]];
        $this->store($stored);
        $this->fakePlatform(['api.github.com/*' => $response()]);

        $this->assertSame($stored, $this->fetch());
        $this->assertSame($stored, Cache::get(AuditService::PHP_ADVISORIES_CACHE_KEY)['advisories']);
    }

    public function test_a_failed_first_fetch_is_unchecked_not_clear(): void
    {
        $this->fakePlatform(['api.github.com/*' => Http::response('', 403)]);

        $this->assertNull($this->fetch());
    }

    public function test_the_audit_mirrored_on_disk_stands_in_after_a_cache_clear(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('local')->put(AuditService::DISK_PATH, json_encode(['php' => ['advisories' => [['id' => 'GHSA-disk']]]]));
        $this->fakePlatform(['api.github.com/*' => Http::response('', 503)]);

        $this->assertSame([['id' => 'GHSA-disk']], $this->fetch());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.github.com') && ! $r->hasHeader('If-None-Match'));
    }

    const NEXT_LINK = '<https://api.github.com/repositories/1/security-advisories?per_page=100&after=Y3Vy>; rel="next"';

    public function test_later_pages_are_followed(): void
    {
        $this->fakePlatform([
            'api.github.com/repositories/*' => Http::response([$this->item('GHSA-page-two0-0000', '8.4.27')]),
            'api.github.com/repos/*'        => Http::response([$this->item('GHSA-page-one0-0000', '8.5.12')], 200, ['Link' => self::NEXT_LINK]),
        ]);

        $this->assertSame(['GHSA-page-one0-0000', 'GHSA-page-two0-0000'], array_column($this->fetch(), 'id'));
    }

    public function test_a_failed_later_page_keeps_the_stored_list(): void
    {
        $this->store([['id' => 'GHSA-kept']]);
        $this->fakePlatform([
            'api.github.com/repositories/*' => Http::response('', 500),
            'api.github.com/repos/*'        => Http::response([$this->item('GHSA-page-one0-0000', '8.5.12')], 200, ['Link' => self::NEXT_LINK]),
        ]);

        $this->assertSame([['id' => 'GHSA-kept']], $this->fetch());
    }

    public function test_a_next_link_off_github_is_not_followed(): void
    {
        $this->fakePlatform(['api.github.com/*' => Http::response(
            [$this->item('GHSA-aaaa-aaaa-aaaa', '8.5.12')], 200, ['Link' => '<http://169.254.169.254/latest>; rel="next"']
        )]);

        $this->assertCount(1, $this->fetch());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '169.254'));
    }

    public function test_pages_stop_at_the_cap(): void
    {
        $this->fakePlatform(['api.github.com/*' => Http::response(
            [$this->item('GHSA-aaaa-aaaa-aaaa', '8.5.12')], 200, ['Link' => '<https://api.github.com/repositories/1/security-advisories?after=x>; rel="next"']
        )]);

        $this->fetch();

        $this->assertCount(AuditService::PHP_ADVISORIES_MAX_PAGES, Http::recorded(fn (Request $r) => str_contains($r->url(), 'api.github.com')));
    }

    public function test_turning_the_check_off_sends_nothing_to_github(): void
    {
        config(['statamic-sentinel.php_security_check' => false]);
        $this->fakePlatform(['api.github.com/*' => Http::response([])]);

        $this->assertNull($this->fetch());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'api.github.com'));
    }

    public function test_the_php_block_says_when_the_check_could_not_run(): void
    {
        $service = new AuditService;
        $method  = new ReflectionMethod($service, 'withPhpSecurity');
        $method->setAccessible(true);

        $this->assertSame(['version' => '8.5.11', 'security_checked' => false], $method->invoke($service, ['version' => '8.5.11'], null, '8.5.11'));

        $checked = $method->invoke($service, ['version' => '8.5.11'], [['id' => 'GHSA-x', 'severity' => 'CRITICAL', 'fixed' => ['8.5' => '8.5.12']]], '8.5.11');

        $this->assertTrue($checked['security_checked']);
        $this->assertTrue($checked['security_update_available']);
        $this->assertSame('CRITICAL', $checked['security_severity']);
        $this->assertCount(1, $checked['advisories']);
    }
}
