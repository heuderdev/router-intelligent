<?php
namespace App\Http\Controllers\Api;

use App\Events\RouteRegionChanged;
use App\Http\Controllers\Controller;
use App\Jobs\ReoptimizeDriverRouteJob;
use App\Services\RouteOptimizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class RouteOptimizationController extends Controller
{
    public function __construct(
        private readonly RouteOptimizationService $routeOptimizationService
    ) {
    }

    public function optimize(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'depot'                             => ['required', 'array'],
            'depot.latitude'                    => ['required', 'numeric', 'between:-90,90'],
            'depot.longitude'                   => ['required', 'numeric', 'between:-180,180'],

            'drivers'                           => ['required', 'array', 'min:1'],
            'drivers.*.id'                      => ['required'],
            'drivers.*.latitude'                => ['required', 'numeric', 'between:-90,90'],
            'drivers.*.longitude'               => ['required', 'numeric', 'between:-180,180'],
            'drivers.*.heading'                 => ['nullable', 'numeric', 'between:0,360'],
            'drivers.*.max_deliveries'          => ['nullable', 'integer', 'min:1'],

            'deliveries'                        => ['required', 'array', 'min:1'],
            'deliveries.*.id'                   => ['required'],
            'deliveries.*.latitude'             => ['required', 'numeric', 'between:-90,90'],
            'deliveries.*.longitude'            => ['required', 'numeric', 'between:-180,180'],
            'deliveries.*.priority'             => ['nullable', 'integer', 'min:1', 'max:10'],
            'deliveries.*.city'                 => ['nullable', 'string', 'max:255'],
            'deliveries.*.service_time_seconds' => ['nullable', 'integer', 'min:0'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        try {
            $result = $this->routeOptimizationService->optimizeForUser(
                userId: (int) $request->user()->id,
                data: $validator->validated()
            );

            return response()->json([
                'message' => 'Rotas calculadas com sucesso.',
                'data'    => $result,
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Não foi possível calcular as rotas.',
                'error'   => app()->environment('production') ? null : $e->getMessage(),
            ], 422);
        }
    }

    public function reoptimize(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'driver'                            => ['required', 'array'],
            'driver.id'                         => ['required'],
            'driver.latitude'                   => ['required', 'numeric', 'between:-90,90'],
            'driver.longitude'                  => ['required', 'numeric', 'between:-180,180'],
            'driver.heading'                    => ['nullable', 'numeric', 'between:0,360'],

            'deliveries'                        => ['required', 'array'],
            'deliveries.*.id'                   => ['required'],
            'deliveries.*.latitude'             => ['required', 'numeric', 'between:-90,90'],
            'deliveries.*.longitude'            => ['required', 'numeric', 'between:-180,180'],
            'deliveries.*.priority'             => ['nullable', 'integer', 'min:1', 'max:10'],
            'deliveries.*.city'                 => ['nullable', 'string', 'max:255'],
            'deliveries.*.service_time_seconds' => ['nullable', 'integer', 'min:0'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        try {
            $payload = $validator->validated();

            ReoptimizeDriverRouteJob::dispatch(
                userId: (int) $request->user()->id,
                driver: $payload['driver'],
                deliveries: $payload['deliveries']
            );

            event(new RouteRegionChanged(
                userId: (int) $request->user()->id,
                points: array_merge(
                    [[
                        'id'        => 'driver-' . $payload['driver']['id'],
                        'latitude'  => (float) $payload['driver']['latitude'],
                        'longitude' => (float) $payload['driver']['longitude'],
                    ]],
                    array_map(fn(array $delivery) => [
                        'id'        => 'delivery-' . $delivery['id'],
                        'latitude'  => (float) $delivery['latitude'],
                        'longitude' => (float) $delivery['longitude'],
                    ], $payload['deliveries'])
                )
            ));

            return response()->json([
                'message' => 'Reotimização enfileirada com sucesso.',
            ], 202);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Não foi possível enfileirar a reotimização.',
                'error'   => app()->environment('production') ? null : $e->getMessage(),
            ], 422);
        }
    }
}
