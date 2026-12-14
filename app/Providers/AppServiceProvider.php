<?php

namespace App\Providers;

use App\Services\KitchenService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(KitchenService::class, fn ($app) => new KitchenService(
            capacity: (int) $app['config']->get('kitchen.capacity'),
            prepSeconds: (int) $app['config']->get('kitchen.prep_seconds'),
            autoComplete: (bool) $app['config']->get('kitchen.auto_complete'),
        ));
    }

    public function boot(): void
    {
        //
    }
}
