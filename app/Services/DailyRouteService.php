<?php
namespace App\Services;

use App\Models\DeliveryDay;
use App\Models\DeliveryStop;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DailyRouteService
{
    private const EARTH_RADIUS_METERS             = 6371000.0;
    private const AVERAGE_SPEED_METERS_PER_SECOND = 8.33;
    private const DEFAULT_SERVICE_TIME_SECONDS    = 600; // 10 minutos

    public function startDay(int $userId, array $data): DeliveryDay
    {
        return DB::transaction(function () use ($userId, $data) {
            $day = DeliveryDay::updateOrCreate(
                [
                    'user_id'        => $userId,
                    'operation_date' => $data['operation_date'],
                ],
                [
                    'status'            => 'open',
                    'current_latitude'  => isset($data['current_position']['latitude'])
                        ? (float) $data['current_position']['latitude']
                        : null,
                    'current_longitude' => isset($data['current_position']['longitude'])
                        ? (float) $data['current_position']['longitude']
                        : null,
                    'last_position_at'  => now(),
                ]
            );

            foreach ($data['deliveries'] as $delivery) {
                $externalDeliveryId = (string) $delivery['id'];

                $existingStop = $day->stops()
                    ->where('external_delivery_id', $externalDeliveryId)
                    ->first();

                $attributes = [
                    'address'              => $delivery['address'] ?? null,
                    'latitude'             => (float) $delivery['latitude'],
                    'longitude'            => (float) $delivery['longitude'],
                    'city'                 => $delivery['city'] ?? null,
                    'priority'             => (int) ($delivery['priority'] ?? 5),
                    'service_time_seconds' => $this->resolveServiceTimeSeconds($delivery),
                    'payload'              => $delivery,
                ];

                if (! $existingStop) {
                    $day->stops()->create(array_merge([
                        'external_delivery_id' => $externalDeliveryId,
                        'status'               => 'pending',
                    ], $attributes));

                    continue;
                }

                if ($existingStop->status !== 'completed') {
                    $existingStop->update(array_merge($attributes, [
                        'status' => 'pending',
                    ]));
                }
            }

            if ($day->current_latitude !== null && $day->current_longitude !== null) {
                $this->recalculateRoute($day);
            }

            return $day->fresh(['stops']);
        });
    }

    public function updateCurrentPosition(
        int $userId,
        string $operationDate,
        float $latitude,
        float $longitude
    ): DeliveryDay {
        $day = DeliveryDay::query()
            ->where('user_id', $userId)
            ->whereDate('operation_date', $operationDate)
            ->first();

        if (! $day) {
            throw new RuntimeException('Dia de operação não encontrado.');
        }

        $day->update([
            'current_latitude'  => $latitude,
            'current_longitude' => $longitude,
            'last_position_at'  => now(),
        ]);

        $this->recalculateRoute($day->fresh());

        return $day->fresh(['stops']);
    }

    public function completeStop(
        int $userId,
        string $operationDate,
        string $deliveryId
    ): DeliveryDay {
        $day = DeliveryDay::query()
            ->where('user_id', $userId)
            ->whereDate('operation_date', $operationDate)
            ->first();

        if (! $day) {
            throw new RuntimeException('Dia de operação não encontrado.');
        }

        $stop = DeliveryStop::query()
            ->where('delivery_day_id', $day->id)
            ->where('external_delivery_id', $deliveryId)
            ->first();

        if (! $stop) {
            throw new RuntimeException('Entrega não encontrada.');
        }

        $stop->update([
            'status'       => 'completed',
            'completed_at' => now(),
        ]);

        $this->recalculateRoute($day->fresh());

        return $day->fresh(['stops']);
    }

    public function getCurrentRoute(int $userId, string $operationDate): array
    {
        $day = DeliveryDay::query()
            ->where('user_id', $userId)
            ->whereDate('operation_date', $operationDate)
            ->first();

        if (! $day) {
            throw new RuntimeException('Dia de operação não encontrado.');
        }

        $stops = DeliveryStop::query()
            ->where('delivery_day_id', $day->id)
            ->where('status', 'pending')
            ->orderBy('planned_sequence')
            ->get()
            ->map(function (DeliveryStop $stop) {
                $lat = (float) $stop->latitude;
                $lng = (float) $stop->longitude;

                if (! $this->hasValidCoordinates($lat, $lng)) {
                    return null;
                }

                return [
                    'id'                            => $stop->external_delivery_id,
                    'address'                       => $stop->address,
                    'latitude'                      => $lat,
                    'longitude'                     => $lng,
                    'city'                          => $stop->city,
                    'priority'                      => (int) $stop->priority,
                    'planned_sequence'              => $stop->planned_sequence !== null ? (int) $stop->planned_sequence : null,
                    'distance_from_previous_meters' => $stop->distance_from_previous_meters !== null
                        ? (int) $stop->distance_from_previous_meters
                        : null,
                    'estimated_travel_seconds'      => $stop->estimated_travel_seconds !== null
                        ? (int) $stop->estimated_travel_seconds
                        : null,
                    'service_time_seconds'          => (int) ($stop->service_time_seconds ?? 0),
                    'status'                        => $stop->status,
                    'navigation'                    => [
                        'google_maps' => $this->buildGoogleMapsUrl($lat, $lng),
                        'waze'        => $this->buildWazeUrl($lat, $lng),
                    ],
                ];
            })
            ->filter()
            ->values();

        $estimatedTime = $this->calculateRouteTimeWithStopDuration($stops);
        return [
            'operation_date'   => $day->operation_date->toDateString(),
            'current_position' => [
                'latitude'         => $day->current_latitude !== null ? (float) $day->current_latitude : null,
                'longitude'        => $day->current_longitude !== null ? (float) $day->current_longitude : null,
                'last_position_at' => $day->last_position_at?->toDateTimeString(),
            ],
            'estimated_time'   => $estimatedTime,
            'stops'            => $stops->all(),
        ];
    }

    private function recalculateRoute(DeliveryDay $day): void
    {
        if ($day->current_latitude === null || $day->current_longitude === null) {
            return;
        }

        $pendingStops = DeliveryStop::query()
            ->where('delivery_day_id', $day->id)
            ->where('status', 'pending')
            ->get()
            ->all();

        if (empty($pendingStops)) {
            return;
        }

        $orderedStops = $this->nearestNeighbor(
            startLatitude: (float) $day->current_latitude,
            startLongitude: (float) $day->current_longitude,
            stops: $pendingStops
        );

        DB::transaction(function () use ($orderedStops) {
            foreach ($orderedStops as $index => $stop) {
                DeliveryStop::query()
                    ->whereKey($stop->id)
                    ->update([
                        'planned_sequence'              => $index + 1,
                        'distance_from_previous_meters' => $stop->distance_from_previous_meters,
                        'estimated_travel_seconds'      => $stop->estimated_travel_seconds,
                    ]);
            }
        });
    }

    private function nearestNeighbor(
        float $startLatitude,
        float $startLongitude,
        array $stops
    ): array {
        $pending          = array_values($stops);
        $ordered          = [];
        $currentLatitude  = $startLatitude;
        $currentLongitude = $startLongitude;

        while (! empty($pending)) {
            $bestIndex    = null;
            $bestScore    = null;
            $bestDistance = null;

            foreach ($pending as $index => $stop) {
                $stopLatitude  = (float) $stop->latitude;
                $stopLongitude = (float) $stop->longitude;

                if (! $this->hasValidCoordinates($stopLatitude, $stopLongitude)) {
                    continue;
                }

                $distance = $this->haversine(
                    $currentLatitude,
                    $currentLongitude,
                    $stopLatitude,
                    $stopLongitude
                );

                $priority       = (int) ($stop->priority ?? 5);
                $priorityFactor = 1 - ((11 - $priority) * 0.03);
                $score          = $distance * max(0.5, $priorityFactor);

                if ($bestScore === null || $score < $bestScore) {
                    $bestScore    = $score;
                    $bestDistance = $distance;
                    $bestIndex    = $index;
                }
            }

            if ($bestIndex === null) {
                break;
            }

            /** @var DeliveryStop $selected */
            $selected                                = $pending[$bestIndex];
            $selected->distance_from_previous_meters = (int) round($bestDistance);
            $selected->estimated_travel_seconds      = $this->estimateTravelSeconds(
                (int) round($bestDistance)
            );

            $ordered[]        = $selected;
            $currentLatitude  = (float) $selected->latitude;
            $currentLongitude = (float) $selected->longitude;

            unset($pending[$bestIndex]);
            $pending = array_values($pending);
        }

        return $ordered;
    }

    private function calculateRouteTimeWithStopDuration(
        Collection $stops,
        int $defaultStopMinutes = 4
    ): array {
        $validStops = $stops
            ->filter(function (array $stop): bool {
                return isset($stop['estimated_travel_seconds']) && is_numeric($stop['estimated_travel_seconds']);
            })
            ->values();

        $totalTravelSeconds = (int) $validStops->sum('estimated_travel_seconds');
        $totalStops         = $validStops->count();

        $defaultStopSeconds = $defaultStopMinutes * 60;

        $totalServiceSeconds = (int) $validStops->sum(function (array $stop) use ($defaultStopSeconds): int {
            $serviceTimeSeconds = isset($stop['service_time_seconds']) && is_numeric($stop['service_time_seconds'])
                ? (int) $stop['service_time_seconds']
                : 0;

            return $serviceTimeSeconds > 0 ? $serviceTimeSeconds : $defaultStopSeconds;
        });

        $grandTotalSeconds = $totalTravelSeconds + $totalServiceSeconds;

        return [
            'total_stops'                       => $totalStops,
            'default_stop_minutes_per_delivery' => $defaultStopMinutes,

            'travel_only'                       => [
                'seconds'   => $totalTravelSeconds,
                'formatted' => $this->formatDuration($totalTravelSeconds),
            ],

            'stops_only'                        => [
                'seconds'   => $totalServiceSeconds,
                'formatted' => $this->formatDuration($totalServiceSeconds),
            ],

            'total_with_stops'                  => [
                'seconds'           => $grandTotalSeconds,
                'days'              => intdiv($grandTotalSeconds, 86400),
                'hours'             => intdiv($grandTotalSeconds % 86400, 3600),
                'minutes'           => intdiv(($grandTotalSeconds % 3600), 60),
                'seconds_remainder' => $grandTotalSeconds % 60,
                'formatted'         => $this->formatDuration($grandTotalSeconds),
            ],
        ];
    }

    public function formatDuration(int $totalSeconds): string
    {
        $days               = intdiv($totalSeconds, 86400);
        $remainingAfterDays = $totalSeconds % 86400;

        $hours               = intdiv($remainingAfterDays, 3600);
        $remainingAfterHours = $remainingAfterDays % 3600;

        $minutes = intdiv($remainingAfterHours, 60);
        $seconds = $remainingAfterHours % 60;

        $parts = [];

        if ($days > 0) {
            $parts[] = $days . ' dia' . ($days > 1 ? 's' : '');
        }

        if ($hours > 0) {
            $parts[] = $hours . ' hora' . ($hours > 1 ? 's' : '');
        }

        if ($minutes > 0) {
            $parts[] = $minutes . ' minuto' . ($minutes > 1 ? 's' : '');
        }

        if ($seconds > 0 || empty($parts)) {
            $parts[] = $seconds . ' segundo' . ($seconds > 1 ? 's' : '');
        }

        return implode(', ', $parts);
    }

    private function resolveServiceTimeSeconds(array $delivery): int
    {
        $serviceTimeSeconds = isset($delivery['service_time_seconds']) && is_numeric($delivery['service_time_seconds'])
            ? (int) $delivery['service_time_seconds']
            : 0;

        return $serviceTimeSeconds > 0
            ? $serviceTimeSeconds
            : self::DEFAULT_SERVICE_TIME_SECONDS;
    }

    private function hasValidCoordinates(float $latitude, float $longitude): bool
    {
        return $latitude >= -90
        && $latitude <= 90
        && $longitude >= -180
        && $longitude <= 180
        && ! ($latitude == 0.0 && $longitude == 0.0);
    }

    private function buildGoogleMapsUrl(float $latitude, float $longitude): string
    {
        return sprintf(
            'https://www.google.com/maps/dir/?api=1&origin=Current+Location&destination=%F,%F',
            $latitude,
            $longitude
        );
    }

    private function buildWazeUrl(float $latitude, float $longitude): string
    {
        return sprintf(
            'https://waze.com/ul?ll=%F,%F&navigate=yes',
            $latitude,
            $longitude
        );
    }

    private function buildMapsMeUrl(float $latitude, float $longitude): string
    {
        return sprintf(
            'mapsme://route?sll=0,0&saddr=&dll=%F,%F&daddr=',
            $latitude,
            $longitude
        );
    }

    private function estimateTravelSeconds(int $distanceMeters): int
    {
        return (int) max(1, round($distanceMeters / self::AVERAGE_SPEED_METERS_PER_SECOND));
    }

    private function haversine(
        float $latitude1,
        float $longitude1,
        float $latitude2,
        float $longitude2
    ): float {
        $dLat = deg2rad($latitude2 - $latitude1);
        $dLng = deg2rad($longitude2 - $longitude1);

        $a = sin($dLat / 2) * sin($dLat / 2)
         + cos(deg2rad($latitude1)) * cos(deg2rad($latitude2))
         * sin($dLng / 2) * sin($dLng / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return self::EARTH_RADIUS_METERS * $c;
    }
}
