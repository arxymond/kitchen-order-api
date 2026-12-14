<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use App\Exceptions\KitchenFullException;
use App\Exceptions\OrderAlreadyCompletedException;
use App\Jobs\AutoCompleteOrder;
use App\Models\Order;
use App\Services\KitchenService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class KitchenServiceTest extends TestCase
{
    use RefreshDatabase;

    private const CAPACITY = 3;

    private const PREP_SECONDS = 60;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-01-01T12:00:00Z'));
    }

    private function kitchen(bool $autoComplete = false): KitchenService
    {
        return new KitchenService(self::CAPACITY, self::PREP_SECONDS, $autoComplete);
    }

    private function place(KitchenService $kitchen, bool $vip = false, string $pickup = '2026-01-01T13:00:00Z'): Order
    {
        return $kitchen->placeOrder(['burger'], CarbonImmutable::parse($pickup), $vip);
    }

    // ---- Capacity --------------------------------------------------------

    public function test_it_accepts_orders_up_to_capacity(): void
    {
        $kitchen = $this->kitchen();

        for ($i = 0; $i < self::CAPACITY; $i++) {
            $order = $this->place($kitchen);
            $this->assertSame(OrderStatus::Active, $order->status);
        }

        $this->assertSame(self::CAPACITY, $kitchen->activeCount());
    }

    public function test_it_rejects_a_regular_order_when_the_kitchen_is_full(): void
    {
        $kitchen = $this->kitchen();
        Order::factory()->count(self::CAPACITY)->create();

        try {
            $this->place($kitchen);
            $this->fail('Expected KitchenFullException');
        } catch (KitchenFullException $e) {
            $this->assertSame(self::CAPACITY, $e->activeCount);
            $this->assertSame(self::CAPACITY, $e->capacity);
        }

        $this->assertSame(self::CAPACITY, Order::count(), 'Rejected order must not be persisted');
    }

    public function test_vip_orders_bypass_the_limit_and_still_count_as_active(): void
    {
        $kitchen = $this->kitchen();
        Order::factory()->count(self::CAPACITY)->create();

        $vip = $this->place($kitchen, vip: true);

        $this->assertTrue($vip->is_vip);
        $this->assertSame(self::CAPACITY + 1, $kitchen->activeCount());
    }

    public function test_completed_orders_do_not_count_towards_capacity(): void
    {
        $kitchen = $this->kitchen();
        Order::factory()->count(self::CAPACITY)->completed()->create();

        $order = $this->place($kitchen);

        $this->assertTrue($order->isActive());
    }

    public function test_completing_an_order_frees_a_slot(): void
    {
        $kitchen = $this->kitchen();
        $orders = Order::factory()->count(self::CAPACITY)->create();

        $kitchen->complete($orders->first());

        $this->assertTrue($this->place($kitchen)->isActive());
    }

    // ---- Completion ------------------------------------------------------

    public function test_complete_marks_the_order_completed_with_a_timestamp(): void
    {
        $order = Order::factory()->create();

        $completed = $this->kitchen()->complete($order);

        $this->assertSame(OrderStatus::Completed, $completed->status);
        $this->assertTrue($completed->completed_at->equalTo(now()));
    }

    public function test_completing_an_already_completed_order_throws(): void
    {
        $order = Order::factory()->completed()->create();

        $this->expectException(OrderAlreadyCompletedException::class);

        $this->kitchen()->complete($order);
    }

    public function test_completing_a_stale_model_instance_still_detects_double_completion(): void
    {
        $order = Order::factory()->create();
        $staleCopy = Order::find($order->id);

        $this->kitchen()->complete($order);

        $this->expectException(OrderAlreadyCompletedException::class);
        $this->kitchen()->complete($staleCopy);
    }

    // ---- Priority queue --------------------------------------------------

    public function test_active_orders_are_listed_vip_first_then_by_pickup_time_then_fifo(): void
    {
        $late = Order::factory()->create(['pickup_time' => '2026-01-01T14:00:00Z']);
        $early = Order::factory()->create(['pickup_time' => '2026-01-01T13:00:00Z']);
        $vipLate = Order::factory()->vip()->create(['pickup_time' => '2026-01-01T15:00:00Z']);
        $earlyTwin = Order::factory()->create(['pickup_time' => '2026-01-01T13:00:00Z']);
        Order::factory()->completed()->vip()->create();

        $ids = $this->kitchen()->activeOrders()->pluck('id')->all();

        $this->assertSame([$vipLate->id, $early->id, $earlyTwin->id, $late->id], $ids);
    }

    // ---- Next available pickup time --------------------------------------

    public function test_next_slot_is_now_when_the_kitchen_has_room(): void
    {
        Order::factory()->count(self::CAPACITY - 1)->create();

        $this->assertTrue($this->kitchen()->nextAvailableSlot()->equalTo(now()));
    }

    public function test_next_slot_is_when_the_oldest_active_order_should_be_ready(): void
    {
        Order::factory()->create();                // placed 12:00:00 -> ready 12:01:00
        $this->travel(20)->seconds();
        Order::factory()->count(2)->create();      // placed 12:00:20 -> ready 12:01:20

        $slot = $this->kitchen()->nextAvailableSlot();

        $this->assertSame('2026-01-01T12:01:00Z', $slot->toIso8601ZuluString());
    }

    public function test_next_slot_accounts_for_vip_orders_over_capacity(): void
    {
        // 5 active orders with capacity 3: three must finish before a new one fits.
        foreach (range(0, 4) as $i) {
            Order::factory()->create();
            $this->travel(10)->seconds();
        }

        $slot = $this->kitchen()->nextAvailableSlot();

        // Third-oldest was placed at 12:00:20 -> ready at 12:01:20.
        $this->assertSame('2026-01-01T12:01:20Z', $slot->toIso8601ZuluString());
    }

    public function test_next_slot_is_never_in_the_past_for_overdue_orders(): void
    {
        Order::factory()->count(self::CAPACITY)->create();
        $this->travel(10)->minutes();

        $this->assertTrue($this->kitchen()->nextAvailableSlot()->equalTo(now()));
    }

    public function test_suggested_pickup_time_is_next_slot_plus_prep_time(): void
    {
        $suggested = $this->kitchen()->suggestPickupTime(
            CarbonImmutable::parse('2026-01-01T12:00:30Z'),
            CarbonImmutable::parse('2026-01-01T12:01:00Z'),
        );

        $this->assertSame('2026-01-01T12:02:00Z', $suggested->toIso8601ZuluString());
    }

    public function test_suggested_pickup_time_keeps_a_later_requested_time(): void
    {
        $suggested = $this->kitchen()->suggestPickupTime(
            CarbonImmutable::parse('2026-01-01T18:00:00Z'),
            CarbonImmutable::parse('2026-01-01T12:01:00Z'),
        );

        $this->assertSame('2026-01-01T18:00:00Z', $suggested->toIso8601ZuluString());
    }

    public function test_rejection_carries_the_suggested_pickup_time_and_retry_after(): void
    {
        Order::factory()->count(self::CAPACITY)->create(); // ready at 12:01:00

        try {
            $this->place($this->kitchen(), pickup: '2026-01-01T12:00:00Z');
            $this->fail('Expected KitchenFullException');
        } catch (KitchenFullException $e) {
            $this->assertSame('2026-01-01T12:01:00Z', $e->nextSlotAt->toIso8601ZuluString());
            $this->assertSame('2026-01-01T12:02:00Z', $e->suggestedPickupTime->toIso8601ZuluString());
            $this->assertSame(60, $e->retryAfterSeconds());
        }
    }

    // ---- Background processing -------------------------------------------

    public function test_accepted_orders_schedule_auto_completion_after_prep_time(): void
    {
        Queue::fake();

        $order = $this->place($this->kitchen(autoComplete: true));

        Queue::assertPushed(AutoCompleteOrder::class, fn (AutoCompleteOrder $job) => $job->orderId === $order->id && $job->delay === self::PREP_SECONDS);
    }

    public function test_auto_completion_is_not_scheduled_when_disabled(): void
    {
        Queue::fake();

        $this->place($this->kitchen(autoComplete: false));

        Queue::assertNothingPushed();
    }

    public function test_rejected_orders_do_not_schedule_auto_completion(): void
    {
        Queue::fake();
        Order::factory()->count(self::CAPACITY)->create();

        try {
            $this->place($this->kitchen(autoComplete: true));
        } catch (KitchenFullException) {
        }

        Queue::assertNothingPushed();
    }
}
