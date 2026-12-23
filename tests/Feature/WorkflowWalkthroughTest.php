<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CartItem;
use App\Models\Provider;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Walks each workflow with real page loads and real Livewire update requests,
 * so route middleware and state hydration run as they do in a browser.
 */
class WorkflowWalkthroughTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
    }

    public function test_registration_then_login_with_mfa(): void
    {
        $this->visit('/register-test')->assertRedirect('/register-test/user');

        $user = $this->open('/register-test/user');
        $this->assertContinues($this->send($user, 'goToNextStep', [
            'email' => 'walk@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]), '/register-test', '/register-test/business');

        $business = $this->open('/register-test/business');
        $this->assertContinues($this->send($business, 'goToNextStep', [
            'business_name' => 'Walkthrough Ltd',
            'business_type' => 'LLC',
        ]), '/register-test', '/register-test/demographics');

        $demographics = $this->open('/register-test/demographics');
        // Untouched fields are saved as empty strings, which the guards must tolerate.
        $this->visit('/register-test')->assertRedirect('/register-test/demographics');
        $this->assertContinues($this->send($demographics, 'goToNextStep', [
            'age' => '35',
            'location' => 'Chicago, IL',
            'phone' => '+1 (312) 555-0100',
        ]), '/register-test', '/register-test/subscription');

        $subscription = $this->open('/register-test/subscription');
        $this->visit('/register-test')->assertRedirect('/register-test/subscription');
        $this->assertContinues($this->send($subscription, 'completeRegistration', [
            'subscription_plan' => 'basic',
        ]), '/register-test', '/login-test');

        $account = $this->open('/login-test/account');
        $this->assertContinues($this->send($account, 'login', [
            'email' => 'walk@example.test',
            'password' => 'password123',
        ]), '/login-test', '/login-test/mfa');

        $mfa = $this->open('/login-test/mfa');
        $code = User::whereEmail('walk@example.test')->value('mfa_code');
        $this->assertContinues($this->send($mfa, 'verify', ['mfaCode' => $code]), '/login-test', '/login-test/payment-method');

        $payment = $this->open('/login-test/payment-method');
        $this->assertContinues($this->send($payment, 'addPaymentMethod', ['lastFour' => '4242']), '/login-test', '/dashboard');
    }

    public function test_login_creates_a_missing_subscription(): void
    {
        $business = Business::create(['name' => 'No Plan Ltd', 'business_type' => 'LLC']);
        $this->actingAs(User::factory()->create(['business_id' => $business->id]));

        $this->visit('/login-test')->assertRedirect('/login-test/subscription');

        $subscription = $this->open('/login-test/subscription');
        $this->assertContinues($this->send($subscription, 'createSubscription'), '/login-test', '/login-test/payment-method');
    }

    public function test_appointment_booking(): void
    {
        $this->seed();
        $this->actingAs(User::factory()->create());

        $this->visit('/book-appointment/confirm-appointment')->assertRedirect('/book-appointment/select-service');

        $service = $this->open('/book-appointment/select-service');
        $this->assertContinues($this->send($service, 'selectService', params: [Service::first()->id]), '/book-appointment', '/book-appointment/select-provider');

        $provider = $this->open('/book-appointment/select-provider');
        $this->assertContinues($this->send($provider, 'selectProvider', params: [Provider::first()->id]), '/book-appointment', '/book-appointment/select-time');

        $time = $this->open('/book-appointment/select-time');
        $this->assertContinues($this->send($time, 'confirmTimeSlot', ['selected_time' => '10:00']), '/book-appointment', '/book-appointment/confirm-appointment');

        $confirm = $this->open('/book-appointment/confirm-appointment');
        $this->assertSame('/book-appointment/select-time', $this->redirectOf($this->send($confirm, 'goBack')));
        $this->open('/book-appointment/select-time');

        $confirm = $this->open('/book-appointment/confirm-appointment');
        $this->assertContinues($this->send($confirm, 'confirmAppointment'), '/book-appointment', '/appointment-confirmed');

        $this->visit('/appointment-confirmed')->assertOk();
        $this->assertDatabaseCount('appointments', 1);

        $this->visit('/book-another-meeting')->assertRedirect('/book-appointment');
        $this->visit('/book-appointment')->assertRedirect('/book-appointment/select-service');
    }

    public function test_checkout(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        CartItem::create(['user_id' => $user->id, 'session_id' => 'walk', 'product_name' => 'Headphones', 'quantity' => 2, 'price' => 149.99]);

        $this->visit('/checkout/payment')->assertRedirect('/checkout/cart-review');

        $cart = $this->open('/checkout/cart-review');
        $this->assertContinues($this->send($cart, 'proceedToShipping'), '/checkout', '/checkout/shipping');

        $address = [
            'full_name' => 'Test Buyer',
            'address_line_1' => '1 Test Street',
            'city' => 'Chicago',
            'state' => 'IL',
            'zip_code' => '60601',
        ];
        $fields = fn (string $property): array => collect($address)
            ->mapWithKeys(fn (string $value, string $key): array => ["{$property}.{$key}" => $value])
            ->all();

        $shipping = $this->open('/checkout/shipping');
        $this->assertContinues($this->send($shipping, 'submitAddress', $fields('shipping_address')), '/checkout', '/checkout/billing');

        $billing = $this->open('/checkout/billing');
        $this->assertContinues($this->send($billing, 'saveBillingAddress', $fields('billing_address')), '/checkout', '/checkout/payment');

        $payment = $this->open('/checkout/payment');
        $this->assertContinues($this->send($payment, 'savePaymentMethod', ['selected_payment_method' => 'credit_card']), '/checkout', '/checkout/confirmation');

        $confirmation = $this->open('/checkout/confirmation');
        $this->assertSame('/checkout/payment', $this->redirectOf($this->send($confirmation, 'goBack')));
        $payment = $this->open('/checkout/payment');
        $this->assertContinues($this->send($payment, 'savePaymentMethod', ['selected_payment_method' => 'paypal']), '/checkout', '/checkout/confirmation');

        $confirmation = $this->open('/checkout/confirmation');
        $this->assertContinues($this->send($confirmation, 'placeOrder'), '/checkout', '/order-confirmed');

        $this->visit('/order-confirmed')->assertOk();
        $this->assertDatabaseHas('orders', ['user_id' => $user->id, 'total' => 299.98, 'payment_method' => 'paypal']);
    }

    /**
     * Send a request with fresh session and auth instances, as a new PHP process would have.
     */
    private function visit(string $uri): TestResponse
    {
        $this->startNewRequest();

        return $this->keepSession($this->get($uri));
    }

    /**
     * Load a step page and return its component's snapshot, as the browser would keep it.
     */
    private function open(string $uri): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', $this->visit($uri)->assertOk()->getContent(), $matches);

        return collect($matches[1])
            ->map(fn (string $snapshot): string => html_entity_decode($snapshot, ENT_QUOTES))
            ->sole(fn (string $snapshot): bool => json_decode($snapshot, true)['memo']['name'] !== 'layout.navigation');
    }

    private function send(string $snapshot, string $method, array $updates = [], array $params = []): TestResponse
    {
        $this->startNewRequest();

        $response = $this->withHeader('X-Livewire', '1')->postJson(app('livewire')->getUpdateUri(), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => $updates,
                'calls' => [['path' => '', 'method' => $method, 'params' => $params, 'metadata' => []]],
            ]],
        ]);

        $this->flushHeaders();

        return $this->keepSession($response);
    }

    private function redirectOf(TestResponse $response): ?string
    {
        $url = $response->assertOk()->json('components.0.effects.redirect');

        return $url === null ? null : parse_url($url, PHP_URL_PATH);
    }

    /**
     * Assert that a step sends the user to the entry route, and the entry route to $next.
     */
    private function assertContinues(TestResponse $response, string $entry, string $next): void
    {
        $this->assertSame($entry, $this->redirectOf($response), $response->getContent());
        $this->visit($entry)->assertRedirect($next);
    }

    private function startNewRequest(): void
    {
        // actingAs() sets the user on the guard only; keep it across the reset.
        $user = Auth::user();
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        Auth::forgetGuards();

        if ($user) {
            Auth::setUser($user->fresh());
        }
    }

    private function keepSession(TestResponse $response): TestResponse
    {
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());

        return $response;
    }
}
