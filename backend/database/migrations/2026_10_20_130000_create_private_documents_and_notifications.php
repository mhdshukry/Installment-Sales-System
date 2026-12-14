<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->unsignedTinyInteger('deployment_slot')->default(1)->unique());
        Schema::table('customers', fn (Blueprint $t) => $t->boolean('sms_consent')->default(false));
        Schema::create('customer_documents', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->foreignId('customer_id')->constrained()->restrictOnDelete();
            $t->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $t->enum('type', ['nic_front', 'nic_back', 'photo', 'supporting']);
            $t->string('path')->unique();
            $t->string('mime', 100);
            $t->unsignedInteger('size');
            $t->char('sha256', 64);
            $t->timestamps();
        });
        Schema::create('integration_settings', function (Blueprint $t) {
            $t->id();
            $t->string('provider')->unique();
            $t->text('credentials')->nullable();
            $t->boolean('enabled')->default(false);
            $t->timestamps();
        });
        Schema::create('sms_templates', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();
            $t->text('body');
            $t->boolean('active')->default(false);
            $t->timestamps();
        });
        Schema::table('sms_outbox', function (Blueprint $t) {
            $t->string('provider_id')->nullable();
            $t->string('error_code')->nullable();
            $t->timestamp('claimed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sms_outbox', fn (Blueprint $t) => $t->dropColumn(['provider_id', 'error_code', 'claimed_at']));
        foreach (['sms_templates', 'integration_settings', 'customer_documents'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('sms_consent'));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('deployment_slot'));
    }
};
