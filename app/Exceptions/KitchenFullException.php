<?php

namespace App\Exceptions;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Thrown when a non-VIP order arrives while the kitchen is at capacity.
 * Rendered as 429 with a Retry-After header and a suggested pickup time.
 */
class KitchenFullException extends RuntimeException
{
    public function __construct(
        public readonly int $activeCount,
        public readonly int $capacity,
        public readonly CarbonImmutable $nextSlotAt,
        public readonly CarbonImmutable $suggestedPickupTime,
    ) {
        parent::__construct('The kitchen is at full capacity. Please try again later or choose a later pickup time.');
    }

    public function retryAfterSeconds(): int
    {
        return max(1, (int) ceil(CarbonImmutable::now()->diffInSeconds($this->nextSlotAt, false)));
    }

    public function render(): JsonResponse
    {
        $retryAfter = $this->retryAfterSeconds();

        return response()->json([
            'message' => $this->getMessage(),
            'active_orders' => $this->activeCount,
            'capacity' => $this->capacity,
            'retry_after_seconds' => $retryAfter,
            'suggested_pickup_time' => $this->suggestedPickupTime->utc()->toIso8601ZuluString(),
        ], 429, ['Retry-After' => (string) $retryAfter]);
    }
}
