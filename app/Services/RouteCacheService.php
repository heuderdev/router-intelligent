<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class RouteCacheService
{
    private const VERSION_TTL_SECONDS = 604800;
    private const MATRIX_TTL_SECONDS  = 21600;
    private const ROUTE_TTL_SECONDS   = 3600;
    private const LOCK_TTL_SECONDS    = 120;

    public function getUserRegionVersion(int | string $userId, string $regionKey): int
    {
        $key = $this->regionVersionKey($userId, $regionKey);

        return Cache::remember($key, self::VERSION_TTL_SECONDS, fn() => 1);
    }

    public function bumpUserRegionVersion(int | string $userId, string $regionKey): int
    {
        $key = $this->regionVersionKey($userId, $regionKey);

        if (! Cache::has($key)) {
            Cache::put($key, 1, self::VERSION_TTL_SECONDS);
            return 1;
        }

        return (int) Cache::increment($key);
    }

    public function rememberDistance(
        int | string $userId,
        string $regionKey,
        array $pointA,
        array $pointB,
        callable $resolver
    ): float {
        $version = $this->getUserRegionVersion($userId, $regionKey);
        $key     = $this->matrixKey($userId, $regionKey, $version, $pointA, $pointB);

        return (float) Cache::remember($key, self::MATRIX_TTL_SECONDS, $resolver);
    }

    public function rememberRoute(
        int | string $userId,
        int | string $driverId,
        string $routeHash,
        callable $resolver
    ): array {
        $key = $this->routeKey($userId, $driverId, $routeHash);

        return Cache::remember($key, self::ROUTE_TTL_SECONDS, $resolver);
    }

    public function routeLock(int | string $userId, int | string $driverId)
    {
        return Cache::lock($this->lockKey($userId, $driverId), self::LOCK_TTL_SECONDS);
    }

    public function makeRegionKey(array $points): string
    {
        $rounded = collect($points)
            ->map(fn(array $point) => [
                'lat' => round((float) $point['latitude'], 2),
                'lng' => round((float) $point['longitude'], 2),
            ])
            ->sortBy(fn(array $point) => $point['lat'] . ':' . $point['lng'])
            ->values()
            ->all();

        return sha1(json_encode($rounded, JSON_THROW_ON_ERROR));
    }

    public function makeRouteHash(array $driver, array $deliveries): string
    {
        $normalized = [
            'driver'     => [
                'id'        => (string) $driver['id'],
                'latitude'  => round((float) $driver['latitude'], 6),
                'longitude' => round((float) $driver['longitude'], 6),
                'heading'   => isset($driver['heading']) ? round((float) $driver['heading'], 2) : null,
            ],
            'deliveries' => collect($deliveries)
                ->map(fn(array $delivery) => [
                    'id'        => (string) $delivery['id'],
                    'latitude'  => round((float) $delivery['latitude'], 6),
                    'longitude' => round((float) $delivery['longitude'], 6),
                    'priority'  => (int) ($delivery['priority'] ?? 5),
                    'city'      => $delivery['city'] ?? null,
                ])
                ->sortBy('id')
                ->values()
                ->all(),
        ];

        return sha1(json_encode($normalized, JSON_THROW_ON_ERROR));
    }

    private function regionVersionKey(int | string $userId, string $regionKey): string
    {
        return "route:user:{$userId}:region:{$regionKey}:version";
    }

    private function matrixKey(
        int | string $userId,
        string $regionKey,
        int $version,
        array $pointA,
        array $pointB
    ): string {
        $ids = [
            $this->normalizePointId($pointA),
            $this->normalizePointId($pointB),
        ];

        sort($ids);

        $pairHash = sha1(implode('|', $ids));

        return "route:user:{$userId}:matrix:{$regionKey}:v{$version}:{$pairHash}";
    }

    private function routeKey(int | string $userId, int | string $driverId, string $routeHash): string
    {
        return "route:user:{$userId}:route:driver:{$driverId}:{$routeHash}";
    }

    private function lockKey(int | string $userId, int | string $driverId): string
    {
        return "lock:route-reoptimize:user:{$userId}:driver:{$driverId}";
    }

    private function normalizePointId(array $point): string
    {
        if (! empty($point['id'])) {
            return (string) $point['id'];
        }

        return Str::lower(sprintf(
            '%s:%s',
            round((float) $point['latitude'], 6),
            round((float) $point['longitude'], 6)
        ));
    }
}
