<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('optimized_routes', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 100)->unique();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('driver_id')->nullable();
            $table->json('started_from');
            $table->json('depot')->nullable();
            $table->unsignedInteger('total_distance_meters')->default(0);
            $table->unsignedInteger('total_service_time_seconds')->default(0);
            $table->unsignedInteger('estimated_total_travel_seconds')->default(0);
            $table->json('return_to_depot')->nullable();
            $table->string('algorithm', 50)->default('nearest-neighbor-2opt');
            $table->string('status', 30)->default('planned');
            $table->timestamps();

            $table->index(['user_id', 'driver_id']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('optimized_routes');
    }
};
