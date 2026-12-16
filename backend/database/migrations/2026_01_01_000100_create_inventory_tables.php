<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dealerships', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200);
            $table->timestamps();
        });

        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dealership_id')->constrained();
            $table->string('vin', 17)->unique();
            $table->string('make', 60);
            $table->string('model', 60);
            $table->unsignedSmallInteger('year');
            $table->string('trim', 60)->nullable();
            $table->string('colour', 40)->nullable();
            $table->unsignedInteger('mileage')->default(0);
            $table->unsignedInteger('list_price'); // whole currency units
            $table->date('stocked_on');
            $table->string('status', 20)->default('AVAILABLE'); // AVAILABLE | RESERVED | SOLD
            $table->timestamps();

            // Every list query is scoped to a dealership; these cover the filters and the
            // default "oldest first" sort.
            $table->index(['dealership_id', 'stocked_on']);
            $table->index(['dealership_id', 'make', 'model']);
        });

        // Append-only log of statuses / proposed actions. The newest row is the current one.
        Schema::create('vehicle_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained();
            $table->string('status', 40);
            $table->text('note')->nullable();
            $table->string('created_by', 254);
            $table->timestampTz('created_at');
            $table->unsignedInteger('days_in_stock_at_action');
            $table->string('idempotency_key', 100)->nullable();

            $table->index(['vehicle_id', 'id']);
            $table->unique(['vehicle_id', 'idempotency_key']);
        });

        Schema::create('dealership_user', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dealership_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'dealership_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dealership_user');
        Schema::dropIfExists('vehicle_actions');
        Schema::dropIfExists('vehicles');
        Schema::dropIfExists('dealerships');
    }
};
