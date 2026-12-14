<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreOrderRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\KitchenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrderController extends Controller
{
    public function __construct(private readonly KitchenService $kitchen) {}

    /**
     * POST /orders: 201 when accepted, 429 when the kitchen is full (non-VIP).
     */
    public function store(StoreOrderRequest $request): JsonResponse
    {
        $order = $this->kitchen->placeOrder(
            $request->orderItems(),
            $request->pickupTime(),
            $request->isVip(),
        );

        return OrderResource::make($order)
            ->response()
            ->setStatusCode(201);
    }

    /**
     * GET /orders/active: orders being prepared, VIP first.
     */
    public function active(): AnonymousResourceCollection
    {
        $orders = $this->kitchen->activeOrders();

        return OrderResource::collection($orders)->additional([
            'meta' => [
                'active_count' => $orders->count(),
                'capacity' => $this->kitchen->capacity(),
            ],
        ]);
    }

    /**
     * POST /orders/{id}/complete: 200 on success, 404 if unknown, 409 if already completed.
     */
    public function complete(Order $order): OrderResource
    {
        return OrderResource::make($this->kitchen->complete($order));
    }
}
