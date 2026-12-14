<?php

namespace App\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Order */
class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'items' => $this->items,
            'pickup_time' => $this->pickup_time->utc()->toIso8601ZuluString(),
            'VIP' => $this->is_vip,
            'status' => $this->status->value,
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'completed_at' => $this->completed_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
