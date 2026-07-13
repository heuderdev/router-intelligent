<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('optimized_route_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('optimized_route_id')->constrained('optimized_routes')->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('delivery_id', 100);
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->string('city')->nullable();
            $table->unsignedTinyInteger('priority')->default(5);
            $table->unsignedInteger('distance_from_previous_meters')->default(0);
            $table->unsignedInteger('estimated_travel_seconds')->default(0);
            $table->unsignedInteger('service_time_seconds')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->unique(['optimized_route_id', 'sequence']);
            $table->index(['delivery_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('optimized_route_stops');
    }
};
