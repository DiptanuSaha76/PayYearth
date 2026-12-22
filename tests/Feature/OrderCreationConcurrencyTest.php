<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Models\WebhookOutbox;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsSimultaneously;
use Tests\TestCase;

/**
 * Truly simultaneous API requests: separate processes, each with its own MySQL
 * connection, sent through the complete HTTP kernel.
 */
class OrderCreationConcurrencyTest extends TestCase
{
    use DatabaseMigrations, RunsSimultaneously;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireParallelMysql();
    }

    /** @return array{merchant: User, live: array<string, string>, sandbox: array<string, string>} */
    private function merchant(string $email): array
    {
        $merchant = User::create(['name' => 'Race Merchant', 'email' => $email, 'password' => 'password12345']);
        $live = $merchant->regenerateApiCredentials();
        $sandbox = $merchant->regenerateSandboxApiCredentials();
        $merchant->paymentAccounts()->create([
            'provider' => 'manual', 'label' => 'UPI', 'upi_id' => 'race@upi', 'payee_name' => 'Race', 'is_default' => true,
        ]);

        return [
            'merchant' => $merchant,
            'live' => ['X-Api-Key' => $live['key'], 'X-Api-Secret' => $live['secret']],
            'sandbox' => ['X-Api-Key' => $sandbox['key'], 'X-Api-Secret' => $sandbox['secret']],
        ];
    }

    /**
     * Send every request at once. Each one pauses right after its duplicate
     * check has passed, until all the others have passed theirs.
     *
     * @param  list<array{array<string, string>, string}>  $requests  headers and client_order_id
     * @return list<array{status: int, body: array<string, mixed>}>
     */
    private function sendTogether(array $requests): array
    {
        return $this->simultaneously(array_map(fn (array $request) => function (callable $meet) use ($request) {
            [$headers, $clientOrderId] = $request;
            config(['app.debug' => false]);
            $met = false;
            DB::listen(function (QueryExecuted $query) use ($meet, &$met) {
                if (! $met && preg_match('/count\(\*\).*from `orders`.*client_order_id/', $query->sql)) {
                    $met = true;
                    $meet();
                }
            });
            $response = $this->app->make(Kernel::class)->handle(Request::create(
                '/api/v1/orders', 'POST', ['amount' => 100, 'client_order_id' => $clientOrderId],
                server: $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json']),
            ));

            return ['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)];
        }, $requests));
    }

    /** @return array<string, array{string, int}> */
    public static function races(): array
    {
        return [
            'two sandbox requests' => [Order::SANDBOX, 2],
            'two live requests' => [Order::LIVE, 2],
            'six sandbox requests' => [Order::SANDBOX, 6],
        ];
    }

    #[DataProvider('races')]
    public function test_mysql_simultaneous_duplicates_create_one_order_and_reject_the_rest(string $environment, int $count): void
    {
        $merchant = $this->merchant('race@example.com');
        $responses = $this->sendTogether(array_fill(0, $count, [$merchant[$environment], 'RACE-1']));

        $statuses = array_column($responses, 'status');
        sort($statuses);
        $this->assertSame([201, ...array_fill(0, $count - 1, 422)], $statuses);

        $order = Order::sole();
        $this->assertSame('RACE-1', $order->client_order_id);
        $this->assertSame($environment, $order->environment);

        // A lost race must look exactly like an ordinary, later duplicate.
        $sequential = $this->postJson('/api/v1/orders', ['amount' => 100, 'client_order_id' => 'RACE-1'], $merchant[$environment])->assertStatus(422);
        foreach ($responses as $response) {
            $response['status'] === 201
                ? $this->assertSame($order->order_no, $response['body']['data']['order_id'])
                : $this->assertSame($sequential->json(), $response['body']);
        }

        $this->assertSame(0, WebhookOutbox::count(), 'Neither the created nor a rejected order may announce anything yet.');
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, (int) $order->webhook_event_sequence);
    }

    public function test_mysql_simultaneous_requests_of_different_merchants_and_environments_all_succeed(): void
    {
        $first = $this->merchant('first@example.com');
        $second = $this->merchant('second@example.com');
        $responses = $this->sendTogether([
            [$first['live'], 'SHARED-1'],
            [$first['sandbox'], 'SHARED-1'],
            [$second['live'], 'SHARED-1'],
            [$second['sandbox'], 'SHARED-1'],
        ]);

        $this->assertSame([201, 201, 201, 201], array_column($responses, 'status'));
        $this->assertSame(4, Order::where('client_order_id', 'SHARED-1')->count());
        $this->assertSame(1, Order::where(['user_id' => $first['merchant']->id, 'environment' => Order::LIVE])->count());
        $this->assertSame(1, Order::where(['user_id' => $second['merchant']->id, 'environment' => Order::SANDBOX])->count());
    }

    /** MySQL compares these as equal, both in the index and in the repeated check. */
    public function test_mysql_simultaneous_ids_differing_only_in_case_are_duplicates(): void
    {
        $merchant = $this->merchant('case@example.com');
        $statuses = array_column($this->sendTogether([[$merchant['sandbox'], 'race-1'], [$merchant['sandbox'], 'RACE-1']]), 'status');
        sort($statuses);
        $this->assertSame([201, 422], $statuses);
        $this->assertSame(1, Order::count());
    }
}
