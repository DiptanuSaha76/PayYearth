<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use App\Support\Domains;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeparatesPortalHosts;
use Tests\TestCase;

class PortalHostSeparationTest extends TestCase
{
    use RefreshDatabase, SeparatesPortalHosts;

    private const MAIN = 'https://pay.test';

    private const API = 'https://api.pay.test';

    private const MERCHANT = 'https://merchant.pay.test';

    private const OPS = 'https://ops.pay.test';

    private const CHECKOUT = 'https://checkout.pay.test';

    private const DOCS = 'https://docs.pay.test';

    private const PORTALS = [self::MAIN, self::API, self::MERCHANT, self::OPS, self::CHECKOUT, self::DOCS];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function merchant(string $name = 'Ravi'): User
    {
        $user = User::create(['name' => $name, 'business_name' => "{$name} Store", 'email' => strtolower($name).'@example.com', 'password' => 'password12345']);
        $user->paymentAccounts()->create(['provider' => 'manual', 'label' => 'GPay', 'upi_id' => strtolower($name).'@okaxis', 'payee_name' => $name, 'is_default' => true]);

        return $user;
    }

    private function admin(): User
    {
        $admin = User::create(['name' => 'Asha', 'email' => 'asha@example.com', 'password' => 'password12345']);
        $admin->forceFill(['role' => 'admin'])->save();

        return $admin;
    }

    private function orderFor(User $merchant, float $amount = 499): Order
    {
        return app(OrderService::class)->create($merchant, ['amount' => $amount]);
    }

    private function confirmed(User $user): static
    {
        return $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    }

    /**
     * Send a raw Host header and request target. The normal test client always
     * derives Host from the URL, so it cannot imitate a spoofed request.
     */
    private function withHostHeader(string $host, string $target = '/', array $headers = []): TestResponse
    {
        $request = Request::create('https://placeholder.test/');
        $request->server->set('HTTP_HOST', $host);
        $request->server->set('REQUEST_URI', $target);
        foreach ($headers as $name => $value) {
            $request->server->set('HTTP_'.strtoupper(str_replace('-', '_', $name)), $value);
        }
        $request->initialize([], [], [], [], [], $request->server->all());

        return TestResponse::fromBaseResponse($this->app->make(Kernel::class)->handle($request));
    }

    // ── Route table ──────────────────────────────────────────────────────────

    public function test_every_route_is_bound_to_an_allowlisted_host(): void
    {
        $hosts = array_values(config('domains.hosts'));
        $unbound = [];
        $names = [];
        foreach (Route::getRoutes() as $route) {
            if ($route->getDomain() === null) {
                $unbound[] = $route->uri();
            } else {
                $this->assertContains($route->getDomain(), $hosts);
                $this->assertStringNotContainsString('{', $route->getDomain());
            }
            if ($route->getName()) {
                $names[] = $route->getName();
            }
        }

        $this->assertSame(['up'], $unbound, 'Only the health check may exist on every host.');
        $this->assertSame($names, array_unique($names), 'Route names must be unique or route:cache fails.');
    }

    public function test_every_ops_page_except_login_requires_an_administrator(): void
    {
        foreach (Route::getRoutes() as $route) {
            if ($route->getDomain() !== 'ops.pay.test' || $route->uri() === 'login') {
                continue;
            }
            $this->assertSame([], array_diff(['auth', 'active', 'admin'], $route->gatherMiddleware()), $route->uri());
            if (str_starts_with($route->uri(), 'admin') || $route->uri() === '/') {
                $this->assertContains('password.confirm:ops.password.confirm,900', $route->gatherMiddleware(), $route->uri());
            }
        }
    }

    public function test_admin_routes_exist_only_on_the_ops_host(): void
    {
        foreach (Route::getRoutes() as $route) {
            $isAdmin = str_starts_with($route->uri(), 'admin') || str_starts_with((string) $route->getName(), 'admin.')
                || in_array('admin', $route->gatherMiddleware(), true);
            $this->assertSame($isAdmin || $route->uri() === 'login' && $route->getDomain() === 'ops.pay.test', $route->getDomain() === 'ops.pay.test', $route->uri());
        }
    }

    // ── Main and www ─────────────────────────────────────────────────────────

    public function test_main_host_serves_the_public_site_with_links_to_each_portal(): void
    {
        $this->get(self::MAIN.'/')->assertOk()
            ->assertSee(self::API.'/v1', false)
            ->assertSee(self::MERCHANT.'/login', false)
            ->assertSee(self::CHECKOUT.'/pay', false)
            ->assertDontSee('ops.pay.test');
    }

    public function test_main_host_does_not_serve_or_reveal_the_ops_portal(): void
    {
        $this->confirmed($this->admin());
        foreach (['/admin/merchants', '/admin/orders', '/admin'] as $path) {
            $this->get(self::MAIN.$path)->assertNotFound()->assertDontSee('ops.pay.test');
        }
    }

    #[DataProvider('wwwPaths')]
    public function test_www_redirects_permanently_and_keeps_path_and_query(string $path): void
    {
        $this->get('https://www.pay.test'.$path)->assertStatus(308)->assertHeader('Location', self::MAIN.$path);
        $this->post('https://www.pay.test'.$path)->assertStatus(308)->assertHeader('Location', self::MAIN.$path);
    }

    public static function wwwPaths(): array
    {
        return [['/'], ['/docs'], ['/pay/ORD123?ref=a%20b&x[]=1'], ['/a/b/c?next=https://evil.test/z']];
    }

    public function test_www_redirect_cannot_leave_the_main_host_or_loop(): void
    {
        foreach (['//evil.test/x', '/\\evil.test', '/@evil.test', '/%2F%2Fevil.test'] as $path) {
            $location = $this->withHostHeader('www.pay.test', $path)->assertStatus(308)->headers->get('Location');
            $this->assertStringStartsWith(self::MAIN.'/', $location);
            $this->assertSame('pay.test', parse_url($location, PHP_URL_HOST));
        }
        $this->get(self::MAIN.'/')->assertOk();
    }

    // ── Unknown and spoofed hosts ────────────────────────────────────────────

    #[DataProvider('unknownHosts')]
    public function test_unknown_hosts_get_nothing(string $host): void
    {
        $this->confirmed($this->admin());
        foreach (['/', '/up', '/login', '/dashboard', '/admin/merchants', '/v1/orders/X', '/install'] as $path) {
            $response = $this->withHostHeader($host, $path)->assertNotFound();
            $this->assertSame('Not Found', $response->getContent());
            $this->assertFalse($response->headers->has('Location'));
            $this->assertSame([], $response->headers->getCookies());
        }
    }

    public static function unknownHosts(): array
    {
        return array_map(fn ($host) => [$host], [
            'evil.test', '203.0.113.9', '203.0.113.9:8080', 'staging.pay.test', 'ops.pay.test.evil.test',
            'xops.pay.test', 'ops.pay.test.', 'ops.pay.test,evil.test', 'ops.pay.test@evil.test', 'pay.test:80:80', '[::1]', ' ',
        ]);
    }

    public function test_forwarded_host_headers_never_select_a_portal(): void
    {
        foreach (['X-Forwarded-Host' => 'ops.pay.test', 'X-Original-Host' => 'ops.pay.test', 'X-Host' => 'ops.pay.test', 'Forwarded' => 'host=ops.pay.test'] as $name => $value) {
            $this->withHostHeader('evil.test', '/login', [$name => $value])->assertNotFound();
            $this->withHostHeader('merchant.pay.test', '/login', [$name => $value])
                ->assertOk()->assertSee('merchant dashboard')->assertDontSee('ops.pay.test');
        }
    }

    public function test_generated_urls_ignore_the_port_and_case_sent_by_the_client(): void
    {
        $order = $this->orderFor($this->merchant());
        $this->withHostHeader('CHECKOUT.pay.test:8443', "/pay/{$order->order_no}")->assertOk()
            ->assertDontSee('8443')
            ->assertSee(self::CHECKOUT."/pay/{$order->order_no}", false);
        $this->withHostHeader('merchant.pay.test:8080', '/dashboard')->assertRedirect(self::MERCHANT.'/login');
    }

    // ── API host ─────────────────────────────────────────────────────────────

    public function test_api_host_serves_only_the_api_and_always_answers_in_json(): void
    {
        foreach (['/', '/login', '/dashboard', '/admin/merchants', '/docs', '/pay/X', '/install', '/v1/nope'] as $path) {
            $this->get(self::API.$path)->assertNotFound()->assertHeader('Content-Type', 'application/json');
        }
        $this->getJson(self::API.'/v1/accounts')->assertUnauthorized();
    }

    public function test_canonical_and_legacy_api_urls_behave_the_same(): void
    {
        $merchant = $this->merchant();
        ['key' => $key, 'secret' => $secret] = $merchant->regenerateApiCredentials();
        $headers = ['X-Api-Key' => $key, 'X-Api-Secret' => $secret];

        foreach ([self::API.'/v1', self::API.'/api/v1', self::MAIN.'/api/v1'] as $i => $base) {
            $this->getJson("{$base}/accounts")->assertUnauthorized();
            $created = $this->postJson("{$base}/orders", ['amount' => 100 + $i, 'client_order_id' => "C{$i}"], $headers)->assertCreated();
            $orderNo = $created->json('data.order_id') ?? $created->json('order_id');
            $this->assertStringContainsString('"payment_url":"'.str_replace('/', '\/', self::CHECKOUT."/pay/{$orderNo}").'"', $created->getContent());
            $this->getJson("{$base}/orders/{$orderNo}", $headers)->assertOk();
            $this->getJson("{$base}/accounts", $headers)->assertOk();
        }
        foreach ([self::MERCHANT, self::OPS, self::CHECKOUT, self::DOCS] as $host) {
            $this->getJson("{$host}/v1/accounts", $headers)->assertNotFound();
            $this->getJson("{$host}/api/v1/accounts", $headers)->assertNotFound();
        }
    }

    /** Every hostname is covered, whichever route group it belongs to. */
    public function test_changing_any_single_host_invalidates_the_registered_routes(): void
    {
        $this->assertTrue(Domains::routesMatchConfiguration());
        foreach (config('domains.hosts') as $portal => $host) {
            config(["domains.hosts.{$portal}" => "changed-{$host}"]);
            $this->assertFalse(Domains::routesMatchConfiguration(), $portal);
            $this->getJson(self::API.'/v1/accounts')->assertStatus(503);
            $this->get(self::MERCHANT.'/login')->assertStatus(503);
            config(["domains.hosts.{$portal}" => $host]);
        }
        config(['app.url' => 'https://pay.test:8443']);
        $this->assertFalse(Domains::routesMatchConfiguration(), 'APP_URL is part of every generated origin.');
        config(['app.url' => self::MAIN]);
        $this->assertTrue(Domains::routesMatchConfiguration());
    }

    public function test_only_a_reviewed_exact_origin_receives_cors_headers(): void
    {
        config(['cors.allowed_origins' => ['https://app.example.com']]);
        Domains::assertValid();
        $preflight = fn (string $origin) => $this->withHeaders(['Origin' => $origin, 'Access-Control-Request-Method' => 'POST'])->options(self::API.'/v1/orders');

        $allowed = $preflight('https://app.example.com');
        $this->assertSame('https://app.example.com', $allowed->headers->get('Access-Control-Allow-Origin'));
        $this->assertFalse($allowed->headers->has('Access-Control-Allow-Credentials'));
        foreach (['https://evil.example.com', 'http://app.example.com', 'https://app.example.com.evil.test', 'null'] as $origin) {
            $this->assertNotSame($origin, $preflight($origin)->headers->get('Access-Control-Allow-Origin'));
            $this->assertNotSame('*', $preflight($origin)->headers->get('Access-Control-Allow-Origin'));
        }
    }

    public function test_no_browser_origin_is_allowed_by_cors(): void
    {
        foreach (['https://evil.test', self::MERCHANT, 'null'] as $origin) {
            $response = $this->withHeaders(['Origin' => $origin, 'Access-Control-Request-Method' => 'POST'])
                ->options(self::API.'/v1/orders');
            $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
            $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
        }
    }

    // ── Merchant host ────────────────────────────────────────────────────────

    public function test_merchant_host_sends_guests_to_its_own_login(): void
    {
        foreach (['/dashboard', '/orders', '/accounts', '/settings', '/settings/password'] as $path) {
            $this->get(self::MERCHANT.$path)->assertRedirect(self::MERCHANT.'/login');
        }
        $this->get(self::MERCHANT.'/')->assertRedirect(self::MERCHANT.'/dashboard');
        $this->get(self::MERCHANT.'/login')->assertOk()->assertSee('action="'.self::MERCHANT.'/login"', false);
    }

    public function test_merchant_login_logout_and_intended_page_stay_on_the_merchant_host(): void
    {
        $this->merchant();
        $credentials = ['email' => 'ravi@example.com', 'password' => 'password12345'];

        $this->get(self::MERCHANT.'/orders?status=paid')->assertRedirect(self::MERCHANT.'/login');
        $this->post(self::MERCHANT.'/login', $credentials)->assertRedirect(self::MERCHANT.'/orders?status=paid');
        $this->get(self::MERCHANT.'/dashboard')->assertOk()->assertSee('action="'.self::MERCHANT.'/logout"', false)->assertDontSee('ops.pay.test');
        $this->get(self::MERCHANT.'/login')->assertRedirect(self::MERCHANT.'/dashboard');
        $this->post(self::MERCHANT.'/logout')->assertRedirect(self::MERCHANT.'/login');
        $this->assertGuest();
    }

    public function test_intended_url_for_another_host_is_discarded(): void
    {
        $this->merchant();
        foreach (['https://evil.test/x', self::OPS.'/admin/orders', '//evil.test', 'javascript:alert(1)'] as $url) {
            $this->withSession(['url.intended' => $url])
                ->post(self::MERCHANT.'/login', ['email' => 'ravi@example.com', 'password' => 'password12345'])
                ->assertRedirect(self::MERCHANT.'/dashboard');
            $this->post(self::MERCHANT.'/logout');
        }
    }

    public function test_merchant_pages_render_with_same_host_assets_and_https_links(): void
    {
        $merchant = $this->merchant();
        $order = $this->orderFor($merchant);
        $this->confirmed($merchant);
        foreach (['/dashboard', '/orders', '/orders/create', "/orders/{$order->order_no}", '/accounts', '/accounts/create', '/settings', '/settings/password'] as $path) {
            $html = $this->get(self::MERCHANT.$path)->assertOk()->getContent();
            $this->assertStringNotContainsString('http://', str_replace('http://www.w3.org', '', $html), $path);
            $this->assertStringContainsString(self::MERCHANT.'/favicon.svg', $html);
            $this->assertStringNotContainsString('ops.pay.test', $html);
        }
        $this->get(self::MERCHANT."/orders/{$order->order_no}")->assertSee(self::CHECKOUT."/pay/{$order->order_no}", false);
    }

    public function test_pagination_links_are_https_on_the_same_host(): void
    {
        $merchant = $this->merchant();
        $template = $this->orderFor($merchant)->getAttributes();
        unset($template['id'], $template['amount_lock']);
        for ($i = 0; $i < 60; $i++) {
            Order::query()->insert(['order_no' => "ORDPAGE{$i}", 'client_order_id' => "P{$i}", 'amount' => 1000 + $i] + $template);
        }
        // Behind a TLS-terminating proxy PHP itself sees plain http.
        $html = $this->actingAs($merchant)->get('http://merchant.pay.test/orders')->assertOk()->getContent();
        $this->assertStringContainsString(self::MERCHANT.'/orders?page=2', $html);
        $this->assertStringNotContainsString('http://merchant', $html);
    }

    public function test_merchant_cannot_reach_another_merchants_data(): void
    {
        [$ravi, $meera] = [$this->merchant(), $this->merchant('Meera')];
        $order = $this->orderFor($meera);
        $account = $meera->paymentAccounts()->first();
        $this->confirmed($ravi);

        $this->get(self::MERCHANT."/orders/{$order->order_no}")->assertNotFound();
        $this->get(self::MERCHANT.'/orders')->assertOk()->assertDontSee($order->order_no);
        $this->assertContains($this->get(self::MERCHANT."/accounts/{$account->id}/edit")->status(), [403, 404]);

        ['key' => $key, 'secret' => $secret] = $ravi->regenerateApiCredentials();
        $this->getJson(self::API."/v1/orders/{$order->order_no}", ['X-Api-Key' => $key, 'X-Api-Secret' => $secret])->assertNotFound();
    }

    public function test_admin_has_no_cross_merchant_access_on_the_merchant_host(): void
    {
        $order = $this->orderFor($this->merchant());
        $this->confirmed($this->admin());

        $this->get(self::MERCHANT."/orders/{$order->order_no}")->assertNotFound();
        $this->get(self::MERCHANT.'/admin/merchants')->assertNotFound();
        $this->get(self::MERCHANT.'/dashboard')->assertOk()->assertDontSee('ops.pay.test');
    }

    // ── Ops host ─────────────────────────────────────────────────────────────

    public function test_merchant_cannot_use_the_ops_host(): void
    {
        $merchant = $this->merchant();
        $order = $this->orderFor($merchant);

        // Correct merchant credentials look exactly like wrong ones.
        $valid = $this->post(self::OPS.'/login', ['email' => 'ravi@example.com', 'password' => 'password12345'])->assertSessionHasErrors('email');
        $message = session('errors')->first('email');
        $this->post(self::OPS.'/login', ['email' => 'ravi@example.com', 'password' => 'wrong'])->assertSessionHasErrors(['email' => $message]);
        $this->assertGuest();
        $this->assertSame(302, $valid->status());

        // Even a merchant session that somehow exists there is refused.
        $this->confirmed($merchant);
        foreach (['/', '/admin/merchants', '/admin/orders', "/admin/orders/{$order->order_no}", '/admin/transaction-debugger', '/confirm-password', '/settings/password'] as $path) {
            $this->get(self::OPS.$path)->assertForbidden();
        }
        $this->post(self::OPS."/admin/orders/{$order->order_no}/manual-payment-override")->assertForbidden();
        $this->get(self::OPS.'/orders')->assertNotFound();
        $this->get(self::OPS.'/dashboard')->assertNotFound();
        $this->get(self::OPS.'/register')->assertNotFound();
    }

    public function test_guests_on_the_ops_host_only_see_its_login(): void
    {
        foreach (['/', '/admin/merchants', '/admin/orders', '/confirm-password'] as $path) {
            $this->get(self::OPS.$path)->assertRedirect(self::OPS.'/login');
        }
        $this->get(self::OPS.'/login')->assertOk()->assertSee('Administrators only')
            ->assertSee('action="'.self::OPS.'/login"', false)->assertDontSee(self::MERCHANT.'/register', false);
    }

    public function test_admin_can_work_on_the_ops_host(): void
    {
        $order = $this->orderFor($this->merchant());
        $this->admin();

        $this->get(self::OPS.'/admin/orders')->assertRedirect(self::OPS.'/login');
        $this->post(self::OPS.'/login', ['email' => 'asha@example.com', 'password' => 'password12345'])->assertRedirect(self::OPS.'/admin/orders');

        $this->get(self::OPS.'/')->assertOk()->assertSee($order->order_no);
        foreach (['/', '/admin/merchants', '/admin/merchants/create', '/admin/orders', "/admin/orders/{$order->order_no}", '/admin/transaction-debugger', '/settings/password'] as $path) {
            $html = $this->get(self::OPS.$path)->assertOk()->getContent();
            $this->assertStringNotContainsString('merchant.pay.test', $html, "{$path} links to the merchant portal");
            $this->assertStringNotContainsString('http://', str_replace('http://www.w3.org', '', $html), $path);
        }
        $this->assertTrue(AdminAuditLog::query()->exists(), 'Viewing an order on ops is audited.');
        $this->get(self::OPS.'/login')->assertRedirect(self::OPS);
        $this->post(self::OPS.'/logout')->assertRedirect(self::OPS.'/login');
        $this->assertGuest();
    }

    public function test_ops_password_confirmation_expires_and_returns_to_the_page(): void
    {
        $this->actingAs($this->admin())->withSession(['auth.password_confirmed_at' => time() - 901]);

        $this->get(self::OPS.'/admin/merchants')->assertRedirect(self::OPS.'/confirm-password');
        $this->get(self::OPS.'/confirm-password')->assertOk()->assertSee('action="'.self::OPS.'/confirm-password"', false);
        $this->post(self::OPS.'/confirm-password', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->post(self::OPS.'/confirm-password', ['password' => 'password12345'])->assertRedirect(self::OPS.'/admin/merchants');
        $this->get(self::OPS.'/admin/merchants')->assertOk();
    }

    public function test_disabled_admin_is_signed_out_of_ops(): void
    {
        $admin = $this->admin();
        $admin->forceFill(['is_active' => false])->save();
        $this->confirmed($admin)->get(self::OPS.'/admin/merchants')->assertRedirect(self::OPS.'/login');
        $this->assertGuest();
    }

    // ── Session isolation ────────────────────────────────────────────────────

    public function test_session_cookies_are_host_only_and_named_per_portal(): void
    {
        config(['session.secure' => true]);
        $order = $this->orderFor($this->merchant());
        $names = [];
        foreach ([self::MERCHANT.'/login', self::OPS.'/login', self::CHECKOUT."/pay/{$order->order_no}", self::DOCS.'/'] as $url) {
            $cookies = $this->get($url)->assertOk()->headers->getCookies();
            $session = collect($cookies)->first(fn ($cookie) => str_starts_with($cookie->getName(), '__Host-'));
            $this->assertNotNull($session, $url);
            $this->assertTrue($session->isSecure());
            $this->assertTrue($session->isHttpOnly());
            $this->assertSame('lax', $session->getSameSite());
            $this->assertSame('/', $session->getPath());
            foreach ($cookies as $cookie) {
                $this->assertNull($cookie->getDomain(), $cookie->getName());
            }
            $names[] = $session->getName();
        }
        $this->assertCount(4, array_unique($names));
    }

    public function test_a_session_cookie_copied_to_another_portal_is_rejected(): void
    {
        config(['session.driver' => 'database']);
        $this->admin();
        $login = $this->post(self::MERCHANT.'/login', ['email' => 'asha@example.com', 'password' => 'password12345'])->assertRedirect(self::MERCHANT.'/dashboard');
        $base = config('domains.session_cookie_base');
        $name = Domains::sessionCookie(Domains::MERCHANT, $base);
        $value = $login->getCookie($name, false)->getValue();

        $visit = function (string $url, string $cookie) use ($value): TestResponse {
            $this->app['auth']->forgetGuards();
            $this->app['session']->flush(); // in-memory copy only; the stored session stays valid
            $this->defaultCookies = $this->unencryptedCookies = [];

            return $this->withUnencryptedCookie($cookie, $value)->get($url);
        };

        $visit(self::MERCHANT.'/dashboard', $name)->assertOk();
        $visit(self::OPS.'/confirm-password', Domains::sessionCookie(Domains::OPS, $base))->assertRedirect(self::OPS.'/login');
        $visit(self::OPS.'/confirm-password', $name)->assertRedirect(self::OPS.'/login');
        $visit(self::MERCHANT.'/dashboard', $name)->assertOk();
    }

    // ── Checkout host ────────────────────────────────────────────────────────

    public function test_checkout_serves_public_payment_pages_only(): void
    {
        $order = $this->orderFor($this->merchant());
        $url = self::CHECKOUT."/pay/{$order->order_no}";
        $this->assertSame($url, $order->paymentUrl());

        $this->get($url)->assertOk()->assertSee(self::CHECKOUT.'/css/pay.css', false)->assertSee("{$url}/utr", false);
        $this->getJson("{$url}/status")->assertOk()->assertJson(['status' => Order::PENDING]);
        $this->get("{$url}/qr.svg")->assertOk();
        $this->post("{$url}/utr", ['utr' => '412345678901'])->assertRedirect($url);
        $this->assertSame(Order::REVIEW, $order->fresh()->status);

        $this->get(self::CHECKOUT.'/pay/ORDDOESNOTEXIST')->assertNotFound();
        $this->confirmed($this->admin());
        foreach (['/', '/login', '/dashboard', '/orders', '/admin/merchants', '/docs'] as $path) {
            $this->get(self::CHECKOUT.$path)->assertNotFound();
        }
        foreach ([self::MERCHANT, self::OPS, self::DOCS, self::API] as $host) {
            $this->get("{$host}/pay/{$order->order_no}")->assertNotFound();
        }
    }

    public function test_sandbox_checkout_runs_on_the_checkout_host(): void
    {
        $merchant = $this->merchant();
        $merchant->regenerateSandboxApiCredentials();
        $order = app(OrderService::class)->create($merchant->fresh(), ['amount' => 100], Order::SANDBOX);

        $this->assertSame(self::CHECKOUT."/sandbox/pay/{$order->order_no}", $order->paymentUrl());
        $this->get($order->paymentUrl())->assertOk();
        $this->postJson($order->paymentUrl().'/simulate', ['outcome' => 'success'])->assertOk();
    }

    public function test_provider_callback_uses_the_checkout_host_and_a_forged_return_pays_nothing(): void
    {
        $merchant = $this->merchant();
        $merchant->paymentAccounts()->delete();
        $this->actingAs($merchant)->post(self::MERCHANT.'/accounts', [
            'provider' => 'paytm_pg', 'label' => 'Paytm PG', 'payee_name' => 'Ravi Store', 'environment' => 'production',
            'mid' => 'TESTMID123', 'merchant_key' => 'abcd1234EFGH5678',
        ])->assertSessionHasNoErrors()->assertRedirect(self::MERCHANT.'/accounts');
        auth()->logout();
        $order = $this->orderFor($merchant, 250);
        $url = self::CHECKOUT."/pay/{$order->order_no}";
        Http::fake([
            'secure.paytmpayments.com/theia/api/v1/initiateTransaction*' => Http::response(['head' => [], 'body' => ['resultInfo' => ['resultStatus' => 'S', 'resultCode' => '0000'], 'txnToken' => 'TXNTOKEN1']]),
            'secure.paytmpayments.com/v3/order/status' => Http::sequence()
                ->push(['body' => ['resultInfo' => ['resultStatus' => 'PENDING']]])
                ->push(['body' => ['resultInfo' => ['resultStatus' => 'TXN_SUCCESS'], 'txnId' => 'PTM1', 'bankTxnId' => '612345678901', 'txnAmount' => '250.00', 'orderId' => $order->order_no, 'txnDate' => now()->format('Y-m-d H:i:s')]]),
        ]);

        $this->post("{$url}/start")->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), 'initiateTransaction')
            && data_get($request->data(), 'body.callbackUrl') === "{$url}/return");

        $forged = ['STATUS' => 'TXN_SUCCESS', 'ORDERID' => $order->order_no, 'TXNAMOUNT' => '250.00', 'CHECKSUMHASH' => 'fake'];
        $this->post("{$url}/return", $forged)->assertRedirect($url);
        $this->assertSame(Order::PENDING, $order->fresh()->status);

        // A checkout started before the switch returns to the old address, which
        // forwards the provider's POST unchanged and decides nothing itself.
        $this->post(self::MAIN."/pay/{$order->order_no}/return", $forged)->assertStatus(307)->assertHeader('Location', "{$url}/return");
        $this->assertSame(Order::PENDING, $order->fresh()->status);

        // Only the provider's own Status API settles the order.
        $this->post("{$url}/return", []);
        $this->assertSame(Order::PAID, $order->fresh()->status);
    }

    // ── Docs and legacy URLs ─────────────────────────────────────────────────

    public function test_docs_host_serves_documentation_with_the_new_hosts(): void
    {
        $this->get(self::DOCS.'/')->assertOk()
            ->assertSee(self::API.'/v1/orders', false)
            ->assertSee(self::CHECKOUT.'/pay/', false)
            ->assertDontSee('gateway.example.com')
            ->assertDontSee('ops.pay.test');
        $this->get(self::DOCS.'/docs')->assertRedirect(self::DOCS);
        $this->get(self::MAIN.'/docs')->assertRedirect(self::DOCS);
        $this->get(self::DOCS.'/dashboard')->assertNotFound();
    }

    public function test_previous_public_and_merchant_urls_are_forwarded(): void
    {
        foreach ([
            '/pay/ORD123?ref=sms' => self::CHECKOUT.'/pay/ORD123?ref=sms',
            '/sandbox/pay/ORD123' => self::CHECKOUT.'/sandbox/pay/ORD123',
            '/login' => self::MERCHANT.'/login',
            '/dashboard' => self::MERCHANT.'/dashboard',
            '/orders/ORD123' => self::MERCHANT.'/orders/ORD123',
            '/orders?status=paid&page=2' => self::MERCHANT.'/orders?status=paid&page=2',
            '/settings/password' => self::MERCHANT.'/settings/password',
        ] as $from => $to) {
            $response = $this->get(self::MAIN.$from)->assertStatus(302)->assertHeader('Location', $to);
            $this->assertSame([], $response->headers->getCookies(), 'Forwarding must not start a session.');
        }
        $this->get(self::MAIN.'/pay/ORD123/return?a=1')->assertStatus(307)->assertHeader('Location', self::CHECKOUT.'/pay/ORD123/return?a=1');
        $this->getJson(self::MAIN.'/pay/ORD123/status')->assertOk()->assertExactJson(['status' => 'moved', 'redirect' => self::CHECKOUT.'/pay/ORD123']);

        // Credentials and other form posts are never forwarded.
        $this->post(self::MAIN.'/login', ['email' => 'a@example.com', 'password' => 'x'])->assertStatus(405);
        $this->post(self::MAIN.'/orders')->assertStatus(405);
        $this->get(self::MAIN.'/orders/%2F%2Fevil.test')->assertNotFound();
    }

    public function test_health_check_answers_on_every_configured_host(): void
    {
        foreach (self::PORTALS as $portal) {
            $this->get("{$portal}/up")->assertOk();
        }
    }
}
