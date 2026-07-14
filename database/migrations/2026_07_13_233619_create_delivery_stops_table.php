<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_day_id')->constrained('delivery_days')->cascadeOnDelete();
            $table->string('external_delivery_id', 100)->nullable();
            $table->string('cep', 10)->nullable();
            $table->string('address', 255)->nullable();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->string('city', 255)->nullable();
            $table->unsignedTinyInteger('priority')->default(5);
            $table->unsignedInteger('service_time_seconds')->default(0);
            $table->unsignedInteger('planned_sequence')->nullable();
            $table->unsignedInteger('distance_from_previous_meters')->default(0);
            $table->unsignedInteger('estimated_travel_seconds')->default(0);
            $table->string('status', 30)->default('pending');
            $table->jsonb('payload')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['delivery_day_id', 'external_delivery_id']);
            $table->index(['delivery_day_id', 'status']);
            $table->index(['delivery_day_id', 'planned_sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_stops');
    }
};
