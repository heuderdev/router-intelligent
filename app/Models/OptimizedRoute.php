<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OptimizedRoute extends Model
{
    protected $fillable = [
        'reference',
        'user_id',
        'driver_id',
        'started_from',
        'depot',
        'total_distance_meters',
        'total_service_time_seconds',
        'estimated_total_travel_seconds',
        'return_to_depot',
        'algorithm',
        'status',
    ];

    protected $casts = [
        'started_from'    => 'array',
        'depot'           => 'array',
        'return_to_depot' => 'array',
    ];

    public function stops(): HasMany
    {
        return $this->hasMany(OptimizedRouteStop::class)->orderBy('sequence');
    }
}
