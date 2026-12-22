<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Models\WebhookOutbox;
use App\Services\OrderService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * How the order API answers a duplicate client_order_id, on every database.
 *
 * The lost race is staged in one process here, by inserting the winner between
 * the duplicate check and the insert. OrderCreationConcurrencyTest proves the
 * same with simultaneous requests on MySQL.
 */
class OrderCreationDuplicateTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array<string, string>> */
    private array $headers = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Str::createRandomStringsNormally();
        parent::tearDown();
    }

    private function merchant(string $email = 'orders@example.com'): User
    {
        $merchant = User::create(['name' => 'Order Merchant', 'email' => $email, 'password' => 'password12345']);
        $live = $merchant->regenerateApiCredentials();
        $sandbox = $merchant->regenerateSandboxApiCredentials();
        $merchant->paymentAccounts()->create([
            'provider' => 'manual', 'label' => 'UPI', 'upi_id' => 'orders@upi', 'payee_name' => 'Orders', 'is_default' => true,
        ]);
        $this->headers[$merchant->id.Order::LIVE] = ['X-Api-Key' => $live['key'], 'X-Api-Secret' => $live['secret']];
        $this->headers[$merchant->id.Order::SANDBOX] = ['X-Api-Key' => $sandbox['key'], 'X-Api-Secret' => $sandbox['secret']];

        return $merchant;
    }

    private function order(User $merchant, string $environment, string $clientOrderId): TestResponse
    {
        return $this->postJson('/api/v1/orders', ['amount' => 100, 'client_order_id' => $clientOrderId], $this->headers[$merchant->id.$environment]);
    }

    /** Run the callback once, right after the API has checked for a duplicate. */
    private function afterDuplicateCheck(callable $callback): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $callback) {
            if (! $done && preg_match('/count\(\*\).*from .orders.*client_order_id/', $query->sql)) {
                $done = true;
                $callback();
            }
        });
    }

    /** @return array<string, array{string}> */
    public static function environments(): array
    {
        return ['sandbox' => [Order::SANDBOX], 'live' => [Order::LIVE]];
    }

    #[DataProvider('environments')]
    public function test_order_is_created_and_a_later_duplicate_is_a_validation_error(string $environment): void
    {
        $merchant = $this->merchant();
        $this->order($merchant, $environment, 'INV-1')->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.client_order_id', 'INV-1')
            ->assertJsonPath('data.environment', $environment)
            ->assertJsonPath('data.status', Order::PENDING);

        $this->order($merchant, $environment, 'INV-1')->assertStatus(422)->assertExactJson([
            'message' => 'The client order id has already been taken.',
            'errors' => ['client_order_id' => ['The client order id has already been taken.']],
        ]);
        $this->assertSame(1, Order::count());
    }

    #[DataProvider('environments')]
    public function test_losing_the_race_returns_the_same_validation_error(string $environment): void
    {
        $merchant = $this->merchant();
        $winner = null;
        $this->afterDuplicateCheck(function () use ($merchant, $environment, &$winner) {
            $winner = app(OrderService::class)->create($merchant, ['amount' => 100, 'client_order_id' => 'INV-1'], $environment);
        });

        $lost = $this->order($merchant, $environment, 'INV-1')->assertStatus(422);
        $this->assertNotNull($winner, 'The competing order must have been inserted after the check.');
        $this->assertSame($this->order($merchant, $environment, 'INV-1')->assertStatus(422)->getContent(), $lost->getContent());
        $this->assertStringNotContainsStringIgnoringCase('sql', $lost->getContent());
        $this->assertStringNotContainsString('orders_', $lost->getContent());
        $this->assertSame([$winner->id], Order::pluck('id')->all());
    }

    public function test_same_client_order_id_is_allowed_for_other_merchants_and_environments(): void
    {
        foreach ([$this->merchant('a@example.com'), $this->merchant('b@example.com')] as $merchant) {
            foreach ([Order::LIVE, Order::SANDBOX] as $environment) {
                $this->order($merchant, $environment, 'INV-1')->assertCreated()->assertJsonPath('data.environment', $environment);
            }
        }
        $this->assertSame(4, Order::where('client_order_id', 'INV-1')->count());
    }

    /**
     * The same kind of exception from another unique index. Orders with the same
     * client_order_id exist, but not for this merchant and environment.
     */
    public function test_another_unique_violation_is_not_reported_as_a_duplicate(): void
    {
        $merchant = $this->merchant('a@example.com');
        $this->order($merchant, Order::LIVE, 'INV-1')->assertCreated();
        $this->order($this->merchant('b@example.com'), Order::SANDBOX, 'INV-1')->assertCreated();

        Str::createRandomStringsUsing(fn (int $length) => str_repeat('x', $length));
        $this->order($merchant, Order::SANDBOX, 'INV-0')->assertCreated();
        $this->order($merchant, Order::SANDBOX, 'INV-1')->assertStatus(500)->assertExactJson(['message' => 'Server Error']);

        $this->withoutExceptionHandling();
        try {
            $this->order($merchant, Order::SANDBOX, 'INV-1');
            $this->fail('The original exception must be rethrown.');
        } catch (UniqueConstraintViolationException $e) {
            $this->assertStringContainsString('order_no', $e->getMessage());
        }
        $this->assertSame(3, Order::count());
    }

    public function test_other_database_errors_are_not_reported_as_a_duplicate(): void
    {
        $merchant = $this->merchant();
        Order::creating(fn (Order $order) => $order->forceFill(['amount' => null]));

        $this->order($merchant, Order::SANDBOX, 'INV-1')->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
        $this->withoutExceptionHandling();
        try {
            $this->order($merchant, Order::SANDBOX, 'INV-1');
            $this->fail('The original exception must be rethrown.');
        } catch (QueryException $e) {
            $this->assertNotInstanceOf(UniqueConstraintViolationException::class, $e);
        }
        $this->assertSame(0, Order::count());
    }

    public function test_rejected_duplicates_create_no_webhook_events(): void
    {
        $merchant = $this->merchant();
        $merchant->update(['sandbox_webhook_url' => 'https://example.com/hook']);
        $this->afterDuplicateCheck(fn () => app(OrderService::class)->create($merchant, ['amount' => 100, 'client_order_id' => 'INV-1'], Order::SANDBOX));
        $this->order($merchant, Order::SANDBOX, 'INV-1')->assertStatus(422);
        $this->order($merchant, Order::SANDBOX, 'INV-1')->assertStatus(422);

        $order = Order::sole();
        $this->assertSame(0, WebhookOutbox::count());
        $this->assertSame(0, (int) $order->webhook_event_sequence);
        Queue::assertNothingPushed();

        // The surviving order still announces its payment exactly once.
        app(OrderService::class)->simulateSandbox($order, 'success');
        $this->order($merchant, Order::SANDBOX, 'INV-1')->assertStatus(422);
        $event = WebhookOutbox::sole();
        $this->assertSame([$order->id, 1, 'paid:'.$order->id], [$event->order_id, $event->sequence, $event->transition_key]);
    }
}
