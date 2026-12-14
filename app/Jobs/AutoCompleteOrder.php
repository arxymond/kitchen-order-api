<?php

namespace App\Jobs;

use App\Exceptions\OrderAlreadyCompletedException;
use App\Models\Order;
use App\Services\KitchenService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Simulates the kitchen finishing an order: dispatched with a delay when the
 * order is accepted. Idempotent: if the order was already completed manually
 * (or deleted) in the meantime, the job does nothing.
 */
class AutoCompleteOrder implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $orderId) {}

    public function handle(KitchenService $kitchen): void
    {
        $order = Order::find($this->orderId);

        if ($order === null || ! $order->isActive()) {
            return;
        }

        try {
            $kitchen->complete($order);
        } catch (OrderAlreadyCompletedException) {
            // Completed concurrently by an API call: nothing left to do.
        }
    }
}
