<?php
namespace App\Jobs;

use App\Services\RouteOptimizationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

class ReoptimizeDriverRouteJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries   = 3;
    public int $timeout = 120;

    public function __construct(
        public int | string $userId,
        public array $driver,
        public array $deliveries
    ) {
        $this->onQueue('route-optimization');
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("route-reoptimize:user:{$this->userId}:driver:{$this->driver['id']}"))
                ->releaseAfter(10),
        ];
    }

    public function handle(RouteOptimizationService $routeOptimizationService): void
    {
        $lock = app(\App\Services\RouteCacheService::class)
            ->routeLock($this->userId, $this->driver['id']);

        $lock->block(5, function () use ($routeOptimizationService) {
            $routeOptimizationService->reoptimizeForUser(
                userId: $this->userId,
                driver: $this->driver,
                deliveries: $this->deliveries
            );
        });
    }
}
