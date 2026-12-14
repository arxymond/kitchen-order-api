<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use App\Jobs\AutoCompleteOrder;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AutoCompleteOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_completes_an_active_order(): void
    {
        $order = Order::factory()->create();

        $this->app->call([new AutoCompleteOrder($order->id), 'handle']);

        $this->assertSame(OrderStatus::Completed, $order->refresh()->status);
    }

    public function test_it_is_a_no_op_for_an_already_completed_order(): void
    {
        $order = Order::factory()->completed()->create(['completed_at' => '2026-01-01T10:00:00Z']);

        $this->app->call([new AutoCompleteOrder($order->id), 'handle']);

        $this->assertSame('2026-01-01T10:00:00Z', $order->refresh()->completed_at->toIso8601ZuluString());
    }

    public function test_it_is_a_no_op_for_a_missing_order(): void
    {
        $this->app->call([new AutoCompleteOrder(999), 'handle']);

        $this->assertSame(0, Order::count());
    }
}
