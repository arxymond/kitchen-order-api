<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class OrderAlreadyCompletedException extends RuntimeException
{
    public function __construct(public readonly int $orderId)
    {
        parent::__construct("Order {$orderId} is already completed.");
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }
}
