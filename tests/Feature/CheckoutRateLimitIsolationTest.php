<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Regression tests for upstream issue #16 ("Checkout: UTR submit returns 429
 * because all throttled routes share one counter").
 *
 * Laravel's `throttle:N,M` without a prefix keys its counter only by
 * domain|client-IP, so every unprefixed throttled route shares one counter per
 * visitor. The checkout polls /pay/{order}/status every 4 seconds; after ~40 s
 * the shared counter passed the UTR route's limit of 10 and the customer's
 * first UTR submission was rejected with 429. Each route now has its own prefix.
 */
class CheckoutRateLimitIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $merchant;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->merchant = User::create(['name' => 'Ravi', 'business_name' => 'Ravi Store', 'email' => 'ravi@example.com', 'password' => 'password12345']);
        $this->merchant->paymentAccounts()->create([
            'provider' => 'manual', 'label' => 'GPay', 'upi_id' => 'ravi@okaxis', 'payee_name' => 'Ravi', 'is_default' => true,
        ]);
    }

    private function manualOrder(float $amount = 499): Order
    {
        return app(OrderService::class)->create($this->merchant, ['amount' => $amount]);
    }

    private function sandboxOrder(): Order
    {
        $this->merchant->regenerateSandboxApiCredentials();

        return app(OrderService::class)->create($this->merchant->fresh(), ['amount' => 100], Order::SANDBOX);
    }

    /** Test A — the exact Issue #16 scenario. */
    public function test_utr_submission_is_not_rejected_after_status_polling(): void
    {
        $order = $this->manualOrder();

        $this->get(route('pay.show', $order))->assertOk()->assertSee('Already paid? Enter your UTR');

        // 20 polls ≈ 80 seconds of the page being open at the 4 s poll interval;
        // all are within the status route's own limit of 40/min.
        for ($i = 0; $i < 20; $i++) {
            $this->getJson(route('pay.status', $order))->assertOk()->assertJson(['status' => Order::PENDING]);
        }

        $this->post(route('pay.utr', $order), ['utr' => '412345678901'])
            ->assertRedirect(route('pay.show', $order));

        $this->assertSame(Order::REVIEW, $order->fresh()->status);
        $this->assertSame('412345678901', $order->fresh()->customer_utr);
    }

    /** Test B — status, start and return traffic never consumes the UTR budget. */
    public function test_checkout_routes_use_independent_counters(): void
    {
        $order = $this->manualOrder();

        for ($i = 0; $i < 40; $i++) {
            $this->getJson(route('pay.status', $order))->assertOk();
        }
        // Manual accounts are not hosted, so start returns 404 — but the
        // request still passes through (and is counted by) its throttle.
        for ($i = 0; $i < 20; $i++) {
            $this->post(route('pay.start', $order))->assertNotFound();
        }
        for ($i = 0; $i < 30; $i++) {
            $this->get(route('pay.return', $order))->assertRedirect(route('pay.show', $order));
        }

        // Every one of those routes is now at its own limit…
        $this->getJson(route('pay.status', $order))->assertStatus(429);
        $this->post(route('pay.start', $order))->assertStatus(429);
        $this->get(route('pay.return', $order))->assertStatus(429);

        // …but the UTR route still has its full allowance.
        $this->post(route('pay.utr', $order), ['utr' => '412345678901'])
            ->assertRedirect(route('pay.show', $order));
        $this->assertSame(Order::REVIEW, $order->fresh()->status);
    }

    /** Test B (sandbox) — sandbox routes have their own counters too. */
    public function test_sandbox_routes_use_independent_counters(): void
    {
        $sandbox = $this->sandboxOrder();
        $live = $this->manualOrder();

        for ($i = 0; $i < 60; $i++) {
            $this->get(route('sandbox.pay.show', $sandbox))->assertOk();
        }
        $this->get(route('sandbox.pay.show', $sandbox))->assertStatus(429);

        // Simulation and the live checkout are unaffected by sandbox page views.
        $this->postJson(route('sandbox.pay.simulate', $sandbox), ['outcome' => 'success'])->assertOk();
        $this->getJson(route('pay.status', $live))->assertOk();
        $this->post(route('pay.utr', $live), ['utr' => '412345678901'])->assertRedirect(route('pay.show', $live));

        // And live polling does not eat into the simulator's budget.
        $second = $this->sandboxOrder();
        for ($i = 0; $i < 30; $i++) {
            $this->getJson(route('pay.status', $live))->assertOk();
        }
        $this->postJson(route('sandbox.pay.simulate', $second), ['outcome' => 'failed'])->assertOk();
    }

    /** Test C — the UTR endpoint still enforces its own limit of 10/min. */
    public function test_utr_endpoint_still_enforces_its_own_limit(): void
    {
        $order = $this->manualOrder();

        for ($i = 0; $i < 10; $i++) {
            $response = $this->post(route('pay.utr', $order), ['utr' => sprintf('41234567%04d', $i)]);
            $this->assertNotSame(429, $response->getStatusCode(), "UTR attempt #{$i} was throttled early");
        }

        $this->post(route('pay.utr', $order), ['utr' => '412345679999'])->assertStatus(429);

        // The limit is per-minute, not permanent.
        $this->travel(61)->seconds();
        $this->assertNotSame(429, $this->post(route('pay.utr', $order), ['utr' => '412345679998'])->getStatusCode());
    }

    /** Test C — the UTR limit is per client IP. */
    public function test_utr_limit_is_tracked_per_client_ip(): void
    {
        $order = $this->manualOrder();

        for ($i = 0; $i < 11; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
                ->post(route('pay.utr', $order), ['utr' => '412345678901']);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->post(route('pay.utr', $order), ['utr' => '412345678901'])->assertStatus(429);

        // A different customer (IP) is unaffected by the first visitor's limit.
        $other = $this->manualOrder(250);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11'])
            ->post(route('pay.utr', $other), ['utr' => '498765432101'])
            ->assertRedirect(route('pay.show', $other));
        $this->assertSame(Order::REVIEW, $other->fresh()->status);
    }

    /** Test D — the 4 s poller is intact and an extended session still ends in a successful UTR submit. */
    public function test_checkout_polls_every_four_seconds_and_utr_works_after_extended_polling(): void
    {
        $order = $this->manualOrder();

        $page = $this->get(route('pay.show', $order))->assertOk();
        $page->assertSee("const pollDelay = initialStatus === 'expired' ? 30000 : 4000;", false)
            ->assertSee(json_encode(route('pay.status', $order)), false)
            ->assertSee('setTimeout(poll, pollDelay)', false)
            ->assertSee(route('pay.utr', $order), false);

        // Simulate ten minutes on the page (15 polls/min). Each minute's polls
        // stay within the status limit; the window then rolls over.
        for ($minute = 0; $minute < 10; $minute++) {
            for ($i = 0; $i < 15; $i++) {
                $this->getJson(route('pay.status', $order))->assertOk()->assertJson(['status' => Order::PENDING]);
                $this->travel(4)->seconds();
            }
        }

        // The customer is now mid-way through another minute of polling
        // (14 polls ≈ 56 s in the current window) when they submit the UTR.
        for ($i = 0; $i < 14; $i++) {
            $this->getJson(route('pay.status', $order))->assertOk();
            $this->travel(4)->seconds();
        }

        $this->post(route('pay.utr', $order), ['utr' => '412345678901'])->assertRedirect(route('pay.show', $order));
        $this->assertSame(Order::REVIEW, $order->fresh()->status);

        // The page keeps polling in review and reports the new state.
        $this->getJson(route('pay.status', $order))->assertOk()->assertJson(['status' => Order::REVIEW]);
    }

    /** Guard: no route may use an unprefixed throttle that shares a counter with other routes. */
    public function test_every_throttled_web_route_has_a_unique_counter_prefix(): void
    {
        $prefixes = [];

        foreach (Route::getRoutes() as $route) {
            /** @var RoutingRoute $route */
            foreach ($route->gatherMiddleware() as $middleware) {
                if (! is_string($middleware) || ! str_starts_with($middleware, 'throttle:')) {
                    continue;
                }

                $args = explode(',', substr($middleware, strlen('throttle:')));
                $label = implode('|', $route->methods()).' '.$route->uri();

                if (count($args) === 1 && ! ctype_digit($args[0])) {
                    continue; // named limiter (e.g. throttle:api) — keyed by its own name
                }

                $this->assertCount(3, $args, "{$label} uses an unprefixed throttle ({$middleware}) and would share its counter with other routes.");
                $prefixes[$args[2]][] = $label;
            }
        }

        foreach ($prefixes as $prefix => $routes) {
            // A prefix may be shared only by method variants of the same URI (e.g. GET|POST /pay/{order}/return).
            $uris = array_unique(array_map(fn ($r) => explode(' ', $r, 2)[1], $routes));
            $this->assertCount(1, $uris, "Throttle prefix '{$prefix}' is shared by different routes: ".implode(', ', $routes));
        }

        $this->assertNotEmpty($prefixes);
    }
}
