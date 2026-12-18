<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Behaviour added for the PayYearth product: branding, the redesigned
 * homepage, admin merchant onboarding, verification assurance labelling and
 * the opt-in default for the unofficial Paytm for Business integration.
 */
class PayYearthProductTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create(['name' => 'Ops', 'email' => 'ops@example.com', 'password' => 'password12345', 'role' => 'admin']);
    }

    private function merchantWithPaytmBusiness(): User
    {
        $user = User::create(['name' => 'Ravi', 'business_name' => 'Ravi Store', 'email' => 'ravi@example.com', 'password' => 'password12345']);
        $user->regenerateApiCredentials();
        $user->paymentAccounts()->create([
            'provider' => 'paytm_business', 'label' => 'Main', 'upi_id' => 'paytmqr123@paytm',
            'payee_name' => 'Ravi Store', 'credentials' => ['mid' => 'TESTMID123'], 'is_default' => true,
        ]);

        return $user;
    }

    public function test_homepage_is_branded_and_has_required_sections(): void
    {
        $response = $this->get('/')->assertOk();

        $response->assertSee('PayYearth', false)
            ->assertSee('Get Started')
            ->assertSee('Merchant Login')
            ->assertSee('id="how-it-works"', false)
            ->assertSee('id="qr"', false)
            ->assertSee('id="verification"', false)
            ->assertSee('id="dashboard"', false)
            ->assertSee('id="developers"', false)
            ->assertSee('id="integration"', false)
            ->assertSee('Unofficial · experimental')
            ->assertSee(route('login'), false)
            ->assertDontSee('UPI Gateway')
            ->assertDontSee('What our users say')
            ->assertDontSee('Uptime SLA');
    }

    public function test_get_started_points_to_registration_only_when_it_is_enabled(): void
    {
        config(['auth.allow_registration' => false]);
        $this->get('/')->assertOk()->assertDontSee(route('register'), false);

        config(['auth.allow_registration' => true]);
        $this->get('/')->assertOk()->assertSee(route('register'), false);
    }

    public function test_favicon_and_metadata_are_present(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('favicon.svg', false)
            ->assertSee('site.webmanifest', false)
            ->assertSee('<meta name="description"', false)
            ->assertSee('<title>UPI payment infrastructure for Indian merchants · PayYearth</title>', false);

        $this->assertFileExists(public_path('favicon.svg'));
        $this->assertFileExists(public_path('favicon.ico'));
        $this->assertFileExists(public_path('apple-touch-icon.png'));
        $this->assertJson(file_get_contents(public_path('site.webmanifest')));
    }

    public function test_admin_can_add_a_merchant_with_api_credentials_and_audit_log(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('admin.merchants.create'))->assertOk()->assertSee('Add merchant');

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.merchants.store'), [
                'name' => 'Asha', 'business_name' => 'Asha Textiles', 'email' => 'Asha@Example.com',
                'phone' => '+91 98765 43210', 'password' => 'a-strong-pass-123', 'password_confirmation' => 'a-strong-pass-123',
            ])->assertRedirect(route('admin.merchants'));

        $merchant = User::where('email', 'asha@example.com')->firstOrFail();
        $this->assertSame('merchant', $merchant->role);
        $this->assertTrue((bool) $merchant->is_active);
        $this->assertNotEmpty($merchant->api_key);
        $this->assertNotEmpty($merchant->api_secret);
        $this->assertTrue(AdminAuditLog::where('action', 'merchant_created')->where('subject_id', $merchant->id)->exists());

        auth()->logout();
        $this->post('/login', ['email' => 'asha@example.com', 'password' => 'a-strong-pass-123'])->assertRedirect(route('dashboard'));
    }

    public function test_add_merchant_validates_input_and_is_admin_only(): void
    {
        $admin = $this->admin();
        $merchant = $this->merchantWithPaytmBusiness();

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.merchants.store'), [
                'name' => 'X', 'business_name' => 'X', 'email' => 'ravi@example.com',
                'password' => 'short', 'password_confirmation' => 'different',
            ])->assertSessionHasErrors(['email', 'password']);

        $this->flushSession();
        $this->actingAs($merchant)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.merchants.store'), [
                'name' => 'Y', 'business_name' => 'Y', 'email' => 'y@example.com',
                'password' => 'a-strong-pass-123', 'password_confirmation' => 'a-strong-pass-123',
            ])->assertStatus(403);

        $this->assertFalse(User::where('email', 'y@example.com')->exists());
    }

    public function test_paytm_business_is_disabled_unless_explicitly_enabled(): void
    {
        $config = file_get_contents(config_path('gateway.php'));
        $this->assertStringContainsString("env('GATEWAY_ENABLE_PAYTM_BUSINESS', false)", $config);
        $this->assertMatchesRegularExpression('/^GATEWAY_ENABLE_PAYTM_BUSINESS=false$/m', file_get_contents(base_path('.env.example')));
    }

    public function test_paytm_business_flag_helper_defaults_to_disabled(): void
    {
        config(['gateway.enable_paytm_business' => null]);
        $this->assertFalse(PaymentAccount::paytmBusinessEnabled());

        config(['gateway.enable_paytm_business' => true]);
        $this->assertTrue(PaymentAccount::paytmBusinessEnabled());
    }

    public function test_unofficial_detection_is_labelled_in_api_and_dashboard(): void
    {
        config(['gateway.enable_paytm_business' => true]);
        $merchant = $this->merchantWithPaytmBusiness();
        $headers = ['X-Api-Key' => $merchant->api_key, 'X-Api-Secret' => $merchant->api_secret];

        $orderNo = $this->postJson('/api/v1/orders', ['amount' => 120, 'client_order_id' => 'A1'], $headers)
            ->assertCreated()->assertJsonPath('data.verification_assurance', null)->json('data.order_id');

        Http::fake(['securegw.paytm.in/*' => Http::response([
            'STATUS' => 'TXN_SUCCESS', 'TXNAMOUNT' => '120.00', 'BANKTXNID' => '412345678901',
            'TXNID' => 'T1', 'ORDERID' => $orderNo, 'TXNDATE' => now()->format('Y-m-d H:i:s'),
        ])]);
        $this->getJson("/pay/{$orderNo}/status")->assertJson(['status' => 'paid']);

        $this->getJson("/api/v1/orders/{$orderNo}", $headers)
            ->assertOk()->assertJsonPath('data.verification_assurance', 'provider_unofficial');

        $order = Order::where('order_no', $orderNo)->firstOrFail();
        $this->actingAs($merchant)->get(route('orders.show', $order))
            ->assertOk()->assertSee('Unofficial payment detection');
    }

    public function test_official_and_override_assurance_values(): void
    {
        $merchant = User::create(['name' => 'M', 'email' => 'm@example.com', 'password' => 'password12345']);
        $pg = $merchant->paymentAccounts()->create(['provider' => 'paytm_pg', 'label' => 'PG', 'payee_name' => 'M', 'credentials' => ['mid' => 'x', 'merchant_key' => 'y'], 'is_default' => true]);

        $order = new Order(['status' => Order::PAID, 'environment' => Order::LIVE]);
        $order->setRelation('paymentAccount', $pg);
        $order->verified_by = 'provider';
        $this->assertSame('provider_official', $order->verificationAssurance());

        $order->verified_by = 'admin_override';
        $this->assertSame('admin_override', $order->verificationAssurance());

        $order->verified_by = 'utr_review';
        $this->assertSame('manual_review', $order->verificationAssurance());

        $order->status = Order::PENDING;
        $this->assertNull($order->verificationAssurance());
    }

    public function test_database_seeder_creates_no_demo_accounts(): void
    {
        $this->seed();
        $this->assertSame(0, User::count());
    }
}
