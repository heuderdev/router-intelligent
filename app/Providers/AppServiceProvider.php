<?php
namespace App\Providers;

use App\Events\RouteRegionChanged;
use App\Listeners\InvalidateRouteRegionCache;
use Illuminate\Support\Facades\Event;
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
        Event::listen(RouteRegionChanged::class, InvalidateRouteRegionCache::class);

    }
}
