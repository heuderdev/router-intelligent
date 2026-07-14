<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryDay extends Model
{
    protected $fillable = [
        'user_id',
        'operation_date',
        'status',
        'current_latitude',
        'current_longitude',
        'last_position_at',
    ];

    protected $casts = [
        'operation_date'   => 'date',
        'last_position_at' => 'datetime',
    ];

    public function stops(): HasMany
    {
        return $this->hasMany(DeliveryStop::class);
    }
}
