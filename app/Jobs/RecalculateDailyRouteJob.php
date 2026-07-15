<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\DailyRouteService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RecalculateDailyRouteJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public array $backoff = [10, 30, 60];

    public function __construct(
        public readonly int $userId,
        public readonly string $operationDate,
    ) {
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                $this->overlapKey()
            ))
                ->releaseAfter(5)
                ->expireAfter(180),
        ];
    }

    public function handle(DailyRouteService $dailyRouteService): void
    {
        try {
            $dailyRouteService->recalculateRouteForDay(
                userId: $this->userId,
                operationDate: $this->operationDate,
            );
        } finally {
            Cache::store('redis')->forget($this->pendingKey());
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::critical('Falha definitiva ao recalcular rota diária.', [
            'user_id' => $this->userId,
            'operation_date' => $this->operationDate,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);

        Cache::store('redis')->forget($this->pendingKey());
    }

    private function overlapKey(): string
    {
        return sprintf(
            'daily-route:recalculation:lock:%d:%s',
            $this->userId,
            $this->operationDate
        );
    }

    private function pendingKey(): string
    {
        return sprintf(
            'daily-route:recalculation:pending:%d:%s',
            $this->userId,
            $this->operationDate
        );
    }
}