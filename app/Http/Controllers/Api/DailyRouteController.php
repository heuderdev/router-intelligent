<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DailyRouteService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class DailyRouteController extends Controller
{
    public function __construct(
        private readonly DailyRouteService $dailyRouteService
    ) {
    }

    public function startDay(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'operation_date' => ['bail', 'required', 'date'],

            'current_position' => ['nullable', 'array'],
            'current_position.latitude' => [
                'required_with:current_position',
                'numeric',
                'between:-90,90',
            ],
            'current_position.longitude' => [
                'required_with:current_position',
                'numeric',
                'between:-180,180',
            ],

            'deliveries' => ['bail', 'required', 'array', 'min:1', 'max:500'],
            'deliveries.*.id' => ['nullable', 'string', 'max:100'],
            'deliveries.*.address' => ['nullable', 'string', 'max:255'],
            'deliveries.*.latitude' => [
                'bail',
                'required',
                'numeric',
                'between:-90,90',
            ],
            'deliveries.*.longitude' => [
                'bail',
                'required',
                'numeric',
                'between:-180,180',
            ],
            'deliveries.*.city' => ['nullable', 'string', 'max:255'],
            'deliveries.*.cep' => ['nullable', 'string', 'max:10'],
            'deliveries.*.priority' => ['nullable', 'integer', 'min:1', 'max:10'],
            'deliveries.*.service_time_seconds' => [
                'nullable',
                'integer',
                'min:0',
                'max:86400',
            ],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $userId = (int) $request->user()->id;
        $payload = $validator->validated();

        try {
            $day = $this->dailyRouteService->startDay(
                userId: $userId,
                data: $payload
            );

            return response()->json([
                'message' => 'Dia iniciado com sucesso.',
                'data' => [
                    'id' => $day->id,
                    'operation_date' => $day->operation_date->toDateString(),
                    'status' => $day->status,
                ],
            ], 201);
        } catch (Throwable $exception) {
            return $this->handleException(
                exception: $exception,
                context: [
                    'action' => 'start_day',
                    'user_id' => $userId,
                    'operation_date' => $payload['operation_date'],
                    'deliveries_count' => count($payload['deliveries']),
                ],
                defaultMessage: 'Não foi possível iniciar o dia.'
            );
        }
    }

    public function updatePosition(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'operation_date' => ['bail', 'required', 'date'],
            'latitude' => ['bail', 'required', 'numeric', 'between:-90,90'],
            'longitude' => ['bail', 'required', 'numeric', 'between:-180,180'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $userId = (int) $request->user()->id;
        $payload = $validator->validated();

        try {
            $day = $this->dailyRouteService->updateCurrentPosition(
                userId: $userId,
                operationDate: $payload['operation_date'],
                latitude: (float) $payload['latitude'],
                longitude: (float) $payload['longitude']
            );

            return response()->json([
                'message' => 'Posição atualizada e rota recalculada.',
                'data' => [
                    'id' => $day->id,
                    'operation_date' => $day->operation_date->toDateString(),
                    'current_latitude' => (float) $day->current_latitude,
                    'current_longitude' => (float) $day->current_longitude,
                ],
            ]);
        } catch (Throwable $exception) {
            return $this->handleException(
                exception: $exception,
                context: [
                    'action' => 'update_position',
                    'user_id' => $userId,
                    'operation_date' => $payload['operation_date'],
                ],
                defaultMessage: 'Não foi possível atualizar a posição.'
            );
        }
    }

    public function currentRoute(Request $request, string $operationDate): JsonResponse
    {
        $validator = Validator::make([
            'operation_date' => $operationDate,
        ], [
            'operation_date' => ['bail', 'required', 'date'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $userId = (int) $request->user()->id;
        $payload = $validator->validated();

        try {
            $route = $this->dailyRouteService->getCurrentRoute(
                userId: $userId,
                operationDate: $payload['operation_date']
            );

            return response()->json([
                'message' => 'Rota carregada com sucesso.',
                'data' => $route,
            ]);
        } catch (Throwable $exception) {
            return $this->handleException(
                exception: $exception,
                context: [
                    'action' => 'current_route',
                    'user_id' => $userId,
                    'operation_date' => $payload['operation_date'],
                ],
                defaultMessage: 'Não foi possível carregar a rota.'
            );
        }
    }

    public function completeStop(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'operation_date' => ['bail', 'required', 'date'],
            'delivery_id' => ['bail', 'required', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $userId = (int) $request->user()->id;
        $payload = $validator->validated();

        try {
            $day = $this->dailyRouteService->completeStop(
                userId: $userId,
                operationDate: $payload['operation_date'],
                deliveryId: $payload['delivery_id']
            );

            return response()->json([
                'message' => 'Entrega concluída e rota recalculada.',
                'data' => [
                    'id' => $day->id,
                    'operation_date' => $day->operation_date->toDateString(),
                ],
            ]);
        } catch (Throwable $exception) {
            return $this->handleException(
                exception: $exception,
                context: [
                    'action' => 'complete_stop',
                    'user_id' => $userId,
                    'operation_date' => $payload['operation_date'],
                    'delivery_id' => $payload['delivery_id'],
                ],
                defaultMessage: 'Não foi possível concluir a entrega.'
            );
        }
    }

    private function handleException(
        Throwable $exception,
        array $context,
        string $defaultMessage
    ): JsonResponse {
        report($exception);

        Log::error('Falha na operação de rota diária.', [
            ...$context,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);

        if ($exception instanceof ModelNotFoundException) {
            return response()->json([
                'message' => 'Rota diária não encontrada para a data informada.',
            ], 404);
        }

        if ($exception instanceof HttpExceptionInterface) {
            return response()->json([
                'message' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : $defaultMessage,
            ], $exception->getStatusCode());
        }

        return response()->json([
            'message' => $defaultMessage,
            'error' => app()->environment('production')
                ? null
                : $exception->getMessage(),
        ], 500);
    }
}