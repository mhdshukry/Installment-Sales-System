<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff')) {
            Schema::table('staff', function (Blueprint $table) {
                if (! Schema::hasColumn('staff', 'vehicle_id')) {
                    $table->foreignId('vehicle_id')->nullable()->after('branch_id')->constrained('vehicles')->nullOnDelete();
                }
                if (! Schema::hasColumn('staff', 'assigned_vehicle')) {
                    $table->string('assigned_vehicle', 64)->nullable()->after('vehicle_id');
                }
            });
        }

        if (Schema::hasTable('expenses')) {
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
                DB::statement("ALTER TABLE `expenses` MODIFY COLUMN `status` ENUM('pending', 'approved', 'rejected', 'reversed') NOT NULL DEFAULT 'pending'");
            }
            Schema::table('expenses', function (Blueprint $table) {
                if (! Schema::hasColumn('expenses', 'reversed_at')) {
                    $table->timestamp('reversed_at')->nullable()->after('approved_by');
                }
                if (! Schema::hasColumn('expenses', 'reversed_by')) {
                    $table->foreignId('reversed_by')->nullable()->after('reversed_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('expenses', 'reversal_reason')) {
                    $table->text('reversal_reason')->nullable()->after('reversed_by');
                }
            });
        }

        if (Schema::hasTable('expense_categories')) {
            DB::table('expense_categories')
                ->where('code', 'EXP-MKT')
                ->where('gl_code', '6600')
                ->update(['gl_code' => '6650', 'updated_at' => now()]);
        }

        if (Schema::hasTable('sms_templates')) {
            $now = now();
            $templates = [
                [
                    'code' => 'installment_upcoming_reminder',
                    'body' => 'Reminder {{name}}: Installment #{{schedule_no}} on {{agreement_no}} ({{amount_due}}) is due on {{due_date}}.',
                ],
                [
                    'code' => 'installment_due_today',
                    'body' => 'Due Today {{name}}: Installment #{{schedule_no}} on {{agreement_no}} ({{amount_due}}) is due on {{due_date}}.',
                ],
            ];

            foreach ($templates as $tpl) {
                DB::table('sms_templates')->insertOrIgnore([
                    'code' => $tpl['code'],
                    'body' => $tpl['body'],
                    'active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('expenses')) {
            Schema::table('expenses', function (Blueprint $table) {
                if (Schema::hasColumn('expenses', 'reversed_by')) {
                    $table->dropConstrainedForeignId('reversed_by');
                }
                foreach (['reversed_at', 'reversal_reason'] as $col) {
                    if (Schema::hasColumn('expenses', 'reversed_at') && $col === 'reversed_at') {
                        $table->dropColumn($col);
                    } elseif (Schema::hasColumn('expenses', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
                DB::table('expenses')->where('status', 'reversed')->update(['status' => 'rejected']);
                DB::statement("ALTER TABLE `expenses` MODIFY COLUMN `status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending'");
            }
        }

        if (Schema::hasTable('staff')) {
            Schema::table('staff', function (Blueprint $table) {
                if (Schema::hasColumn('staff', 'vehicle_id')) {
                    $table->dropConstrainedForeignId('vehicle_id');
                }
                if (Schema::hasColumn('staff', 'assigned_vehicle')) {
                    $table->dropColumn('assigned_vehicle');
                }
            });
        }
    }
};
