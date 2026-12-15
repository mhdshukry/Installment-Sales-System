<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warranties', function (Blueprint $t) {
            if (!Schema::hasColumn('warranties', 'duration_months')) {
                $t->unsignedSmallInteger('duration_months')->default(24);
            }
            if (!Schema::hasColumn('warranties', 'coverage_type')) {
                $t->string('coverage_type', 50)->default('comprehensive');
            }
            if (!Schema::hasColumn('warranties', 'covered_parts')) {
                $t->json('covered_parts')->nullable();
            }
            if (!Schema::hasColumn('warranties', 'extended_warranty')) {
                $t->boolean('extended_warranty')->default(false);
            }
            if (!Schema::hasColumn('warranties', 'extended_fee')) {
                $t->decimal('extended_fee', 18, 2)->default(0);
            }
            if (!Schema::hasColumn('warranties', 'metadata')) {
                $t->json('metadata')->nullable();
            }
        });

        Schema::table('warranty_claims', function (Blueprint $t) {
            if (!Schema::hasColumn('warranty_claims', 'defect_category')) {
                $t->string('defect_category', 50)->nullable();
            }
            if (!Schema::hasColumn('warranty_claims', 'intake_condition')) {
                $t->string('intake_condition', 255)->nullable();
            }
            if (!Schema::hasColumn('warranty_claims', 'accessories_received')) {
                $t->string('accessories_received', 255)->nullable();
            }
            if (!Schema::hasColumn('warranty_claims', 'technician_notes')) {
                $t->text('technician_notes')->nullable();
            }
            if (!Schema::hasColumn('warranty_claims', 'service_location')) {
                $t->string('service_location', 50)->nullable()->default('in_house_workshop');
            }
            if (!Schema::hasColumn('warranty_claims', 'service_center_name')) {
                $t->string('service_center_name', 255)->nullable();
            }
            if (!Schema::hasColumn('warranty_claims', 'service_order_ref')) {
                $t->string('service_order_ref', 100)->nullable();
            }
            if (!Schema::hasColumn('warranty_claims', 'assigned_technician')) {
                $t->string('assigned_technician', 255)->nullable();
            }
            if (!Schema::hasColumn('warranty_claims', 'estimated_completion_days')) {
                $t->unsignedSmallInteger('estimated_completion_days')->default(3);
            }
            if (!Schema::hasColumn('warranty_claims', 'resolution_type')) {
                $t->string('resolution_type', 50)->nullable();
            }
            if (!Schema::hasColumn('warranty_claims', 'resolution_notes')) {
                $t->text('resolution_notes')->nullable();
            }
            if (!Schema::hasColumn('warranty_claims', 'parts_replaced')) {
                $t->json('parts_replaced')->nullable();
            }
            if (!Schema::hasColumn('warranty_claims', 'service_cost_covered')) {
                $t->decimal('service_cost_covered', 18, 2)->default(0);
            }
            if (!Schema::hasColumn('warranty_claims', 'resolved_date')) {
                $t->date('resolved_date')->nullable();
            }
            if (!Schema::hasColumn('warranty_claims', 'resolved_by')) {
                $t->string('resolved_by', 255)->nullable();
            }
            if (!Schema::hasColumn('warranty_claims', 'metadata')) {
                $t->json('metadata')->nullable();
            }
        });

        Schema::table('sale_returns', function (Blueprint $t) {
            if (!Schema::hasColumn('sale_returns', 'condition')) {
                $t->string('condition', 50)->default('resellable');
            }
            if (!Schema::hasColumn('sale_returns', 'condition_grade')) {
                $t->string('condition_grade', 50)->nullable();
            }
            if (!Schema::hasColumn('sale_returns', 'return_reason_category')) {
                $t->string('return_reason_category', 50)->nullable();
            }
            if (!Schema::hasColumn('sale_returns', 'inspection_notes')) {
                $t->text('inspection_notes')->nullable();
            }
            if (!Schema::hasColumn('sale_returns', 'inspection_checklist')) {
                $t->json('inspection_checklist')->nullable();
            }
            if (!Schema::hasColumn('sale_returns', 'action_type')) {
                $t->string('action_type', 50)->default('full_refund');
            }
            if (!Schema::hasColumn('sale_returns', 'restocking_fee')) {
                $t->decimal('restocking_fee', 18, 2)->default(0);
            }
            if (!Schema::hasColumn('sale_returns', 'net_refund_payable')) {
                $t->decimal('net_refund_payable', 18, 2)->default(0);
            }
            if (!Schema::hasColumn('sale_returns', 'refund_method')) {
                $t->string('refund_method', 50)->default('Cash');
            }
            if (!Schema::hasColumn('sale_returns', 'restock_warehouse')) {
                $t->string('restock_warehouse', 255)->nullable();
            }
            if (!Schema::hasColumn('sale_returns', 'handled_by')) {
                $t->string('handled_by', 255)->nullable();
            }
            if (!Schema::hasColumn('sale_returns', 'inspected_by')) {
                $t->string('inspected_by', 255)->nullable();
            }
            if (!Schema::hasColumn('sale_returns', 'metadata')) {
                $t->json('metadata')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('warranties', function (Blueprint $t) {
            $t->dropColumn(['duration_months', 'coverage_type', 'covered_parts', 'extended_warranty', 'extended_fee', 'metadata']);
        });

        Schema::table('warranty_claims', function (Blueprint $t) {
            $t->dropColumn([
                'defect_category', 'intake_condition', 'accessories_received', 'technician_notes',
                'service_location', 'service_center_name', 'service_order_ref', 'assigned_technician',
                'estimated_completion_days', 'resolution_type', 'resolution_notes', 'parts_replaced',
                'service_cost_covered', 'resolved_date', 'resolved_by', 'metadata'
            ]);
        });

        Schema::table('sale_returns', function (Blueprint $t) {
            $t->dropColumn([
                'condition', 'condition_grade', 'return_reason_category', 'inspection_notes',
                'inspection_checklist', 'action_type', 'restocking_fee', 'net_refund_payable',
                'refund_method', 'restock_warehouse', 'handled_by', 'inspected_by', 'metadata'
            ]);
        });
    }
};

