<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        foreach (['warranties', 'warranty_claims'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->string('document_number', 50)->nullable()->unique());
        }
        // Preserve the references previously shown to users for existing records.
        foreach (['warranties' => 'WAR', 'warranty_claims' => 'CLM'] as $table => $prefix) {
            DB::table($table)->orderBy('id')->each(function ($row) use ($table, $prefix) {
                DB::table($table)->where('id', $row->id)->update(['document_number' => $prefix.'-2026-'.str_pad((string) $row->id, 4, '0', STR_PAD_LEFT)]);
            });
        }
    }
    public function down(): void {
        foreach (['warranties', 'warranty_claims'] as $table) Schema::table($table, fn (Blueprint $t) => $t->dropColumn('document_number'));
    }
};
