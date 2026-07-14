<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryStop extends Model
{
    protected $fillable = [
        'delivery_day_id',
        'external_delivery_id',
        'address',
        'latitude',
        'longitude',
        'city',
        'priority',
        'service_time_seconds',
        'planned_sequence',
        'distance_from_previous_meters',
        'estimated_travel_seconds',
        'status',
        'payload',
        'completed_at',
    ];

    protected $casts = [
        'payload'      => 'array',
        'completed_at' => 'datetime',
    ];

    public function deliveryDay(): BelongsTo
    {
        return $this->belongsTo(DeliveryDay::class);
    }
}
