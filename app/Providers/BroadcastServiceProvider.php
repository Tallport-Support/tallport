<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Events kept for the browsers' event sources (App\Jmap\EventSource).
        $this->app[\Illuminate\Broadcasting\BroadcastManager::class]->extend('push', function ($app, array $config) {
            return new \App\Push\Broadcaster();
        });
    }
}
