<?php
namespace App\Listeners;

use App\Events\RouteRegionChanged;
use App\Services\RouteCacheService;

class InvalidateRouteRegionCache
{
    public function __construct(
        private readonly RouteCacheService $routeCacheService
    ) {
    }

    public function handle(RouteRegionChanged $event): void
    {
        $regionKey = $this->routeCacheService->makeRegionKey($event->points);
        $this->routeCacheService->bumpUserRegionVersion($event->userId, $regionKey);
    }
}
