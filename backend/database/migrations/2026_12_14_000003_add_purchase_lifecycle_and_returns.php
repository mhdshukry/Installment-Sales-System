<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('purchases')) {
            Schema::table('purchases', function (Blueprint $table) {
                if (! Schema::hasColumn('purchases', 'approval_status')) {
                    $table->string('approval_status', 30)->nullable()->after('status');
                }
                if (! Schema::hasColumn('purchases', 'approved_at')) {
                    $table->timestamp('approved_at')->nullable()->after('approved_by');
                }
                if (! Schema::hasColumn('purchases', 'cancelled_by')) {
                    $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('purchases', 'cancelled_at')) {
                    $table->timestamp('cancelled_at')->nullable();
                }
                if (! Schema::hasColumn('purchases', 'cancel_reason')) {
                    $table->text('cancel_reason')->nullable();
                }
                if (! Schema::hasColumn('purchases', 'short_closed_by')) {
                    $table->foreignId('short_closed_by')->nullable()->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('purchases', 'short_closed_at')) {
                    $table->timestamp('short_closed_at')->nullable();
                }
                if (! Schema::hasColumn('purchases', 'short_close_reason')) {
                    $table->text('short_close_reason')->nullable();
                }
            });
        }

        if (! Schema::hasTable('purchase_returns')) {
            Schema::create('purchase_returns', function (Blueprint $table) {
                $table->id();
                $table->foreignId('purchase_id')->constrained('purchases')->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
                $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
                $table->string('debit_note_number', 100)->unique();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->decimal('total_return_value', 18, 2)->default(0);
                $table->text('reason');
                $table->string('status', 20)->default('approved');
                $table->timestamp('returned_at')->useCurrent();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('purchase_return_items')) {
            Schema::create('purchase_return_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('purchase_return_id')->constrained('purchase_returns')->cascadeOnDelete();
                $table->foreignId('purchase_item_id')->constrained('purchase_items')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
                $table->decimal('quantity_returned', 18, 3);
                $table->decimal('unit_cost', 18, 2);
                $table->decimal('line_total', 18, 2);
                $table->json('tracking')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');
        if (Schema::hasTable('purchases')) {
            Schema::table('purchases', function (Blueprint $table) {
                $cols = [
                    'approval_status',
                    'approved_at',
                    'cancelled_by',
                    'cancelled_at',
                    'cancel_reason',
                    'short_closed_by',
                    'short_closed_at',
                    'short_close_reason',
                ];
                foreach ($cols as $col) {
                    if (Schema::hasColumn('purchases', $col)) {
                        if (in_array($col, ['cancelled_by', 'short_closed_by'], true)) {
                            $table->dropConstrainedForeignId($col);
                        } else {
                            $table->dropColumn($col);
                        }
                    }
                }
            });
        }
    }
};
