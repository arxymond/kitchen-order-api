<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Exceptions\KitchenFullException;
use App\Exceptions\OrderAlreadyCompletedException;
use App\Jobs\AutoCompleteOrder;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Owns every kitchen business rule: capacity throttling, the VIP bypass,
 * priority ordering, completion and pickup-time estimation.
 */
class KitchenService
{
    public function __construct(
        private readonly int $capacity,
        private readonly int $prepSeconds,
        private readonly bool $autoComplete,
    ) {}

    /**
     * Accept an order if the kitchen has room (or the order is VIP).
     *
     * The capacity check and the insert run in one transaction that holds the
     * write lock (SQLite: BEGIN IMMEDIATE, MySQL: SELECT ... FOR UPDATE), so two
     * concurrent requests can never both take the last free slot.
     *
     * @param  list<string>  $items
     *
     * @throws KitchenFullException when the kitchen is full and the order is not VIP
     */
    public function placeOrder(array $items, CarbonImmutable $pickupTime, bool $isVip = false): Order
    {
        $order = DB::transaction(function () use ($items, $pickupTime, $isVip) {
            $activeCount = Order::active()->lockForUpdate()->count();

            if (! $isVip && $activeCount >= $this->capacity) {
                $nextSlotAt = $this->nextAvailableSlot();

                throw new KitchenFullException(
                    activeCount: $activeCount,
                    capacity: $this->capacity,
                    nextSlotAt: $nextSlotAt,
                    suggestedPickupTime: $this->suggestPickupTime($pickupTime, $nextSlotAt),
                );
            }

            return Order::create([
                'items' => array_values($items),
                'pickup_time' => $pickupTime->utc(),
                'is_vip' => $isVip,
                'status' => OrderStatus::Active,
            ]);
        });

        if ($this->autoComplete) {
            AutoCompleteOrder::dispatch($order->id)->delay($this->prepSeconds);
        }

        return $order;
    }

    /**
     * Orders currently being prepared, in kitchen priority order
     * (VIP first, then earliest pickup time, then FIFO).
     *
     * @return Collection<int, Order>
     */
    public function activeOrders(): Collection
    {
        return Order::active()->inPriorityOrder()->get();
    }

    public function activeCount(): int
    {
        return Order::active()->count();
    }

    /**
     * Mark an order completed, freeing a kitchen slot.
     *
     * Uses a conditional UPDATE so that concurrent completions (e.g. a manual
     * call racing the auto-complete job) cannot both succeed.
     *
     * @throws OrderAlreadyCompletedException
     */
    public function complete(Order $order): Order
    {
        $updated = Order::whereKey($order->getKey())
            ->where('status', OrderStatus::Active)
            ->update([
                'status' => OrderStatus::Completed,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            throw new OrderAlreadyCompletedException($order->getKey());
        }

        return $order->refresh();
    }

    /**
     * Estimate when the next kitchen slot frees up.
     *
     * Each active order is expected to be ready `prepSeconds` after it was
     * placed. With A active orders and capacity N, (A - N + 1) orders must
     * finish before a new one fits, so the answer is the expected ready time
     * of the (A - N + 1)-th oldest active order. Overdue orders count as
     * finishing "now".
     */
    public function nextAvailableSlot(): CarbonImmutable
    {
        $now = CarbonImmutable::now();

        $active = Order::active()->orderBy('created_at')->orderBy('id')->get(['id', 'created_at']);
        $mustFinish = $active->count() - $this->capacity + 1;

        if ($mustFinish <= 0) {
            return $now;
        }

        $readyAt = $active[$mustFinish - 1]->created_at->addSeconds($this->prepSeconds);

        return $readyAt->greaterThan($now) ? $readyAt : $now;
    }

    /**
     * The earliest realistic pickup time for an order placed once a slot is
     * free: never earlier than what the customer asked for.
     */
    public function suggestPickupTime(CarbonImmutable $requested, ?CarbonImmutable $nextSlotAt = null): CarbonImmutable
    {
        $earliestReady = ($nextSlotAt ?? $this->nextAvailableSlot())->addSeconds($this->prepSeconds);

        return ($requested->greaterThan($earliestReady) ? $requested : $earliestReady)->utc();
    }

    public function capacity(): int
    {
        return $this->capacity;
    }
}
