<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->json('items');
            $table->timestamp('pickup_time');
            $table->boolean('is_vip')->default(false);
            $table->string('status', 16)->default('active');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            // Serves both the capacity count (WHERE status = 'active') and the
            // priority listing (VIP first, then by pickup time).
            $table->index(['status', 'is_vip', 'pickup_time']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
