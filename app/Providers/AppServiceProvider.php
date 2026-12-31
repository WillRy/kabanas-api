<?php

namespace App\Providers;

use App\AuthGuard\JwtGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Auth::extend('jwt', function ($app, $name, array $config) {
            $guard = new JwtGuard(Auth::createUserProvider($config['provider']), $app['request'], $config);

            // keeps the guard bound to the current request, like the framework guards
            $app->refresh('request', $guard, 'setRequest');

            return $guard;
        });
    }
}
