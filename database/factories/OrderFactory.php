<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    public function definition(): array
    {
        return [
            'items' => fake()->randomElements(['burger', 'fries', 'salad', 'soda', 'pizza', 'wrap'], 2),
            'pickup_time' => now()->addMinutes(30),
            'is_vip' => false,
            'status' => OrderStatus::Active,
            'completed_at' => null,
        ];
    }

    public function vip(): static
    {
        return $this->state(['is_vip' => true]);
    }

    public function completed(): static
    {
        return $this->state([
            'status' => OrderStatus::Completed,
            'completed_at' => now(),
        ]);
    }
}
