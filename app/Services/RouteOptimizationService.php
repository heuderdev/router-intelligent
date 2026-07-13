<?php
namespace App\Services;

use App\Models\OptimizedRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class RouteOptimizationService
{
    private const EARTH_RADIUS_METERS             = 6371000.0;
    private const RETURN_PENALTY_MULTIPLIER       = 0.35;
    private const HEADING_PENALTY_MULTIPLIER      = 0.20;
    private const PRIORITY_BONUS_MULTIPLIER       = 0.08;
    private const CITY_GROUP_BONUS_MULTIPLIER     = 0.10;
    private const AVERAGE_SPEED_METERS_PER_SECOND = 8.33;

    public function __construct(
        private readonly RouteCacheService $routeCacheService
    ) {
    }

    public function optimizeForUser(int | string $userId, array $data): array
    {
        $depot      = $data['depot'];
        $drivers    = array_values($data['drivers']);
        $deliveries = array_values($data['deliveries']);

        if (count($drivers) === 0) {
            throw new RuntimeException('Nenhum entregador informado.');
        }

        if (count($deliveries) === 0) {
            return [
                'routes'                => [],
                'unassigned_deliveries' => [],
                'summary'               => [
                    'total_drivers'              => count($drivers),
                    'total_deliveries'           => 0,
                    'total_distance_meters'      => 0,
                    'total_service_time_seconds' => 0,
                ],
            ];
        }

        $regionPoints = array_merge(
            [[
                'id'        => 'depot',
                'latitude'  => (float) $depot['latitude'],
                'longitude' => (float) $depot['longitude'],
            ]],
            array_map(fn(array $delivery) => [
                'id'        => 'delivery-' . $delivery['id'],
                'latitude'  => (float) $delivery['latitude'],
                'longitude' => (float) $delivery['longitude'],
            ], $deliveries)
        );

        $regionKey = $this->routeCacheService->makeRegionKey($regionPoints);

        $clusteredDeliveries = $this->clusterDeliveriesByRegion($userId, $regionKey, $depot, $deliveries);
        $assigned            = $this->assignClustersToDrivers($userId, $regionKey, $drivers, $clusteredDeliveries, $depot);

        $routes           = [];
        $assignedIds      = [];
        $totalDistance    = 0;
        $totalServiceTime = 0;

        foreach ($assigned as $driverId => $driverDeliveries) {
            if (empty($driverDeliveries)) {
                continue;
            }

            $driver = $this->findDriverById($drivers, $driverId);
            if (! $driver) {
                continue;
            }

            $routeHash = $this->routeCacheService->makeRouteHash($driver, $driverDeliveries);

            $route = $this->routeCacheService->rememberRoute(
                userId: $userId,
                driverId: $driver['id'],
                routeHash: $routeHash,
                resolver: function () use ($userId, $regionKey, $driver, $driverDeliveries, $depot) {
                    $route              = $this->buildRouteForDriver($userId, $regionKey, $driver, $driverDeliveries, $depot);
                    $route              = $this->improveRouteWithTwoOpt($userId, $regionKey, $route, $driver, $depot);
                    $route['reference'] = $this->persistRouteForUser($userId, $route, $depot);

                    return $route;
                }
            );

            $routes[]         = $route;
            $totalDistance    += $route['total_distance_meters'];
            $totalServiceTime += $route['total_service_time_seconds'];

            foreach ($route['deliveries'] as $delivery) {
                $assignedIds[] = $delivery['id'];
            }
        }

        $unassigned = array_values(array_filter($deliveries, function (array $delivery) use ($assignedIds) {
            return ! in_array($delivery['id'], $assignedIds, true);
        }));

        return [
            'routes'                => $routes,
            'unassigned_deliveries' => array_values(array_map(fn(array $item) => $item['id'], $unassigned)),
            'summary'               => [
                'total_drivers'              => count($drivers),
                'total_deliveries'           => count($deliveries),
                'total_distance_meters'      => $totalDistance,
                'total_service_time_seconds' => $totalServiceTime,
            ],
        ];
    }

    public function reoptimizeForUser(int | string $userId, array $driver, array $deliveries): array
    {
        $points = array_merge(
            [[
                'id'        => 'driver-' . $driver['id'],
                'latitude'  => (float) $driver['latitude'],
                'longitude' => (float) $driver['longitude'],
            ]],
            array_map(fn(array $delivery) => [
                'id'        => 'delivery-' . $delivery['id'],
                'latitude'  => (float) $delivery['latitude'],
                'longitude' => (float) $delivery['longitude'],
            ], $deliveries)
        );

        $regionKey = $this->routeCacheService->makeRegionKey($points);
        $routeHash = $this->routeCacheService->makeRouteHash($driver, $deliveries);

        return $this->routeCacheService->rememberRoute(
            userId: $userId,
            driverId: $driver['id'],
            routeHash: $routeHash,
            resolver: function () use ($userId, $regionKey, $driver, $deliveries) {
                $route              = $this->buildRouteForDriver($userId, $regionKey, $driver, $deliveries, null);
                $route              = $this->improveRouteWithTwoOpt($userId, $regionKey, $route, $driver, null);
                $route['reference'] = $this->persistRouteForUser($userId, $route, null);

                return [
                    'driver_id' => $driver['id'],
                    'route'     => $route,
                ];
            }
        );
    }

    private function persistRouteForUser(int | string $userId, array $route, ?array $depot): string
    {
        return DB::transaction(function () use ($userId, $route, $depot) {
            $reference = (string) Str::uuid();

            $optimizedRoute = OptimizedRoute::create([
                'reference'                      => $reference,
                'user_id'                        => (int) $userId,
                'driver_id'                      => is_numeric($route['driver_id']) ? (int) $route['driver_id'] : null,
                'started_from'                   => $route['started_from'],
                'depot'                          => $depot,
                'total_distance_meters'          => $route['total_distance_meters'],
                'total_service_time_seconds'     => $route['total_service_time_seconds'],
                'estimated_total_travel_seconds' => $route['estimated_total_travel_seconds'],
                'return_to_depot'                => $route['return_to_depot'],
                'algorithm'                      => 'nearest-neighbor-2opt',
                'status'                         => 'planned',
            ]);

            $now   = now();
            $stops = [];

            foreach ($route['deliveries'] as $index => $delivery) {
                $stops[] = [
                    'optimized_route_id'            => $optimizedRoute->id,
                    'sequence'                      => $index + 1,
                    'delivery_id'                   => (string) $delivery['id'],
                    'latitude'                      => (float) $delivery['latitude'],
                    'longitude'                     => (float) $delivery['longitude'],
                    'city'                          => $delivery['city'] ?? null,
                    'priority'                      => (int) ($delivery['priority'] ?? 5),
                    'distance_from_previous_meters' => (int) ($delivery['distance_from_previous_meters'] ?? 0),
                    'estimated_travel_seconds'      => (int) ($delivery['estimated_travel_seconds'] ?? 0),
                    'service_time_seconds'          => (int) ($delivery['service_time_seconds'] ?? 0),
                    'payload'                       => json_encode(
                        $delivery,
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                    ),
                    'created_at'                    => $now,
                    'updated_at'                    => $now,
                ];
            }

            if (! empty($stops)) {
                $optimizedRoute->stops()->insert($stops);
            }

            return $reference;
        });
    }

    private function clusterDeliveriesByRegion(int | string $userId, string $regionKey, array $depot, array $deliveries): array
    {
        $prepared = [];

        foreach ($deliveries as $delivery) {
            $angle = $this->calculateBearing(
                (float) $depot['latitude'],
                (float) $depot['longitude'],
                (float) $delivery['latitude'],
                (float) $delivery['longitude']
            );

            $distance = $this->distanceBetweenPointsForUser(
                $userId,
                $regionKey,
                $this->makePoint('depot', (float) $depot['latitude'], (float) $depot['longitude']),
                $this->makePoint('delivery-' . $delivery['id'], (float) $delivery['latitude'], (float) $delivery['longitude'])
            );

            $delivery['_cluster_angle']    = $angle;
            $delivery['_cluster_distance'] = $distance;
            $prepared[]                    = $delivery;
        }

        usort($prepared, function (array $a, array $b) {
            if ($a['_cluster_angle'] === $b['_cluster_angle']) {
                return $a['_cluster_distance'] <=> $b['_cluster_distance'];
            }

            return $a['_cluster_angle'] <=> $b['_cluster_angle'];
        });

        return $prepared;
    }

    private function assignClustersToDrivers(
        int | string $userId,
        string $regionKey,
        array $drivers,
        array $deliveries,
        array $depot
    ): array {
        $result           = [];
        $driverLoads      = [];
        $driverCapacities = [];

        foreach ($drivers as $driver) {
            $driverId                    = $driver['id'];
            $result[$driverId]           = [];
            $driverLoads[$driverId]      = 0;
            $driverCapacities[$driverId] = (int) ($driver['max_deliveries'] ?? PHP_INT_MAX);
        }

        foreach ($deliveries as $delivery) {
            $bestDriverId = null;
            $bestScore    = null;

            foreach ($drivers as $driver) {
                $driverId = $driver['id'];

                if ($driverLoads[$driverId] >= $driverCapacities[$driverId]) {
                    continue;
                }

                $distanceToDelivery = $this->distanceBetweenPointsForUser(
                    $userId,
                    $regionKey,
                    $this->makePoint('driver-' . $driverId, (float) $driver['latitude'], (float) $driver['longitude']),
                    $this->makePoint('delivery-' . $delivery['id'], (float) $delivery['latitude'], (float) $delivery['longitude'])
                );

                $distanceToDepot = $this->distanceBetweenPointsForUser(
                    $userId,
                    $regionKey,
                    $this->makePoint('depot', (float) $depot['latitude'], (float) $depot['longitude']),
                    $this->makePoint('delivery-' . $delivery['id'], (float) $delivery['latitude'], (float) $delivery['longitude'])
                );

                $score = $distanceToDelivery + ($distanceToDepot * 0.10) + ($driverLoads[$driverId] * 500);

                if ($bestScore === null || $score < $bestScore) {
                    $bestScore    = $score;
                    $bestDriverId = $driverId;
                }
            }

            if ($bestDriverId !== null) {
                $result[$bestDriverId][] = $delivery;
                $driverLoads[$bestDriverId]++;
            }
        }

        return $result;
    }

    private function buildRouteForDriver(
        int | string $userId,
        string $regionKey,
        array $driver,
        array $deliveries,
        ?array $depot
    ): array {
        $pending = array_values($deliveries);
        $ordered = [];

        $currentPoint = $this->makePoint(
            'driver-start-' . $driver['id'],
            (float) $driver['latitude'],
            (float) $driver['longitude']
        );

        $currentHeading = isset($driver['heading']) ? (float) $driver['heading'] : null;
        $visitedIds     = [];

        while (count($pending) > 0) {
            $bestIndex = null;
            $bestScore = null;

            foreach ($pending as $index => $delivery) {
                if (in_array($delivery['id'], $visitedIds, true)) {
                    continue;
                }

                $deliveryPoint = $this->makePoint(
                    'delivery-' . $delivery['id'],
                    (float) $delivery['latitude'],
                    (float) $delivery['longitude']
                );

                $distance = $this->distanceBetweenPointsForUser($userId, $regionKey, $currentPoint, $deliveryPoint);
                $score    = $distance;

                if ($depot !== null) {
                    $depotPoint = $this->makePoint(
                        'depot',
                        (float) $depot['latitude'],
                        (float) $depot['longitude']
                    );

                    $distanceCurrentToDepot  = $this->distanceBetweenPointsForUser($userId, $regionKey, $currentPoint, $depotPoint);
                    $distanceDeliveryToDepot = $this->distanceBetweenPointsForUser($userId, $regionKey, $deliveryPoint, $depotPoint);

                    if ($distanceDeliveryToDepot > ($distanceCurrentToDepot * 1.20)) {
                        $score += $distance * self::RETURN_PENALTY_MULTIPLIER;
                    }
                }

                if ($currentHeading !== null) {
                    $bearingToDelivery = $this->calculateBearing(
                        $currentPoint['latitude'],
                        $currentPoint['longitude'],
                        $deliveryPoint['latitude'],
                        $deliveryPoint['longitude']
                    );

                    $headingDelta  = $this->minimalAngleDifference($currentHeading, $bearingToDelivery);
                    $score        += $distance * (($headingDelta / 180) * self::HEADING_PENALTY_MULTIPLIER);
                }

                $priority         = (int) ($delivery['priority'] ?? 5);
                $priorityDiscount = $distance * ((11 - $priority) / 10) * self::PRIORITY_BONUS_MULTIPLIER;
                $score            -= $priorityDiscount;

                if (! empty($delivery['city']) && ! empty($ordered)) {
                    $lastCity = $ordered[count($ordered) - 1]['city'] ?? null;
                    if ($lastCity !== null && $lastCity === $delivery['city']) {
                        $score -= $distance * self::CITY_GROUP_BONUS_MULTIPLIER;
                    }
                }

                if ($bestScore === null || $score < $bestScore) {
                    $bestScore = $score;
                    $bestIndex = $index;
                }
            }

            if ($bestIndex === null) {
                break;
            }

            $selected     = $pending[$bestIndex];
            $ordered[]    = $selected;
            $visitedIds[] = $selected['id'];

            $currentPoint = $this->makePoint(
                'delivery-' . $selected['id'],
                (float) $selected['latitude'],
                (float) $selected['longitude']
            );

            $currentHeading = isset($driver['heading'])
                ? $this->calculateBearing(
                (float) $driver['latitude'],
                (float) $driver['longitude'],
                (float) $selected['latitude'],
                (float) $selected['longitude']
            )
                : null;

            unset($pending[$bestIndex]);
            $pending = array_values($pending);
        }

        return $this->recalculateRouteMetrics($userId, $regionKey, $ordered, $driver, $depot);
    }

    private function improveRouteWithTwoOpt(
        int | string $userId,
        string $regionKey,
        array $route,
        array $driver,
        ?array $depot
    ): array {
        $deliveries = array_values($route['deliveries']);
        $count      = count($deliveries);

        if ($count < 4) {
            return $route;
        }

        $bestRoute    = $deliveries;
        $bestDistance = $this->calculateRouteDistance($userId, $regionKey, $bestRoute, $driver, $depot);
        $improved     = true;

        while ($improved) {
            $improved = false;

            for ($i = 0; $i < $count - 2; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $candidate         = $this->twoOptSwap($bestRoute, $i, $j);
                    $candidateDistance = $this->calculateRouteDistance($userId, $regionKey, $candidate, $driver, $depot);

                    if ($candidateDistance < $bestDistance) {
                        $bestRoute    = $candidate;
                        $bestDistance = $candidateDistance;
                        $improved     = true;
                    }
                }
            }
        }

        return $this->recalculateRouteMetrics($userId, $regionKey, $bestRoute, $driver, $depot);
    }

    private function calculateRouteDistance(
        int | string $userId,
        string $regionKey,
        array $deliveries,
        array $driver,
        ?array $depot
    ): int {
        if (empty($deliveries)) {
            return 0;
        }

        $total = 0;

        $previousPoint = $this->makePoint(
            'driver-start-' . $driver['id'],
            (float) $driver['latitude'],
            (float) $driver['longitude']
        );

        foreach ($deliveries as $delivery) {
            $currentPoint = $this->makePoint(
                'delivery-' . $delivery['id'],
                (float) $delivery['latitude'],
                (float) $delivery['longitude']
            );

            $total         += (int) round($this->distanceBetweenPointsForUser($userId, $regionKey, $previousPoint, $currentPoint));
            $previousPoint  = $currentPoint;
        }

        if ($depot !== null) {
            $depotPoint = $this->makePoint(
                'depot',
                (float) $depot['latitude'],
                (float) $depot['longitude']
            );

            $total += (int) round($this->distanceBetweenPointsForUser($userId, $regionKey, $previousPoint, $depotPoint));
        }

        return $total;
    }

    private function recalculateRouteMetrics(
        int | string $userId,
        string $regionKey,
        array $deliveries,
        array $driver,
        ?array $depot
    ): array {
        $ordered          = [];
        $totalDistance    = 0;
        $totalServiceTime = 0;

        $previousPoint = $this->makePoint(
            'driver-start-' . $driver['id'],
            (float) $driver['latitude'],
            (float) $driver['longitude']
        );

        foreach ($deliveries as $delivery) {
            $currentPoint = $this->makePoint(
                'delivery-' . $delivery['id'],
                (float) $delivery['latitude'],
                (float) $delivery['longitude']
            );

            $distance      = (int) round($this->distanceBetweenPointsForUser($userId, $regionKey, $previousPoint, $currentPoint));
            $travelSeconds = $this->estimateTravelSeconds($distance);

            $delivery['distance_from_previous_meters'] = $distance;
            $delivery['estimated_travel_seconds']      = $travelSeconds;

            $ordered[]         = $delivery;
            $totalDistance    += $distance;
            $totalServiceTime += (int) ($delivery['service_time_seconds'] ?? 0);

            $previousPoint = $currentPoint;
        }

        $returnToDepotDistance = 0;
        $returnToDepotSeconds  = 0;

        if ($depot !== null && ! empty($ordered)) {
            $depotPoint = $this->makePoint(
                'depot',
                (float) $depot['latitude'],
                (float) $depot['longitude']
            );

            $returnToDepotDistance = (int) round($this->distanceBetweenPointsForUser($userId, $regionKey, $previousPoint, $depotPoint));
            $returnToDepotSeconds  = $this->estimateTravelSeconds($returnToDepotDistance);
        }

        return [
            'driver_id'                      => $driver['id'],
            'started_from'                   => [
                'latitude'  => (float) $driver['latitude'],
                'longitude' => (float) $driver['longitude'],
                'heading'   => isset($driver['heading']) ? (float) $driver['heading'] : null,
            ],
            'deliveries'                     => array_values($ordered),
            'total_distance_meters'          => $totalDistance + $returnToDepotDistance,
            'total_service_time_seconds'     => $totalServiceTime,
            'estimated_total_travel_seconds' => array_sum(array_map(
                fn(array $item) => (int) $item['estimated_travel_seconds'],
                $ordered
            )) + $returnToDepotSeconds,
            'return_to_depot'                => $depot !== null ? [
                'distance_meters'          => $returnToDepotDistance,
                'estimated_travel_seconds' => $returnToDepotSeconds,
            ] : null,
        ];
    }

    private function distanceBetweenPointsForUser(
        int | string $userId,
        string $regionKey,
        array $pointA,
        array $pointB
    ): float {
        return $this->routeCacheService->rememberDistance(
            userId: $userId,
            regionKey: $regionKey,
            pointA: $pointA,
            pointB: $pointB,
            resolver: fn() => $this->haversine(
                (float) $pointA['latitude'],
                (float) $pointA['longitude'],
                (float) $pointB['latitude'],
                (float) $pointB['longitude']
            )
        );
    }

    private function twoOptSwap(array $route, int $i, int $j): array
    {
        $start  = array_slice($route, 0, $i);
        $middle = array_reverse(array_slice($route, $i, $j - $i + 1));
        $end    = array_slice($route, $j + 1);

        return array_values(array_merge($start, $middle, $end));
    }

    private function findDriverById(array $drivers, mixed $driverId): ?array
    {
        foreach ($drivers as $driver) {
            if ((string) $driver['id'] === (string) $driverId) {
                return $driver;
            }
        }

        return null;
    }

    private function makePoint(string $id, float $latitude, float $longitude): array
    {
        return [
            'id'        => $id,
            'latitude'  => $latitude,
            'longitude' => $longitude,
        ];
    }

    private function estimateTravelSeconds(float | int $distanceMeters): int
    {
        return (int) max(1, round($distanceMeters / self::AVERAGE_SPEED_METERS_PER_SECOND));
    }

    private function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) * sin($dLat / 2)
         + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
         * sin($dLng / 2) * sin($dLng / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return self::EARTH_RADIUS_METERS * $c;
    }

    private function calculateBearing(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $lat1Rad  = deg2rad($lat1);
        $lat2Rad  = deg2rad($lat2);
        $deltaLng = deg2rad($lng2 - $lng1);

        $y = sin($deltaLng) * cos($lat2Rad);
        $x = cos($lat1Rad) * sin($lat2Rad)
         - sin($lat1Rad) * cos($lat2Rad) * cos($deltaLng);

        $bearing = rad2deg(atan2($y, $x));

        return fmod($bearing + 360, 360);
    }

    private function minimalAngleDifference(float $angleA, float $angleB): float
    {
        $difference = abs($angleA - $angleB);
        return min($difference, 360 - $difference);
    }
}
