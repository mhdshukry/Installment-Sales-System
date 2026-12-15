<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('trip_stop_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            $table->string('stop_key', 100);
            $table->boolean('visited');
            $table->string('outcome', 1000)->nullable();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['trip_id', 'stop_key']);
        });
    }
    public function down(): void { Schema::dropIfExists('trip_stop_visits'); }
};
