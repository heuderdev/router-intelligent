<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OptimizedRouteStop extends Model
{
    protected $fillable = [
        'optimized_route_id',
        'sequence',
        'delivery_id',
        'latitude',
        'longitude',
        'city',
        'priority',
        'distance_from_previous_meters',
        'estimated_travel_seconds',
        'service_time_seconds',
        'payload',
    ];

    protected $casts = [
        'payload' => 'array',
    ];

    public function route(): BelongsTo
    {
        return $this->belongsTo(OptimizedRoute::class, 'optimized_route_id');
    }
}
