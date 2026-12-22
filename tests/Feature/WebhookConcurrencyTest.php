<?php

namespace Tests\Feature;

use App\Jobs\SendWebhook;
use App\Models\Order;
use App\Models\User;
use App\Models\WebhookLog;
use App\Models\WebhookOutbox;
use App\Services\OrderService;
use App\Services\WebhookOutboxDispatcher;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RunsSimultaneously;
use Tests\TestCase;

/** Webhook guarantees that only real parallel processes on MySQL can prove. */
class WebhookConcurrencyTest extends TestCase
{
    use DatabaseMigrations, RunsSimultaneously;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireParallelMysql();
        // The delivery lock must be shared between the processes.
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        try {
            // The outbox migration refuses to roll back while events exist.
            if (DB::getDriverName() === 'mysql') {
                DB::table('webhook_outbox')->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    private function sandboxOrder(): Order
    {
        $merchant = User::create(['name' => 'Hook Merchant', 'email' => 'hooks@example.com', 'password' => 'password12345']);
        $merchant->regenerateSandboxApiCredentials();
        $merchant->update(['sandbox_webhook_url' => 'https://sandbox.example/hook']);

        return app(OrderService::class)->create($merchant, ['amount' => 100, 'client_order_id' => 'HOOK-1'], Order::SANDBOX);
    }

    public function test_mysql_simultaneous_payment_transitions_record_one_event(): void
    {
        $order = $this->sandboxOrder();
        $results = $this->simultaneously(array_fill(0, 4, function (callable $meet) use ($order) {
            $stale = Order::findOrFail($order->id);
            $meet();
            app(OrderService::class)->simulateSandbox($stale, 'success');

            return 'paid';
        }));

        $this->assertSame(1, count(array_keys($results, 'paid', true)));
        $this->assertSame(3, count(array_keys($results, ['exception' => 'Illuminate\Validation\ValidationException'])));
        $event = WebhookOutbox::sole();
        $this->assertSame(['order.paid', 1, 'paid:'.$order->id], [$event->event, $event->sequence, $event->transition_key]);
        $this->assertSame(1, (int) $order->fresh()->webhook_event_sequence);
    }

    public function test_mysql_simultaneous_workers_deliver_an_event_once(): void
    {
        $order = $this->sandboxOrder();
        app(OrderService::class)->simulateSandbox($order, 'success');
        $event = WebhookOutbox::sole();
        $this->assertTrue(app(WebhookOutboxDispatcher::class)->dispatchOne($event->id));
        $generation = $event->fresh()->dispatch_attempts;

        $results = $this->simultaneously(array_fill(0, 3, function (callable $meet) use ($order, $event, $generation) {
            $sent = 0;
            Http::fake(function () use (&$sent) {
                $sent++;
                usleep(500_000); // keep the delivery open while the others try

                return Http::response('', 200);
            });
            $job = (new SendWebhook(Order::findOrFail($order->id), 'order.paid', $event->event_id, $generation))->withFakeQueueInteractions();
            $meet();
            $job->handle();

            return $sent;
        }));

        $this->assertSame(1, array_sum($results), 'The merchant must receive one request.');
        $event->refresh();
        $this->assertSame(['delivered', 1], [$event->status, $event->delivery_attempts]);
        $this->assertNotNull($event->delivered_at);

        // The outbox and the delivery log tell the same story.
        $log = WebhookLog::sole();
        $this->assertSame([$event->event_id, true, 200], [$log->event_id, (bool) $log->success, (int) $log->response_code]);

        // A replayed job of the same generation sends nothing more.
        Http::fake();
        (new SendWebhook($order->fresh(), 'order.paid', $event->event_id, $generation))->handle();
        Http::assertNothingSent();
        $this->assertSame(1, WebhookLog::count());
    }
}
