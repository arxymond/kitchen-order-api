<?php

namespace Tests\Feature;

use App\Jobs\AutoCompleteOrder;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderApiTest extends TestCase
{
    use RefreshDatabase;

    private const VALID_ORDER = [
        'items' => ['burger', 'fries'],
        'pickup_time' => '2025-09-26T12:30:00Z',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['kitchen.capacity' => 5, 'kitchen.prep_seconds' => 60, 'kitchen.auto_complete' => false]);
        $this->travelTo(CarbonImmutable::parse('2026-01-01T12:00:00Z'));
    }

    private function fillKitchen(): void
    {
        Order::factory()->count(5)->create();
    }

    // ---- POST /orders ----------------------------------------------------

    public function test_it_creates_an_order(): void
    {
        $this->postJson('/orders', self::VALID_ORDER + ['VIP' => true])
            ->assertCreated()
            ->assertExactJson(['data' => [
                'id' => 1,
                'items' => ['burger', 'fries'],
                'pickup_time' => '2025-09-26T12:30:00Z',
                'VIP' => true,
                'status' => 'active',
                'created_at' => '2026-01-01T12:00:00Z',
                'completed_at' => null,
            ]]);

        $this->assertDatabaseHas('orders', ['id' => 1, 'is_vip' => true, 'status' => 'active']);
    }

    public function test_vip_is_optional_and_defaults_to_false(): void
    {
        $this->postJson('/orders', self::VALID_ORDER)
            ->assertCreated()
            ->assertJsonPath('data.VIP', false);
    }

    public function test_pickup_time_with_offset_is_normalised_to_utc(): void
    {
        $this->postJson('/orders', ['items' => ['wrap'], 'pickup_time' => '2025-09-26T14:30:00+02:00'])
            ->assertCreated()
            ->assertJsonPath('data.pickup_time', '2025-09-26T12:30:00Z');
    }

    public function test_it_returns_429_with_a_suggestion_when_the_kitchen_is_full(): void
    {
        $this->fillKitchen();

        $this->postJson('/orders', self::VALID_ORDER)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60')
            ->assertJson([
                'active_orders' => 5,
                'capacity' => 5,
                'retry_after_seconds' => 60,
                'suggested_pickup_time' => '2026-01-01T12:02:00Z',
            ]);

        $this->assertDatabaseCount('orders', 5);
    }

    public function test_vip_orders_are_accepted_when_the_kitchen_is_full(): void
    {
        $this->fillKitchen();

        $this->postJson('/orders', self::VALID_ORDER + ['VIP' => true])->assertCreated();

        $this->assertDatabaseCount('orders', 6);
    }

    public function test_lowercase_vip_key_is_accepted_as_an_alias(): void
    {
        $this->fillKitchen();

        $this->postJson('/orders', self::VALID_ORDER + ['vip' => true])
            ->assertCreated()
            ->assertJsonPath('data.VIP', true);
    }

    public function test_capacity_is_configurable(): void
    {
        config(['kitchen.capacity' => 1]);

        $this->postJson('/orders', self::VALID_ORDER)->assertCreated();
        $this->postJson('/orders', self::VALID_ORDER)->assertStatus(429);
    }

    public function test_accepted_order_is_scheduled_for_auto_completion_when_enabled(): void
    {
        Queue::fake();
        config(['kitchen.auto_complete' => true]);

        $this->postJson('/orders', self::VALID_ORDER)->assertCreated();

        Queue::assertPushed(AutoCompleteOrder::class, fn ($job) => $job->delay === 60);
    }

    public static function invalidPayloads(): array
    {
        return [
            'missing items' => [['pickup_time' => '2025-09-26T12:30:00Z'], 'items'],
            'empty items' => [['items' => [], 'pickup_time' => '2025-09-26T12:30:00Z'], 'items'],
            'items not a list' => [['items' => ['a' => 'burger'], 'pickup_time' => '2025-09-26T12:30:00Z'], 'items'],
            'non-string item' => [['items' => [42], 'pickup_time' => '2025-09-26T12:30:00Z'], 'items.0'],
            'blank item' => [['items' => [''], 'pickup_time' => '2025-09-26T12:30:00Z'], 'items.0'],
            'missing pickup time' => [['items' => ['burger']], 'pickup_time'],
            'non ISO-8601 pickup time' => [['items' => ['burger'], 'pickup_time' => 'tomorrow noon'], 'pickup_time'],
            'impossible date' => [['items' => ['burger'], 'pickup_time' => '2025-02-30T12:00:00Z'], 'pickup_time'],
            'non-boolean VIP' => [self::VALID_ORDER + ['VIP' => 'maybe'], 'VIP'],
        ];
    }

    #[DataProvider('invalidPayloads')]
    public function test_it_rejects_invalid_payloads(array $payload, string $field): void
    {
        $this->postJson('/orders', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('orders', 0);
    }

    // ---- GET /orders/active ----------------------------------------------

    public function test_it_lists_only_active_orders_vip_first(): void
    {
        $regular = Order::factory()->create(['pickup_time' => '2026-01-01T12:30:00Z']);
        $vip = Order::factory()->vip()->create(['pickup_time' => '2026-01-01T13:00:00Z']);
        Order::factory()->completed()->create();

        $this->getJson('/orders/active')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $vip->id)
            ->assertJsonPath('data.1.id', $regular->id)
            ->assertJsonPath('meta', ['active_count' => 2, 'capacity' => 5]);
    }

    public function test_it_returns_an_empty_list_when_nothing_is_active(): void
    {
        $this->getJson('/orders/active')
            ->assertOk()
            ->assertExactJson(['data' => [], 'meta' => ['active_count' => 0, 'capacity' => 5]]);
    }

    // ---- POST /orders/{id}/complete --------------------------------------

    public function test_it_completes_an_order(): void
    {
        $order = Order::factory()->create();

        $this->postJson("/orders/{$order->id}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.completed_at', '2026-01-01T12:00:00Z');

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'completed']);
    }

    public function test_completing_an_unknown_order_returns_404(): void
    {
        $this->postJson('/orders/999/complete')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Order not found.']);
    }

    public function test_completing_a_non_numeric_id_returns_404(): void
    {
        $this->postJson('/orders/abc/complete')->assertNotFound();
    }

    public function test_completing_an_already_completed_order_returns_409(): void
    {
        $order = Order::factory()->completed()->create();

        $this->postJson("/orders/{$order->id}/complete")
            ->assertStatus(409)
            ->assertJsonPath('message', "Order {$order->id} is already completed.");
    }

    // ---- End-to-end flow -------------------------------------------------

    public function test_full_kitchen_accepts_again_after_an_order_is_completed(): void
    {
        foreach (range(1, 5) as $i) {
            $this->postJson('/orders', self::VALID_ORDER)->assertCreated();
        }
        $this->postJson('/orders', self::VALID_ORDER)->assertStatus(429);

        $this->postJson('/orders/1/complete')->assertOk();

        $this->postJson('/orders', self::VALID_ORDER)->assertCreated();
        $this->getJson('/orders/active')->assertJsonPath('meta.active_count', 5);
    }
}
