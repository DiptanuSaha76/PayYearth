<?php

namespace Tests\Feature;

use App\Support\Domains;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Validation of PAYYEARTH_*_DOMAIN, single-host mode, and cached operation. */
class PortalHostConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private const HOSTS = [
        'main' => 'pay.test', 'www' => 'www.pay.test', 'api' => 'api.pay.test', 'merchant' => 'merchant.pay.test',
        'ops' => 'ops.pay.test', 'checkout' => 'checkout.pay.test', 'docs' => 'docs.pay.test',
    ];

    private ?string $temp = null;

    protected function tearDown(): void
    {
        if ($this->temp !== null) {
            array_map('unlink', glob("{$this->temp}/*") ?: []);
            rmdir($this->temp);
        }
        parent::tearDown();
    }

    private function configure(array $hosts = [], array $config = []): void
    {
        config(['domains.enabled' => true, 'domains.hosts' => array_merge(self::HOSTS, $hosts), 'app.url' => 'https://pay.test', ...$config]);
    }

    public function test_single_host_mode_is_the_default_and_unchanged(): void
    {
        $this->assertFalse(Domains::enabled());
        Domains::assertValid();
        $this->assertTrue(Domains::routesMatchConfiguration());
        foreach (app('router')->getRoutes() as $route) {
            $this->assertNull($route->getDomain(), $route->uri());
        }
        $this->get('/')->assertOk();
        $this->get('/docs')->assertOk();
        $this->get('/login')->assertOk()->assertCookie(config('session.cookie'));
        $this->get('/admin/merchants')->assertRedirect(route('login'));
        $this->getJson('/api/v1/accounts')->assertUnauthorized();
        $this->assertSame(url('/api/v1'), Domains::apiBase());
        $this->assertSame(0, Artisan::call('payyearth:domains'));
    }

    /** Without portal hostnames nothing is restricted and X-Forwarded-Host stays powerless. */
    public function test_single_host_mode_ignores_a_differing_forwarded_host_from_a_trusted_proxy(): void
    {
        $this->assertSame([], Domains::trustedHostPatterns());
        config(['proxy.trusted_proxies' => '10.10.10.1']);
        Route::middleware('web')->get('/_inspect', fn (Request $request) => response()->json([$request->ip(), $request->isSecure(), $request->getHost()]));

        foreach (['evil.example', 'localhost, evil.example', 'localhost:9999', '', 'localhost'] as $forwarded) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.10.10.1'])
                ->withHeaders(['X-Forwarded-For' => '198.51.100.21', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => $forwarded])
                ->get('http://localhost/_inspect')->assertOk()->assertExactJson(['198.51.100.21', true, 'localhost']);
        }
        $this->get('http://any-other-name.example/login')->assertOk();
    }

    public function test_complete_configuration_is_accepted(): void
    {
        $this->configure();
        Domains::assertValid();
        $this->assertSame('ops', Domains::portalFor('OPS.pay.test'));
        $this->assertNull(Domains::portalFor(''));
    }

    #[DataProvider('unsafeConfigurations')]
    public function test_unsafe_configuration_refuses_to_start(array $hosts, array $config = []): void
    {
        $this->configure($hosts, $config);
        $this->expectException(RuntimeException::class);
        Domains::assertValid();
    }

    public static function unsafeConfigurations(): array
    {
        return [
            'one value missing' => [['ops' => '']],
            'wildcard' => [['ops' => '*.pay.test']],
            'route parameter' => [['ops' => '{any}.pay.test']],
            'scheme' => [['ops' => 'https://ops.pay.test']],
            'port' => [['ops' => 'ops.pay.test:8080']],
            'path' => [['ops' => 'ops.pay.test/admin']],
            'trailing newline' => [['ops' => "ops.pay.test\n"]],
            'IP address' => [['ops' => '203.0.113.9']],
            'same host twice' => [['ops' => 'merchant.pay.test']],
            'APP_URL on another host' => [[], ['app.url' => 'https://other.test']],
            'APP_URL with subdirectory' => [[], ['app.url' => 'https://pay.test/app']],
            'shared session cookie' => [[], ['session.domain' => '.pay.test']],
            'wildcard CORS' => [[], ['cors.allowed_origins' => ['*']]],
            'partial wildcard CORS' => [[], ['cors.allowed_origins' => ['https://*.example.com']]],
            'CORS over plain http' => [[], ['cors.allowed_origins' => ['http://app.example.com']]],
            'CORS null origin' => [[], ['cors.allowed_origins' => ['https://app.example.com', 'null']]],
            'CORS origin with path' => [[], ['cors.allowed_origins' => ['https://app.example.com/']]],
        ];
    }

    public function test_plain_http_is_refused_in_production(): void
    {
        $this->configure([], ['app.url' => 'http://pay.test']);
        Domains::assertValid();
        $this->app['env'] = 'production';
        $this->expectException(RuntimeException::class);
        Domains::assertValid();
    }

    public function test_stale_route_cache_fails_closed(): void
    {
        // Routes in this process were registered without hostnames.
        $this->configure();
        foreach (['ops.pay.test', 'merchant.pay.test', 'evil.test'] as $host) {
            $this->get("https://{$host}/login")->assertStatus(503)->assertDontSee('password');
        }
    }

    /** The real caches, built and served by separate processes like in production. */
    public function test_host_separation_works_with_config_and_route_cache(): void
    {
        $env = $this->cachedEnvironment();
        foreach (['config:cache', 'route:cache', 'payyearth:domains'] as $command) {
            $this->execute(['artisan', $command], $env);
        }
        $this->assertFileExists("{$this->temp}/config.php");
        $this->assertFileExists("{$this->temp}/routes.php");

        // Hostnames must now come from the caches, not from the environment.
        $env = array_merge($env, array_fill_keys(array_filter(array_keys($env), fn ($k) => str_starts_with($k, 'PAYYEARTH_')), ''));
        foreach ([
            ['pay.test', '/', 200], ['www.pay.test', '/x?a=1', 308], ['docs.pay.test', '/', 200],
            ['merchant.pay.test', '/login', 200], ['merchant.pay.test', '/admin/merchants', 404],
            ['ops.pay.test', '/login', 200], ['ops.pay.test', '/register', 404], ['ops.pay.test', '/admin/merchants', 302],
            ['api.pay.test', '/login', 404], ['checkout.pay.test', '/login', 404],
            ['pay.test', '/pay/ORD1', 302], ['pay.test', '/admin/merchants', 404], ['evil.test', '/login', 404],
        ] as [$host, $path, $status]) {
            $this->assertSame((string) $status, $this->visit($host, $path, $env), "{$host}{$path}");
        }
    }

    public function test_config_cache_without_route_cache_rebuild_fails_closed(): void
    {
        $env = $this->cachedEnvironment();
        $blank = array_fill_keys(array_filter(array_keys($env), fn ($k) => str_starts_with($k, 'PAYYEARTH_')), '');
        $this->execute(['artisan', 'route:cache'], array_merge($env, $blank));
        $this->execute(['artisan', 'config:cache'], $env);

        $this->assertSame('503', $this->visit('ops.pay.test', '/login', $env));
        $this->execute(['artisan', 'route:cache'], $env);
        $this->assertSame('200', $this->visit('ops.pay.test', '/login', $env));
    }

    /** API routes have no names, so a check based on a few named pages missed them. */
    public function test_changing_only_the_api_host_without_route_cache_rebuild_fails_closed(): void
    {
        $env = $this->cachedEnvironment();
        $this->execute(['artisan', 'config:cache'], $env);
        $this->execute(['artisan', 'route:cache'], $env);
        $this->assertSame('401', $this->visit('api.pay.test', '/v1/accounts', $env));

        $env['PAYYEARTH_API_DOMAIN'] = 'gateway.pay.test';
        $this->execute(['artisan', 'config:cache'], $env);
        foreach ([['gateway.pay.test', '/v1/accounts'], ['gateway.pay.test', '/api/v1/accounts'], ['pay.test', '/api/v1/accounts'], ['merchant.pay.test', '/login'], ['ops.pay.test', '/login']] as [$host, $path]) {
            $this->assertSame('503', $this->visit($host, $path, $env), "{$host}{$path}");
        }

        $this->execute(['artisan', 'route:cache'], $env);
        $this->assertSame('401', $this->visit('gateway.pay.test', '/v1/accounts', $env));
        $this->assertSame('401', $this->visit('gateway.pay.test', '/api/v1/accounts', $env));
        $this->assertSame('401', $this->visit('pay.test', '/api/v1/accounts', $env));
        $this->assertSame('404', $this->visit('api.pay.test', '/v1/accounts', $env), 'The old API host is no longer known.');
        $this->assertSame('200', $this->visit('ops.pay.test', '/login', $env));
    }

    private const REQUEST = <<<'PHP'
        define('LARAVEL_START', microtime(true));
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $kernel->bootstrap();
        config(['installer.installed_path' => $argv[3]]);
        echo $kernel->handle(Illuminate\Http\Request::create('https://'.$argv[1].$argv[2]))->getStatusCode();
        PHP;

    private function cachedEnvironment(): array
    {
        $this->temp = sys_get_temp_dir().'/payyearth-hosts-'.bin2hex(random_bytes(6));
        mkdir($this->temp);
        file_put_contents("{$this->temp}/installed", 'test');

        return [
            'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_URL' => 'https://pay.test', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'CACHE_LIMITER' => 'array',
            'APP_KEY' => 'base64:6Cu/ozEr8xndW62BfI/Xv2OaE8J8l30z9vQ9V3Y1Fio=',
            'APP_CONFIG_CACHE' => "{$this->temp}/config.php", 'APP_ROUTES_CACHE' => "{$this->temp}/routes.php",
            ...array_combine(
                array_map(fn ($portal) => 'PAYYEARTH_'.strtoupper($portal).'_DOMAIN', array_keys(self::HOSTS)),
                array_values(self::HOSTS),
            ),
        ];
    }

    private function visit(string $host, string $path, array $env): string
    {
        return $this->execute(['-r', self::REQUEST, $host, $path, "{$this->temp}/installed"], $env);
    }

    private function execute(array $arguments, array $env): string
    {
        $process = new Process([PHP_BINARY, ...$arguments], base_path(), $env, null, 60);

        return trim($process->mustRun()->getOutput());
    }
}
