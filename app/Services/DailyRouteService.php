<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\RecalculateDailyRouteJob;
use App\Models\DeliveryDay;
use App\Models\DeliveryStop;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class DailyRouteService
{
    private const EARTH_RADIUS_METERS             = 6_371_000.0;
    private const AVERAGE_SPEED_METERS_PER_SECOND = 8.33;
    private const DEFAULT_SERVICE_TIME_SECONDS    = 600; // 10 minutos por pacote

    private const MIN_PRIORITY              = 1;
    private const MAX_PRIORITY              = 5;
    private const PRIORITY_WEIGHT_PER_LEVEL = 0.03;

    // Mesmo ponto geográfico, ainda que o endereço tenha formatação diferente.
    private const COORDINATE_ONLY_GROUPING_RADIUS_METERS = 5.0;

    // Pequena diferença de geocodificação, desde que o endereço seja o mesmo.
    private const SAME_ADDRESS_GROUPING_RADIUS_METERS = 50.0;

    private const FLOAT_EPSILON = 0.000001;

    public function startDay(int $userId, array $data): DeliveryDay
    {
        $operationDate = trim((string) ($data['operation_date'] ?? ''));

        if ($operationDate === '') {
            throw new InvalidArgumentException('A data da operação é obrigatória.');
        }

        if (! isset($data['deliveries']) || ! is_array($data['deliveries'])) {
            throw new InvalidArgumentException('O campo deliveries deve ser uma lista.');
        }

        $day = DB::transaction(function () use ($userId, $data, $operationDate): DeliveryDay {
            $day = DeliveryDay::query()->updateOrCreate(
                [
                    'user_id' => $userId,
                    'operation_date' => $operationDate,
                ],
                array_merge(
                    ['status' => 'open'],
                    $this->positionAttributes($data['current_position'] ?? null)
                )
            );

            $this->syncDeliveries($day, $data['deliveries']);

            /** @var DeliveryDay $fresh */
            $fresh = $day->fresh();

            return $fresh;
        }, 3);

        $this->scheduleRouteRecalculation($userId, $operationDate, 0);

        return $day;
    }

    public function updateCurrentPosition(
        int $userId,
        string $operationDate,
        float $latitude,
        float $longitude
    ): DeliveryDay {
        $this->assertCoordinates($latitude, $longitude);

        $day = DB::transaction(function () use (
            $userId,
            $operationDate,
            $latitude,
            $longitude
        ): DeliveryDay {
            $day = $this->findDayOrFail($userId, $operationDate, true);

            $day->update([
                'current_latitude' => $latitude,
                'current_longitude' => $longitude,
                'last_position_at' => now(),
            ]);

            /** @var DeliveryDay $fresh */
            $fresh = $day->fresh();

            return $fresh;
        }, 3);

        $this->scheduleRouteRecalculation($userId, $operationDate, 10);

        return $day;
    }

    /** Conclui somente um pacote. */
    public function completeStop(
        int $userId,
        string $operationDate,
        string $deliveryId
    ): DeliveryDay {
        $day = DB::transaction(function () use (
            $userId,
            $operationDate,
            $deliveryId
        ): DeliveryDay {
            $day = $this->findDayOrFail($userId, $operationDate, true);
            $stops = $this->loadStopsByDeliveryIdsOrFail($day, [$deliveryId]);

            $this->markStopsCompleted($stops);

            /** @var DeliveryDay $fresh */
            $fresh = $day->fresh();

            return $fresh;
        }, 3);

        $this->scheduleRouteRecalculation($userId, $operationDate, 0);

        return $day;
    }

    /**
     * Conclui todos os pacotes de uma parada agrupada.
     * Use o campo delivery_ids retornado por getCurrentRoute().
     *
     * @param array<int, string> $deliveryIds
     */
    public function completeLocation(
        int $userId,
        string $operationDate,
        array $deliveryIds
    ): DeliveryDay {
        $day = DB::transaction(function () use (
            $userId,
            $operationDate,
            $deliveryIds
        ): DeliveryDay {
            $day = $this->findDayOrFail($userId, $operationDate, true);
            $stops = $this->loadStopsByDeliveryIdsOrFail($day, $deliveryIds);

            $this->assertSingleLocation($stops);
            $this->markStopsCompleted($stops);

            /** @var DeliveryDay $fresh */
            $fresh = $day->fresh();

            return $fresh;
        }, 3);

        $this->scheduleRouteRecalculation($userId, $operationDate, 0);

        return $day;
    }

    public function recalculateRouteForDay(int $userId, string $operationDate): void
    {
        $day = $this->findDayOrFail($userId, $operationDate);

        if ($day->current_latitude === null || $day->current_longitude === null) {
            return;
        }

        $startLatitude = (float) $day->current_latitude;
        $startLongitude = (float) $day->current_longitude;

        if (! $this->validCoordinates($startLatitude, $startLongitude)) {
            return;
        }

        /** @var array<int, DeliveryStop> $pendingStops */
        $pendingStops = DeliveryStop::query()
            ->where('delivery_day_id', $day->id)
            ->where('status', 'pending')
            ->get()
            ->all();

        [$validStops, $invalidStops] = $this->partitionStops($pendingStops);

        $orderedGroups = $validStops === []
            ? []
            : $this->nearestNeighborByLocation(
                $startLatitude,
                $startLongitude,
                $this->groupStopsByLocation($validStops)
            );

        DB::transaction(function () use ($day, $invalidStops, $orderedGroups): void {
            $lockedDay = DeliveryDay::query()
                ->whereKey($day->id)
                ->lockForUpdate()
                ->first();

            if ($lockedDay === null) {
                throw new RuntimeException('Dia de operação não encontrado.');
            }

            $this->clearRouteMetadata($invalidStops);
            $this->persistRouteGroups($orderedGroups);
        }, 3);
    }

    public function getCurrentRoute(int $userId, string $operationDate): array
    {
        $day = $this->findDayOrFail($userId, $operationDate);

        $pendingStops = DeliveryStop::query()
            ->where('delivery_day_id', $day->id)
            ->where('status', 'pending')
            ->get()
            ->all();

        $groups = $this->groupStopsByLocation($pendingStops);
        $groups = $this->sortGroupsBySequence($groups);
        $stops  = $this->buildRouteResponseStops($day, $groups);

        return [
            'operation_date' => $day->operation_date->toDateString(),
            'current_position' => [
                'latitude' => $day->current_latitude !== null
                    ? (float) $day->current_latitude
                    : null,
                'longitude' => $day->current_longitude !== null
                    ? (float) $day->current_longitude
                    : null,
                'last_position_at' => $day->last_position_at?->toDateTimeString(),
            ],
            'estimated_time' => $this->calculateRouteSummary($stops),
            'stops' => $stops->all(),
        ];
    }

    public function formatDuration(int $totalSeconds): string
    {
        $totalSeconds = max(0, $totalSeconds);
        $days         = intdiv($totalSeconds, 86_400);
        $hours        = intdiv($totalSeconds % 86_400, 3_600);
        $minutes      = intdiv($totalSeconds % 3_600, 60);
        $seconds      = $totalSeconds % 60;
        $parts        = [];

        if ($days > 0) {
            $parts[] = $days . ' dia' . ($days !== 1 ? 's' : '');
        }

        if ($hours > 0) {
            $parts[] = $hours . ' hora' . ($hours !== 1 ? 's' : '');
        }

        if ($minutes > 0) {
            $parts[] = $minutes . ' minuto' . ($minutes !== 1 ? 's' : '');
        }

        if ($seconds > 0 || $parts === []) {
            $parts[] = $seconds . ' segundo' . ($seconds !== 1 ? 's' : '');
        }

        return implode(', ', $parts);
    }

    private function scheduleRouteRecalculation(
        int $userId,
        string $operationDate,
        int $delaySeconds
    ): void {
        $key = sprintf(
            'daily-route:recalculation:pending:%d:%s',
            $userId,
            $operationDate
        );

        if (! Cache::store('redis')->add(
            $key,
            true,
            now()->addSeconds(max(30, $delaySeconds + 30))
        )) {
            return;
        }

        RecalculateDailyRouteJob::dispatch($userId, $operationDate)
            ->onConnection('redis')
            ->onQueue('route-optimization')
            ->delay(now()->addSeconds($delaySeconds));
    }

    private function syncDeliveries(DeliveryDay $day, array $deliveries): void
    {
        $prepared = [];

        foreach ($deliveries as $index => $delivery) {
            if (! is_array($delivery)) {
                throw new InvalidArgumentException(
                    sprintf('A entrega do índice %d possui formato inválido.', $index)
                );
            }

            $deliveryId = $this->resolveDeliveryId($delivery);

            if (isset($prepared[$deliveryId])) {
                throw new InvalidArgumentException(
                    sprintf('O ID de entrega "%s" está duplicado.', $deliveryId)
                );
            }

            $prepared[$deliveryId] = $this->stopAttributes($delivery, $deliveryId);
        }

        if ($prepared === []) {
            return;
        }

        /** @var Collection<string, DeliveryStop> $existing */
        $existing = $day->stops()
            ->whereIn('external_delivery_id', array_keys($prepared))
            ->get()
            ->keyBy(static fn (DeliveryStop $stop): string => (string) $stop->external_delivery_id);

        foreach ($prepared as $deliveryId => $attributes) {
            /** @var DeliveryStop|null $stop */
            $stop = $existing->get($deliveryId);

            if ($stop === null) {
                $day->stops()->create(array_merge([
                    'external_delivery_id' => $deliveryId,
                    'status' => 'pending',
                ], $attributes));

                continue;
            }

            if ($stop->status === 'completed') {
                continue;
            }

            $stop->update(array_merge($attributes, [
                'status' => 'pending',
                'completed_at' => null,
            ]));
        }
    }

    private function stopAttributes(array $delivery, string $deliveryId): array
    {
        if (! array_key_exists('latitude', $delivery)
            || ! array_key_exists('longitude', $delivery)) {
            throw new InvalidArgumentException(
                sprintf('A entrega "%s" não possui latitude e longitude.', $deliveryId)
            );
        }

        $latitude  = (float) $delivery['latitude'];
        $longitude = (float) $delivery['longitude'];
        $this->assertCoordinates($latitude, $longitude);

        $payload       = $delivery;
        $payload['id'] = $deliveryId;

        return [
            'address' => $this->nullableString($delivery['address'] ?? null),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'city' => $this->nullableString($delivery['city'] ?? null),
            'priority' => $this->normalizePriority(
                (int) ($delivery['priority'] ?? self::MAX_PRIORITY)
            ),
            'service_time_seconds' => $this->resolveServiceSeconds($delivery),
            'payload' => $payload,
        ];
    }

    private function positionAttributes(mixed $position): array
    {
        if ($position === null) {
            return [];
        }

        if (! is_array($position)
            || ! array_key_exists('latitude', $position)
            || ! array_key_exists('longitude', $position)) {
            throw new InvalidArgumentException(
                'A posição atual deve conter latitude e longitude.'
            );
        }

        $latitude  = (float) $position['latitude'];
        $longitude = (float) $position['longitude'];
        $this->assertCoordinates($latitude, $longitude);

        return [
            'current_latitude' => $latitude,
            'current_longitude' => $longitude,
            'last_position_at' => now(),
        ];
    }

    /**
     * @param array<int, DeliveryStop> $stops
     * @return array{0: array<int, DeliveryStop>, 1: array<int, DeliveryStop>}
     */
    private function partitionStops(array $stops): array
    {
        $valid   = [];
        $invalid = [];

        foreach ($stops as $stop) {
            if ($this->validCoordinates(
                (float) $stop->latitude,
                (float) $stop->longitude
            )) {
                $valid[] = $stop;
            } else {
                $invalid[] = $stop;
            }
        }

        return [$valid, $invalid];
    }

    /**
     * @param array<int, DeliveryStop> $stops
     * @return array<int, array<string, mixed>>
     */
    private function groupStopsByLocation(array $stops): array
    {
        usort($stops, fn (DeliveryStop $a, DeliveryStop $b): int => $this->compareStops($a, $b));

        $rawGroups = [];

        foreach ($stops as $stop) {
            if (! $this->validCoordinates(
                (float) $stop->latitude,
                (float) $stop->longitude
            )) {
                continue;
            }

            $groupIndex = $this->matchingGroupIndex($stop, $rawGroups);

            if ($groupIndex === null) {
                $rawGroups[] = ['anchor' => $stop, 'stops' => [$stop]];
            } else {
                $rawGroups[$groupIndex]['stops'][] = $stop;
            }
        }

        return array_values(array_map(
            fn (array $group): array => $this->finalizeGroup($group['stops']),
            $rawGroups
        ));
    }

    private function compareStops(DeliveryStop $a, DeliveryStop $b): int
    {
        $comparison = $this->normalizeAddress($a->address)
        <=> $this->normalizeAddress($b->address);

        if ($comparison !== 0) {
            return $comparison;
        }

        $comparison = (float) $a->latitude <=> (float) $b->latitude;

        if ($comparison !== 0) {
            return $comparison;
        }

        $comparison = (float) $a->longitude <=> (float) $b->longitude;

        return $comparison !== 0
            ? $comparison
            : (string) $a->external_delivery_id
        <=> (string) $b->external_delivery_id;
    }

    /**
     * @param array<int, array{anchor: DeliveryStop, stops: array<int, DeliveryStop>}> $groups
     */
    private function matchingGroupIndex(DeliveryStop $candidate, array $groups): ?int
    {
        $bestIndex    = null;
        $bestDistance = null;

        foreach ($groups as $index => $group) {
            /** @var DeliveryStop $anchor */
            $anchor = $group['anchor'];

            if (! $this->sameLocation($candidate, $anchor)) {
                continue;
            }

            $distance = $this->distanceBetweenStops($candidate, $anchor);

            if ($bestDistance === null || $distance < $bestDistance) {
                $bestIndex    = $index;
                $bestDistance = $distance;
            }
        }

        return $bestIndex;
    }

    private function sameLocation(DeliveryStop $a, DeliveryStop $b): bool
    {
        $distance = $this->distanceBetweenStops($a, $b);

        if ($distance <= self::COORDINATE_ONLY_GROUPING_RADIUS_METERS) {
            return true;
        }

        if ($distance > self::SAME_ADDRESS_GROUPING_RADIUS_METERS) {
            return false;
        }

        $addressA = $this->normalizeAddress($a->address);
        $addressB = $this->normalizeAddress($b->address);

        return $addressA !== ''
        && $addressA === $addressB
        && $this->compatibleCities($a->city, $b->city);
    }

    private function compatibleCities(?string $a, ?string $b): bool
    {
        $cityA = $this->normalizeText($a);
        $cityB = $this->normalizeText($b);

        return $cityA === '' || $cityB === '' || $cityA === $cityB;
    }

    /**
     * @param array<int, DeliveryStop> $stops
     * @return array<string, mixed>
     */
    private function finalizeGroup(array $stops): array
    {
        $stops          = $this->sortStopsInGroup($stops);
        $representative = $this->selectRepresentative($stops);
        $sequences      = [];
        $addresses      = [];
        $serviceSeconds = 0;
        $priority       = self::MAX_PRIORITY;

        foreach ($stops as $stop) {
            if ($stop->planned_sequence !== null) {
                $sequences[] = (int) $stop->planned_sequence;
            }

            $address = $this->nullableString($stop->address);

            if ($address !== null) {
                $addresses[$this->normalizeAddress($address)] = $address;
            }

            $priority = min(
                $priority,
                $this->normalizePriority((int) $stop->priority)
            );

            $serviceSeconds += $this->persistedServiceSeconds($stop);
        }

        return [
            'location_id' => $this->locationId($stops, $representative),
            'representative' => $representative,
            'stops' => $stops,
            'latitude' => (float) $representative->latitude,
            'longitude' => (float) $representative->longitude,
            'address' => $this->firstGroupValue($stops, $representative, 'address'),
            'addresses' => array_values($addresses),
            'city' => $this->firstGroupValue($stops, $representative, 'city'),
            'priority' => $priority,
            'delivery_count' => count($stops),
            'service_time_seconds' => $serviceSeconds,
            'planned_sequence' => $sequences === [] ? null : min($sequences),
            'distance_from_previous_meters' => null,
            'estimated_travel_seconds' => null,
        ];
    }

    /** @param array<int, DeliveryStop> $stops */
    private function selectRepresentative(array $stops): DeliveryStop
    {
        if (count($stops) === 1) {
            return $stops[0];
        }

        $best            = null;
        $bestDistanceSum = null;

        foreach ($stops as $candidate) {
            $distanceSum = 0.0;

            foreach ($stops as $other) {
                if ((string) $candidate->id === (string) $other->id) {
                    continue;
                }

                $distanceSum += $this->distanceBetweenStops($candidate, $other);
            }

            if ($best === null
                || $distanceSum < $bestDistanceSum
                || (
                    abs($distanceSum - (float) $bestDistanceSum) <= self::FLOAT_EPSILON
                    && $this->compareRepresentative($candidate, $best) < 0
                )) {
                $best            = $candidate;
                $bestDistanceSum = $distanceSum;
            }
        }

        /** @var DeliveryStop $best */
        return $best;
    }

    private function compareRepresentative(DeliveryStop $a, DeliveryStop $b): int
    {
        $comparison = $this->normalizePriority((int) $a->priority)
        <=> $this->normalizePriority((int) $b->priority);

        return $comparison !== 0
            ? $comparison
            : (string) $a->external_delivery_id
        <=> (string) $b->external_delivery_id;
    }

    /**
     * @param array<int, DeliveryStop> $stops
     * @return array<int, DeliveryStop>
     */
    private function sortStopsInGroup(array $stops): array
    {
        usort($stops, function (DeliveryStop $a, DeliveryStop $b): int {
            $comparison = $this->normalizePriority((int) $a->priority)
            <=> $this->normalizePriority((int) $b->priority);

            return $comparison !== 0
                ? $comparison
                : (string) $a->external_delivery_id
            <=> (string) $b->external_delivery_id;
        });

        return array_values($stops);
    }

    /** @param array<int, DeliveryStop> $stops */
    private function locationId(array $stops, DeliveryStop $representative): string
    {
        $addresses = collect($stops)
            ->map(fn (DeliveryStop $stop): string => $this->normalizeAddress($stop->address))
            ->filter(static fn (string $address): bool => $address !== '')
            ->unique()
            ->values();

        $identity = $addresses->count() === 1
            ? implode('|', [
                'address',
                $this->normalizeText($representative->city),
                (string) $addresses->first(),
                sprintf('%.4F', (float) $representative->latitude),
                sprintf('%.4F', (float) $representative->longitude),
            ])
            : sprintf(
                'coordinate|%.5F|%.5F',
                (float) $representative->latitude,
                (float) $representative->longitude
            );

        return 'loc_' . substr(hash('sha256', $identity), 0, 24);
    }

    /**
     * @param array<int, DeliveryStop> $stops
     */
    private function firstGroupValue(
        array $stops,
        DeliveryStop $representative,
        string $attribute
    ): ?string {
        $value = $this->nullableString($representative->{$attribute});

        if ($value !== null) {
            return $value;
        }

        foreach ($stops as $stop) {
            $value = $this->nullableString($stop->{$attribute});

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $groups
     * @return array<int, array<string, mixed>>
     */
    private function nearestNeighborByLocation(
        float $startLatitude,
        float $startLongitude,
        array $groups
    ): array {
        $pending          = array_values($groups);
        $ordered          = [];
        $currentLatitude  = $startLatitude;
        $currentLongitude = $startLongitude;

        while ($pending !== []) {
            $best = null;

            foreach ($pending as $index => $group) {
                $distance = $this->haversine(
                    $currentLatitude,
                    $currentLongitude,
                    (float) $group['latitude'],
                    (float) $group['longitude']
                );

                $candidate = [
                    'index' => $index,
                    'distance' => $distance,
                    'score' => $this->routeScore(
                        $distance,
                        (int) $group['priority']
                    ),
                    'priority' => (int) $group['priority'],
                    'delivery_count' => (int) $group['delivery_count'],
                    'location_id' => (string) $group['location_id'],
                ];

                if ($best === null || $this->betterCandidate($candidate, $best)) {
                    $best = $candidate;
                }
            }

            if ($best === null) {
                break;
            }

            $selected       = $pending[$best['index']];
            $distanceMeters = (int) round($best['distance']);

            $selected['planned_sequence']              = count($ordered) + 1;
            $selected['distance_from_previous_meters'] = $distanceMeters;
            $selected['estimated_travel_seconds']      = $this->travelSeconds(
                $distanceMeters
            );

            $ordered[]        = $selected;
            $currentLatitude  = (float) $selected['latitude'];
            $currentLongitude = (float) $selected['longitude'];

            unset($pending[$best['index']]);
            $pending = array_values($pending);
        }

        return $ordered;
    }

    private function routeScore(float $distanceMeters, int $priority): float
    {
        $priority       = $this->normalizePriority($priority);
        $priorityFactor = 1 - (
            (11 - $priority) * self::PRIORITY_WEIGHT_PER_LEVEL
        );

        return $distanceMeters * max(0.5, $priorityFactor);
    }

    private function betterCandidate(array $candidate, array $best): bool
    {
        $difference = (float) $candidate['score'] - (float) $best['score'];

        if (abs($difference) > self::FLOAT_EPSILON) {
            return $difference < 0;
        }

        $difference = (float) $candidate['distance'] - (float) $best['distance'];

        if (abs($difference) > self::FLOAT_EPSILON) {
            return $difference < 0;
        }

        if ((int) $candidate['priority'] !== (int) $best['priority']) {
            return (int) $candidate['priority'] < (int) $best['priority'];
        }

        if ((int) $candidate['delivery_count'] !== (int) $best['delivery_count']) {
            return (int) $candidate['delivery_count'] > (int) $best['delivery_count'];
        }

        return (string) $candidate['location_id'] < (string) $best['location_id'];
    }

    /** @param array<int, array<string, mixed>> $groups */
    private function persistRouteGroups(array $groups): void
    {
        $now = now();

        foreach ($groups as $group) {
            /** @var DeliveryStop $representative */
            $representative = $group['representative'];

            /** @var array<int, DeliveryStop> $stops */
            $stops = $group['stops'];

            foreach ($stops as $stop) {
                $isRepresentative = (string) $stop->id === (string) $representative->id;

                $sequence = (int) $group['planned_sequence'];
                $distance = $isRepresentative
                    ? (int) $group['distance_from_previous_meters']
                    : 0;
                $travel = $isRepresentative
                    ? (int) $group['estimated_travel_seconds']
                    : 0;

                if (
                    (int) $stop->planned_sequence === $sequence
                    && (int) ($stop->distance_from_previous_meters ?? 0) === $distance
                    && (int) ($stop->estimated_travel_seconds ?? 0) === $travel
                ) {
                    continue;
                }

                DeliveryStop::query()
                    ->whereKey($stop->id)
                    ->where('status', 'pending')
                    ->update([
                        'planned_sequence' => $sequence,
                        'distance_from_previous_meters' => $distance,
                        'estimated_travel_seconds' => $travel,
                        'updated_at' => $now,
                    ]);
            }
        }
    }

    /** @param array<int, DeliveryStop> $stops */
    private function clearRouteMetadata(array $stops): void
    {
        $stopIds = array_values(array_unique(array_map(
            static fn (DeliveryStop $stop): int => (int) $stop->id,
            $stops
        )));

        if ($stopIds === []) {
            return;
        }

        DeliveryStop::query()
            ->whereIn('id', $stopIds)
            ->update([
                'planned_sequence' => null,
                'distance_from_previous_meters' => null,
                'estimated_travel_seconds' => null,
                'updated_at' => now(),
            ]);
    }

    /**
     * @param array<int, array<string, mixed>> $groups
     * @return array<int, array<string, mixed>>
     */
    private function sortGroupsBySequence(array $groups): array
    {
        usort($groups, static function (array $a, array $b): int {
            $sequenceA  = $a['planned_sequence'] ?? PHP_INT_MAX;
            $sequenceB  = $b['planned_sequence'] ?? PHP_INT_MAX;
            $comparison = (int) $sequenceA <=> (int) $sequenceB;

            return $comparison !== 0
                ? $comparison
                : (string) $a['location_id'] <=> (string) $b['location_id'];
        });

        return array_values($groups);
    }

    /**
     * @param array<int, array<string, mixed>> $groups
     * @return Collection<int, array<string, mixed>>
     */
    private function buildRouteResponseStops(
        DeliveryDay $day,
        array $groups
    ): Collection {
        $hasPosition = $day->current_latitude !== null
        && $day->current_longitude !== null
        && $this->validCoordinates(
            (float) $day->current_latitude,
            (float) $day->current_longitude
        );

        $currentLatitude  = $hasPosition ? (float) $day->current_latitude : null;
        $currentLongitude = $hasPosition ? (float) $day->current_longitude : null;
        $response         = [];

        foreach ($groups as $index => $group) {
            $distanceMeters         = null;
            $estimatedTravelSeconds = null;

            if ($currentLatitude !== null && $currentLongitude !== null) {
                $distanceMeters = (int) round($this->haversine(
                    $currentLatitude,
                    $currentLongitude,
                    (float) $group['latitude'],
                    (float) $group['longitude']
                ));
                $estimatedTravelSeconds = $this->travelSeconds($distanceMeters);
                $currentLatitude        = (float) $group['latitude'];
                $currentLongitude       = (float) $group['longitude'];
            } else {
                /** @var DeliveryStop $representative */
                $representative = $group['representative'];
                $distanceMeters = $representative->distance_from_previous_meters !== null
                    ? (int) $representative->distance_from_previous_meters
                    : null;
                $estimatedTravelSeconds = $representative->estimated_travel_seconds !== null
                    ? (int) $representative->estimated_travel_seconds
                    : null;
            }

            $response[] = $this->mapGroupToResponse(
                $group,
                $index + 1,
                $distanceMeters,
                $estimatedTravelSeconds
            );
        }

        return collect($response);
    }

    private function mapGroupToResponse(
        array $group,
        int $sequence,
        ?int $distanceMeters,
        ?int $estimatedTravelSeconds
    ): array {
        /** @var DeliveryStop $representative */
        $representative = $group['representative'];

        /** @var array<int, DeliveryStop> $groupStops */
        $groupStops = $group['stops'];

        $deliveries = array_map(
            fn (DeliveryStop $stop): array => $this->mapDelivery($stop),
            $groupStops
        );

        $latitude  = (float) $group['latitude'];
        $longitude = (float) $group['longitude'];

        return [
            // Compatibilidade: ainda é um delivery_id válido.
            'id' => (string) $representative->external_delivery_id,
            'location_id' => (string) $group['location_id'],
            'address' => $group['address'],
            'addresses' => $group['addresses'],
            'latitude' => $latitude,
            'longitude' => $longitude,
            'city' => $group['city'],
            'priority' => (int) $group['priority'],
            'planned_sequence' => $sequence,
            'distance_from_previous_meters' => $distanceMeters,
            'estimated_travel_seconds' => $estimatedTravelSeconds,
            'service_time_seconds' => (int) $group['service_time_seconds'],
            'status' => 'pending',
            'is_grouped' => (int) $group['delivery_count'] > 1,
            'delivery_count' => (int) $group['delivery_count'],
            'delivery_ids' => array_column($deliveries, 'id'),
            'deliveries' => $deliveries,
            'navigation' => [
                'google_maps' => $this->googleMapsUrl($latitude, $longitude),
                'waze' => $this->wazeUrl($latitude, $longitude),
                'maps_me' => $this->mapsMeUrl($latitude, $longitude),
            ],
        ];
    }

    private function mapDelivery(DeliveryStop $stop): array
    {
        return [
            'id' => (string) $stop->external_delivery_id,
            'address' => $stop->address,
            'latitude' => (float) $stop->latitude,
            'longitude' => (float) $stop->longitude,
            'city' => $stop->city,
            'priority' => $this->normalizePriority((int) $stop->priority),
            'service_time_seconds' => $this->persistedServiceSeconds($stop),
            'status' => $stop->status,
            'payload' => $stop->payload,
        ];
    }

    private function calculateRouteSummary(Collection $stops): array
    {
        $travelSeconds = (int) $stops->sum(
            static fn (array $stop): int =>
            isset($stop['estimated_travel_seconds'])
            && is_numeric($stop['estimated_travel_seconds'])
                ? max(0, (int) $stop['estimated_travel_seconds'])
                : 0
        );

        $totalLocations  = $stops->count();
        $totalDeliveries = (int) $stops->sum(
            static fn (array $stop): int =>
            max(1, (int) ($stop['delivery_count'] ?? 1))
        );

        $groupedLocations = $stops->filter(
            static fn (array $stop): bool =>
            (int) ($stop['delivery_count'] ?? 1) > 1
        )->count();

        $deliveriesInGroupedLocations = (int) $stops->sum(
            static fn (array $stop): int =>
            (int) ($stop['delivery_count'] ?? 1) > 1
                ? (int) $stop['delivery_count']
                : 0
        );

        // Tempo operacional permanece por pacote; deslocamento é por local.
        $serviceSeconds = (int) $stops->sum(
            static fn (array $stop): int => max(
                0,
                (int) ($stop['service_time_seconds'] ?? self::DEFAULT_SERVICE_TIME_SECONDS)
            )
        );

        $totalSeconds = $travelSeconds + $serviceSeconds;

        return [
            // Mantido por compatibilidade; agora significa locais físicos.
            'total_stops' => $totalLocations,
            'total_locations' => $totalLocations,
            'total_deliveries' => $totalDeliveries,
            'grouped_locations' => $groupedLocations,
            'deliveries_in_grouped_locations' => $deliveriesInGroupedLocations,
            'duplicate_stops_eliminated' => max(
                0,
                $totalDeliveries - $totalLocations
            ),
            'default_stop_minutes_per_delivery' => intdiv(
                self::DEFAULT_SERVICE_TIME_SECONDS,
                60
            ),
            'travel_only' => [
                'seconds' => $travelSeconds,
                'formatted' => $this->formatDuration($travelSeconds),
            ],
            'stops_only' => [
                'seconds' => $serviceSeconds,
                'formatted' => $this->formatDuration($serviceSeconds),
            ],
            'total_with_stops' => [
                'seconds' => $totalSeconds,
                'days' => intdiv($totalSeconds, 86_400),
                'hours' => intdiv($totalSeconds % 86_400, 3_600),
                'minutes' => intdiv($totalSeconds % 3_600, 60),
                'seconds_remainder' => $totalSeconds % 60,
                'formatted' => $this->formatDuration($totalSeconds),
            ],
        ];
    }

    /**
     * @param array<int, mixed> $deliveryIds
     * @return Collection<int, DeliveryStop>
     */
    private function loadStopsByDeliveryIdsOrFail(
        DeliveryDay $day,
        array $deliveryIds
    ): Collection {
        $ids = collect($deliveryIds)
            ->map(static fn (mixed $id): string => trim((string) $id))
            ->filter(static fn (string $id): bool => $id !== '')
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            throw new InvalidArgumentException(
                'Informe ao menos uma entrega para conclusão.'
            );
        }

        /** @var Collection<int, DeliveryStop> $stops */
        $stops = DeliveryStop::query()
            ->where('delivery_day_id', $day->id)
            ->whereIn('external_delivery_id', $ids->all())
            ->lockForUpdate()
            ->get();

        $foundIds = $stops
            ->pluck('external_delivery_id')
            ->map(static fn (mixed $id): string => (string) $id);

        $missing = $ids->diff($foundIds);

        if ($missing->isNotEmpty()) {
            throw new RuntimeException(
                'Entrega(s) não encontrada(s): ' . $missing->implode(', ')
            );
        }

        return $stops;
    }

    /** @param Collection<int, DeliveryStop> $stops */
    private function assertSingleLocation(Collection $stops): void
    {
        if (count($this->groupStopsByLocation($stops->all())) !== 1) {
            throw new InvalidArgumentException(
                'As entregas informadas não pertencem ao mesmo local físico.'
            );
        }
    }

    /** @param Collection<int, DeliveryStop> $stops */
    private function markStopsCompleted(Collection $stops): void
    {
        $stopIds = $stops
            ->filter(static fn (DeliveryStop $stop): bool => $stop->status !== 'completed')
            ->pluck('id')
            ->values()
            ->all();

        if ($stopIds === []) {
            return;
        }

        $now = now();

        DeliveryStop::query()
            ->whereIn('id', $stopIds)
            ->update([
                'status' => 'completed',
                'completed_at' => $now,
                'updated_at' => $now,
            ]);
    }

    private function findDayOrFail(
        int $userId,
        string $operationDate,
        bool $lockForUpdate = false
    ): DeliveryDay {
        $query = DeliveryDay::query()
            ->where('user_id', $userId)
            ->whereDate('operation_date', $operationDate);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $day = $query->first();

        if ($day === null) {
            throw new RuntimeException('Dia de operação não encontrado.');
        }

        return $day;
    }

    private function freshDay(DeliveryDay $day): DeliveryDay
    {
        /** @var DeliveryDay $fresh */
        $fresh = $day->fresh(['stops']);

        return $fresh;
    }

    private function resolveDeliveryId(array $delivery): string
    {
        $id = trim((string) ($delivery['id'] ?? ''));

        return $id !== '' ? $id : (string) Str::uuid();
    }

    private function resolveServiceSeconds(array $delivery): int
    {
        $seconds = isset($delivery['service_time_seconds'])
        && is_numeric($delivery['service_time_seconds'])
            ? (int) $delivery['service_time_seconds']
            : 0;

        return $seconds > 0 ? $seconds : self::DEFAULT_SERVICE_TIME_SECONDS;
    }

    private function persistedServiceSeconds(DeliveryStop $stop): int
    {
        $seconds = is_numeric($stop->service_time_seconds)
            ? (int) $stop->service_time_seconds
            : 0;

        return $seconds > 0 ? $seconds : self::DEFAULT_SERVICE_TIME_SECONDS;
    }

    private function normalizePriority(int $priority): int
    {
        return max(self::MIN_PRIORITY, min(self::MAX_PRIORITY, $priority));
    }

    private function assertCoordinates(float $latitude, float $longitude): void
    {
        if (! $this->validCoordinates($latitude, $longitude)) {
            throw new InvalidArgumentException(sprintf(
                'Coordenadas inválidas: latitude=%s, longitude=%s.',
                $latitude,
                $longitude
            ));
        }
    }

    private function validCoordinates(float $latitude, float $longitude): bool
    {
        return is_finite($latitude)
        && is_finite($longitude)
        && $latitude >= -90
        && $latitude <= 90
        && $longitude >= -180
        && $longitude <= 180
        && ! ($latitude === 0.0 && $longitude === 0.0);
    }

    private function normalizeAddress(?string $address): string
    {
        $address = $this->normalizeText($address);

        if ($address === '') {
            return '';
        }

        $address = preg_replace(
            [
                '/\bavenida\b/u',
                '/\brua\b/u',
                '/\bquadra\b/u',
                '/\bconjunto\b/u',
                '/\bbloco\b/u',
                '/\bnumero\b/u',
            ],
            ['av', 'r', 'qd', 'cj', 'bl', 'n'],
            $address
        ) ?? $address;

        return trim(preg_replace('/\s+/u', ' ', $address) ?? $address);
    }

    private function normalizeText(?string $value): string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return '';
        }

        $value = Str::lower(Str::ascii($value));
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    private function distanceBetweenStops(DeliveryStop $a, DeliveryStop $b): float
    {
        return $this->haversine(
            (float) $a->latitude,
            (float) $a->longitude,
            (float) $b->latitude,
            (float) $b->longitude
        );
    }

    private function googleMapsUrl(float $latitude, float $longitude): string
    {
        return sprintf(
            'https://www.google.com/maps/dir/?api=1&origin=Current+Location&destination=%F,%F',
            $latitude,
            $longitude
        );
    }

    private function wazeUrl(float $latitude, float $longitude): string
    {
        return sprintf(
            'https://waze.com/ul?ll=%F,%F&navigate=yes',
            $latitude,
            $longitude
        );
    }

    private function mapsMeUrl(float $latitude, float $longitude): string
    {
        return sprintf(
            'mapsme://route?sll=0,0&saddr=&dll=%F,%F&daddr=',
            $latitude,
            $longitude
        );
    }

    private function travelSeconds(int $distanceMeters): int
    {
        if ($distanceMeters <= 0) {
            return 0;
        }

        return max(
            1,
            (int) round($distanceMeters / self::AVERAGE_SPEED_METERS_PER_SECOND)
        );
    }

    private function haversine(
        float $latitude1,
        float $longitude1,
        float $latitude2,
        float $longitude2
    ): float {
        $dLat = deg2rad($latitude2 - $latitude1);
        $dLng = deg2rad($longitude2 - $longitude1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($latitude1))
            * cos(deg2rad($latitude2))
            * sin($dLng / 2) ** 2;

        $a = min(1.0, max(0.0, $a));
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return self::EARTH_RADIUS_METERS * $c;
    }
}