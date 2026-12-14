<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property list<string> $items
 * @property \Carbon\CarbonImmutable $pickup_time
 * @property bool $is_vip
 * @property OrderStatus $status
 * @property \Carbon\CarbonImmutable|null $completed_at
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 */
#[Fillable(['items', 'pickup_time', 'is_vip', 'status', 'completed_at'])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => 'active',
        'is_vip' => false,
    ];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'pickup_time' => 'immutable_datetime',
            'is_vip' => 'boolean',
            'status' => OrderStatus::class,
            'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('status', OrderStatus::Active);
    }

    /**
     * Kitchen priority: VIP orders first, then the earliest pickup time,
     * then first come, first served.
     */
    #[Scope]
    protected function inPriorityOrder(Builder $query): void
    {
        $query->orderByDesc('is_vip')
            ->orderBy('pickup_time')
            ->orderBy('id');
    }

    public function isActive(): bool
    {
        return $this->status === OrderStatus::Active;
    }
}
