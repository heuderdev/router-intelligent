<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DailyRouteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class DailyRouteController extends Controller
{
    public function __construct(
        private readonly DailyRouteService $dailyRouteService
    ) {
    }

    public function startDay(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'operation_date'                    => ['required', 'date'],
            'current_position'                  => ['nullable', 'array'],
            'current_position.latitude'         => ['nullable', 'numeric', 'between:-90,90'],
            'current_position.longitude'        => ['nullable', 'numeric', 'between:-180,180'],
            'deliveries'                        => ['required', 'array', 'min:1'],
            'deliveries.*.id'                   => ['nullable', 'max:100'],
            'deliveries.*.address'              => ['nullable', 'string', 'max:255'],
            'deliveries.*.latitude'             => ['required', 'numeric', 'between:-90,90'],
            'deliveries.*.longitude'            => ['required', 'numeric', 'between:-180,180'],
            'deliveries.*.city'                 => ['nullable', 'string', 'max:255'],
            'deliveries.*.cep'                  => ['nullable', 'string', 'max:10'],
            'deliveries.*.priority'             => ['nullable', 'integer', 'min:1', 'max:10'],
            'deliveries.*.service_time_seconds' => ['nullable', 'integer', 'min:0'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        try {
            $day = $this->dailyRouteService->startDay(
                userId: (int) $request->user()->id,
                data: $validator->validated()
            );

            return response()->json([
                'message' => 'Dia iniciado com sucesso.',
                'data'    => [
                    'id'             => $day->id,
                    'operation_date' => $day->operation_date->toDateString(),
                    'status'         => $day->status,
                ],
            ], 201);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Não foi possível iniciar o dia.',
                'error'   => app()->environment('production') ? null : $e->getMessage(),
            ], 422);
        }
    }

    public function updatePosition(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'operation_date' => ['required', 'date'],
            'latitude'       => ['required', 'numeric', 'between:-90,90'],
            'longitude'      => ['required', 'numeric', 'between:-180,180'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
        

        try {
            $payload = $validator->validated();

            $day = $this->dailyRouteService->updateCurrentPosition(
                userId: (int) $request->user()->id,
                operationDate: $payload['operation_date'],
                latitude: (float) $payload['latitude'],
                longitude: (float) $payload['longitude']
            );

            return response()->json([
                'message' => 'Posição atualizada e rota recalculada.',
                'data'    => [
                    'id'                => $day->id,
                    'operation_date'    => $day->operation_date->toDateString(),
                    'current_latitude'  => (float) $day->current_latitude,
                    'current_longitude' => (float) $day->current_longitude,
                ],
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Não foi possível atualizar a posição.',
                'error'   => app()->environment('production') ? null : $e->getMessage(),
            ], 422);
        }
    }

    public function currentRoute(Request $request, string $operationDate): JsonResponse
    {
        try {
            $route = $this->dailyRouteService->getCurrentRoute(
                userId: (int) $request->user()->id,
                operationDate: $operationDate
            );

            return response()->json([
                'message' => 'Rota carregada com sucesso.',
                'data'    => $route,
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Não foi possível carregar a rota.',
                'error'   => app()->environment('production') ? null : $e->getMessage(),
            ], 422);
        }
    }

    public function completeStop(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'operation_date' => ['required', 'date'],
            'delivery_id'    => ['required'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        try {
            $payload = $validator->validated();

            $day = $this->dailyRouteService->completeStop(
                userId: 1,
                operationDate: $payload['operation_date'],
                deliveryId: (string) $payload['delivery_id']
            );

            return response()->json([
                'message' => 'Entrega concluída e rota recalculada.',
                'data'    => [
                    'id'             => $day->id,
                    'operation_date' => $day->operation_date->toDateString(),
                ],
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Não foi possível concluir a entrega.',
                'error'   => app()->environment('production') ? null : $e->getMessage(),
            ], 422);
        }
    }
}
