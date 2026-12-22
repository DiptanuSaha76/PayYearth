<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforcePortalHost;
use App\Http\Middleware\SetDeploymentBasePath;
use App\Http\Middleware\TrustConfiguredProxies;
use App\Models\User;
use App\Support\Domains;
use App\Support\TrustedProxyConfiguration;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Tests\Concerns\SeparatesPortalHosts;
use Tests\TestCase;

/**
 * The production topology confirmed by AIC Cloud: one proxy (10.10.10.1) that
 * keeps the Host header and sends clean X-Forwarded-For/-Host/-Proto headers,
 * plus a public port on which clients reach Nginx without that proxy.
 */
class TrustedHostAndProxyTest extends TestCase
{
    use RefreshDatabase, SeparatesPortalHosts;

    private const PROXY = '10.10.10.1';

    private const CLIENT = '198.51.100.21';

    private const DIRECT = '203.0.113.9';

    protected function portalEnvironment(): array
    {
        return [
            'APP_URL' => 'https://yrtpay.in',
            'PAYYEARTH_MAIN_DOMAIN' => 'yrtpay.in',
            'PAYYEARTH_WWW_DOMAIN' => 'www.yrtpay.in',
            'PAYYEARTH_API_DOMAIN' => 'api.yrtpay.in',
            'PAYYEARTH_MERCHANT_DOMAIN' => 'merchant.yrtpay.in',
            'PAYYEARTH_OPS_DOMAIN' => 'ops.yrtpay.in',
            'PAYYEARTH_CHECKOUT_DOMAIN' => 'checkout.yrtpay.in',
            'PAYYEARTH_DOCS_DOMAIN' => 'docs.yrtpay.in',
            'TRUSTED_PROXIES' => self::PROXY,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (config('domains.hosts') as $host) {
            Route::middleware('web')->domain($host)->get('/_inspect', fn (Request $request) => response()->json([
                'ip' => $request->ip(),
                'secure' => $request->isSecure(),
                'host' => $request->getHost(),
                'port' => $request->getPort(),
                'portal' => Domains::current(),
                'url' => $request->url(),
            ]));
        }
    }

    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        parent::tearDown();
    }

    /** A plain-http request as PHP-FPM receives it from Nginx on port 8080. */
    private function send(string $host, string $path, string $remote, array $forwarded = [], string $method = 'GET', array $body = []): TestResponse
    {
        $server = ['REMOTE_ADDR' => $remote, 'HTTP_HOST' => $host, 'REQUEST_URI' => $path, 'QUERY_STRING' => (string) parse_url($path, PHP_URL_QUERY), 'REQUEST_METHOD' => $method, 'SERVER_PORT' => '8080', 'SERVER_NAME' => 'yrtpay.in', 'HTTP_ACCEPT' => 'text/html'];
        foreach ($forwarded as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return TestResponse::fromBaseResponse($this->app->make(Kernel::class)->handle(new Request([], $body, [], [], [], $server)));
    }

    /** What AIC sends for a visitor of $host. */
    private function viaAic(string $host, string $path = '/_inspect', array $override = [], string $method = 'GET', array $body = []): TestResponse
    {
        return $this->send($host, $path, self::PROXY, $override + [
            'X-Forwarded-For' => self::CLIENT, 'X-Real-IP' => self::CLIENT, 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => $host,
        ], $method, $body);
    }

    public static function portals(): array
    {
        return [
            'main' => ['yrtpay.in', 'main'], 'api' => ['api.yrtpay.in', 'api'], 'merchant' => ['merchant.yrtpay.in', 'merchant'],
            'ops' => ['ops.yrtpay.in', 'ops'], 'checkout' => ['checkout.yrtpay.in', 'checkout'], 'docs' => ['docs.yrtpay.in', 'docs'],
        ];
    }

    // ── Trusted proxy ────────────────────────────────────────────────────────

    #[DataProvider('portals')]
    public function test_aic_proxy_supplies_client_ip_https_and_host(string $host, string $portal): void
    {
        $this->viaAic($host)->assertOk()->assertExactJson([
            'ip' => self::CLIENT, 'secure' => true, 'host' => $host, 'port' => 443, 'portal' => $portal, 'url' => "https://{$host}/_inspect",
        ])->assertHeader('Strict-Transport-Security');
    }

    #[DataProvider('portals')]
    public function test_direct_clients_cannot_spoof_forwarded_headers(string $host, string $portal): void
    {
        $spoofed = ['X-Forwarded-For' => '10.10.10.1', 'X-Real-IP' => '10.10.10.1', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'ops.yrtpay.in', 'Forwarded' => 'for=10.10.10.1;host=ops.yrtpay.in;proto=https', 'X-Forwarded-Port' => '443'];

        $this->send($host, '/_inspect', self::DIRECT, $spoofed)->assertOk()
            ->assertJsonPath('ip', self::DIRECT)
            ->assertJsonPath('secure', false)
            ->assertJsonPath('host', $host)
            ->assertJsonPath('portal', $portal)
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_only_the_exact_proxy_address_is_trusted(): void
    {
        foreach (['10.10.10.2', '10.10.10.0', '10.10.10.254', '10.10.1.1', '127.0.0.1', '192.168.1.1', '::ffff:10.10.10.2'] as $neighbour) {
            $this->send('merchant.yrtpay.in', '/_inspect', $neighbour, ['X-Forwarded-For' => self::CLIENT, 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'ops.yrtpay.in'])
                ->assertOk()->assertJsonPath('ip', $neighbour)->assertJsonPath('secure', false)->assertJsonPath('host', 'merchant.yrtpay.in');
        }
    }

    public function test_headers_aic_does_not_send_are_never_trusted(): void
    {
        $this->viaAic('merchant.yrtpay.in', '/_inspect', ['Forwarded' => 'for=192.0.2.1;host=ops.yrtpay.in;proto=http', 'X-Forwarded-Port' => '9999', 'X-Forwarded-Prefix' => '/evil'])
            ->assertOk()->assertJsonPath('ip', self::CLIENT)->assertJsonPath('port', 443)->assertJsonPath('url', 'https://merchant.yrtpay.in/_inspect');
    }

    public function test_invalid_or_wildcard_proxy_configuration_is_rejected(): void
    {
        foreach (['*', '**', '10.10.10.1,*', '0.0.0.0/0', '10.10.10.*', 'PRIVATE_SUBNETS', 'private_ranges', 'REMOTE_ADDR', 'yrtpay.in', '10.10.10.1;10.10.10.2'] as $value) {
            try {
                TrustedProxyConfiguration::addresses($value);
                $this->fail("'{$value}' was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
            config(['proxy.trusted_proxies' => $value]);
            $this->viaAic('merchant.yrtpay.in')->assertStatus(500);
        }
        $this->assertSame([self::PROXY], TrustedProxyConfiguration::addresses(self::PROXY));
    }

    public function test_check_command_reports_the_proxy_and_rejects_a_bad_one(): void
    {
        $this->assertSame(0, Artisan::call('payyearth:domains'));
        $this->assertStringContainsString('Trusted proxies: 10.10.10.1', Artisan::output());
        config(['proxy.trusted_proxies' => '*']);
        $this->expectException(InvalidArgumentException::class);
        Artisan::call('payyearth:domains');
    }

    public function test_rate_limits_are_per_visitor_behind_the_proxy(): void
    {
        for ($i = 0; $i < 40; $i++) {
            $this->assertNotSame(429, $this->viaAic('checkout.yrtpay.in', '/pay/NONE/status')->status());
        }
        $this->viaAic('checkout.yrtpay.in', '/pay/NONE/status')->assertStatus(429);
        // Another visitor behind the same proxy has a full allowance of their own.
        $this->viaAic('checkout.yrtpay.in', '/pay/NONE/status', ['X-Forwarded-For' => '198.51.100.22'])->assertNotFound();
        // A direct client cannot escape its own limit by rotating the header.
        for ($i = 0; $i < 41; $i++) {
            $last = $this->send('checkout.yrtpay.in', '/pay/NONE/status', self::DIRECT, ['X-Forwarded-For' => "192.0.2.{$i}"]);
        }
        $last->assertStatus(429);
    }

    // ── Trusted hosts ────────────────────────────────────────────────────────

    public function test_all_seven_hostnames_are_accepted_and_nothing_else_is_configured(): void
    {
        $hosts = ['yrtpay.in', 'www.yrtpay.in', 'api.yrtpay.in', 'merchant.yrtpay.in', 'ops.yrtpay.in', 'checkout.yrtpay.in', 'docs.yrtpay.in'];
        $this->assertSame($hosts, array_values(config('domains.hosts')));
        $this->assertSame(array_map(fn ($host) => '^'.preg_quote($host).'$', $hosts), Domains::trustedHostPatterns());

        $this->viaAic('yrtpay.in', '/')->assertOk();
        $this->viaAic('www.yrtpay.in', '/docs?a=1&b=%2Fx')->assertStatus(308)->assertHeader('Location', 'https://yrtpay.in/docs?a=1&b=%2Fx');
        $this->viaAic('api.yrtpay.in', '/v1/accounts')->assertUnauthorized();
        $this->viaAic('merchant.yrtpay.in', '/login')->assertOk();
        $this->viaAic('ops.yrtpay.in', '/login')->assertOk()->assertSee('Administrators only');
        $this->viaAic('checkout.yrtpay.in', '/up')->assertOk();
        $this->viaAic('docs.yrtpay.in', '/')->assertOk();
    }

    public function test_portals_stay_separate_behind_the_proxy(): void
    {
        foreach ([
            ['api.yrtpay.in', '/login'], ['api.yrtpay.in', '/pay/X'], ['merchant.yrtpay.in', '/admin/merchants'], ['merchant.yrtpay.in', '/v1/accounts'],
            ['ops.yrtpay.in', '/dashboard'], ['ops.yrtpay.in', '/pay/X'], ['checkout.yrtpay.in', '/login'], ['checkout.yrtpay.in', '/admin/orders'],
            ['docs.yrtpay.in', '/login'], ['docs.yrtpay.in', '/v1/accounts'], ['yrtpay.in', '/admin/merchants'],
        ] as [$host, $path]) {
            $this->viaAic($host, $path)->assertNotFound();
        }
    }

    #[DataProvider('unknownHosts')]
    public function test_unknown_hosts_and_unlisted_subdomains_are_rejected(string $host): void
    {
        $admin = User::create(['name' => 'Asha', 'email' => 'asha@example.com', 'password' => 'password12345']);
        $admin->forceFill(['role' => 'admin'])->save();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        foreach (['/', '/up', '/login', '/admin/merchants', '/v1/accounts'] as $path) {
            $proxied = $this->viaAic($host, $path)->assertNotFound();
            $this->assertSame('Not Found', $proxied->getContent());
            // An official name in X-Forwarded-Host does not rescue an unknown Host …
            $this->viaAic($host, $path, ['X-Forwarded-Host' => 'ops.yrtpay.in'])->assertNotFound();
            // … and neither does it for a client that bypasses the proxy.
            $this->send($host, $path, self::DIRECT, ['X-Forwarded-Host' => 'ops.yrtpay.in'])->assertNotFound();
        }
    }

    public static function unknownHosts(): array
    {
        return array_map(fn ($host) => [$host], [
            'evil.example', 'admin.yrtpay.in', 'staging.yrtpay.in', 'a.merchant.yrtpay.in', 'yrtpay.in.evil.example', 'xyrtpay.in',
            'yrtpay.com', '148.113.10.121:50826', '10.10.10.1', '127.0.0.1:8080', 'localhost', 'yrtpayXin', '*.yrtpay.in', '',
        ]);
    }

    /** Otherwise the gate would admit one portal while the router serves another. */
    public function test_trusted_forwarded_host_must_agree_with_host(): void
    {
        foreach (['ops.yrtpay.in', 'evil.example', 'merchant.yrtpay.in, ops.yrtpay.in', 'ops.yrtpay.in, merchant.yrtpay.in', 'www.yrtpay.in'] as $forwarded) {
            foreach (['/login', '/_inspect', '/admin/merchants'] as $path) {
                $this->viaAic('merchant.yrtpay.in', $path, ['X-Forwarded-Host' => $forwarded])->assertNotFound()->assertDontSee('Administrators');
            }
        }
        $this->viaAic('www.yrtpay.in', '/x', ['X-Forwarded-Host' => 'evil.example'])->assertNotFound();
    }

    public function test_absent_empty_or_differently_written_forwarded_host_is_harmless(): void
    {
        foreach (['', ' ', 'Merchant.YRTPAY.in', 'merchant.yrtpay.in:8443'] as $forwarded) {
            $this->viaAic('merchant.yrtpay.in', '/_inspect', ['X-Forwarded-Host' => $forwarded])->assertOk()
                ->assertJsonPath('host', 'merchant.yrtpay.in')->assertJsonPath('port', 443)->assertJsonPath('ip', self::CLIENT);
        }
        $this->send('merchant.yrtpay.in', '/_inspect', self::PROXY, ['X-Forwarded-For' => self::CLIENT, 'X-Forwarded-Proto' => 'https'])
            ->assertOk()->assertJsonPath('url', 'https://merchant.yrtpay.in/_inspect');
    }

    public function test_middleware_order(): void
    {
        $order = array_values(array_intersect(
            (new \ReflectionProperty($kernel = $this->app->make(Kernel::class), 'middleware'))->getValue($kernel),
            [SetDeploymentBasePath::class, TrustHosts::class, TrustConfiguredProxies::class, EnforcePortalHost::class],
        ));
        $this->assertSame([SetDeploymentBasePath::class, TrustHosts::class, TrustConfiguredProxies::class, EnforcePortalHost::class], $order);
    }

    /** The framework skips TrustHosts in tests, so run it as another environment. */
    public function test_framework_trusted_hosts_reject_unlisted_names_without_the_portal_gate(): void
    {
        $this->app['env'] = 'staging';
        try {
            $this->app->make(TrustHosts::class)->handle(new Request, fn () => response('ok'));
        } finally {
            $this->app['env'] = 'testing';
        }

        foreach (config('domains.hosts') as $host) {
            $this->assertSame($host, Request::create("https://{$host}/")->getHost());
        }
        foreach (['evil.example', 'admin.yrtpay.in', 'yrtpay.in.evil.example', 'yrtpayXin', 'a.merchant.yrtpay.in'] as $host) {
            try {
                Request::create("https://{$host}/")->getHost();
                $this->fail("{$host} was trusted.");
            } catch (SuspiciousOperationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ── Payments and health check ────────────────────────────────────────────

    public function test_payment_callbacks_and_old_payment_links_work_through_the_proxy(): void
    {
        $forged = ['STATUS' => 'TXN_SUCCESS'];
        $this->viaAic('yrtpay.in', '/pay/ORD1?x=1')->assertStatus(302)->assertHeader('Location', 'https://checkout.yrtpay.in/pay/ORD1?x=1');
        $this->viaAic('yrtpay.in', '/pay/ORD1/return', [], 'POST', $forged)->assertStatus(307)->assertHeader('Location', 'https://checkout.yrtpay.in/pay/ORD1/return');
        $this->viaAic('checkout.yrtpay.in', '/pay/ORD1/return', [], 'POST', $forged)->assertNotFound(); // reaches the route: no such order
        $this->viaAic('yrtpay.in', '/api/v1/accounts')->assertUnauthorized();
    }

    public function test_health_check_needs_an_official_hostname(): void
    {
        foreach (config('domains.hosts') as $portal => $host) {
            $portal === 'www'
                ? $this->viaAic($host, '/up')->assertStatus(308)
                : $this->viaAic($host, '/up')->assertOk();
        }
        // A probe straight from the proxy address without forwarded headers.
        $this->send('yrtpay.in', '/up', self::PROXY)->assertOk();
        $this->send('yrtpay.in:8080', '/up', '127.0.0.1')->assertOk();
        $this->send('10.0.0.7:8080', '/up', self::PROXY)->assertNotFound();
    }
}
