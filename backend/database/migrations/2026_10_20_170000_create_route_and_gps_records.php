<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('route_stops', function (Blueprint $t) {
            $t->id();
            $t->foreignId('route_id')->constrained()->restrictOnDelete();
            $t->foreignId('customer_id')->constrained()->restrictOnDelete();
            $t->unsignedSmallInteger('sequence');
            $t->unique(['route_id', 'customer_id']);
            $t->unique(['route_id', 'sequence']);
        });
        Schema::create('gps_consents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('trip_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('notice_version', 30);
            $t->timestamp('consented_at');
            $t->timestamp('revoked_at')->nullable();
            $t->unique(['trip_id', 'user_id']);
        });
        Schema::create('gps_locations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('trip_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->uuid('device_event_id');
            $t->decimal('latitude', 10, 7);
            $t->decimal('longitude', 10, 7);
            $t->decimal('accuracy_meters', 10, 2);
            $t->timestamp('captured_at')->index();
            $t->timestamp('received_at')->useCurrent();
            $t->unique(['user_id', 'device_event_id']);
            $t->index(['trip_id', 'captured_at']);
        });
    }

    public function down(): void
    {
        foreach (['gps_locations', 'gps_consents', 'route_stops'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
