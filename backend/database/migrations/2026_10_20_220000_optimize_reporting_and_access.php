<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
    private array $indexes=[
        'sales'=>[['branch_id','status','created_at'],'sales_branch_status_date_idx'],
        'installment_accounts'=>[['branch_id','status','id'],'accounts_branch_status_idx'],
        'installment_schedules'=>[['installment_account_id','due_date','id'],'schedules_account_due_idx'],
        'installment_payments'=>[['installment_account_id','created_at','id'],'payments_account_date_idx'],
        'stock_movements'=>[['sale_id','product_id'],'movement_sale_product_idx'],
        'payment_allocations'=>[['installment_schedule_id','installment_payment_id'],'allocation_schedule_payment_idx'],
        'schedule_adjustments'=>[['installment_schedule_id','id'],'adjustment_schedule_id_idx'],
        'sms_outbox'=>[['status','claimed_at','id'],'sms_dispatch_idx'],
        'audit_events'=>[['branch_id','id'],'audit_branch_id_idx'],
        'customers'=>[['branch_id','active','name'],'customers_branch_active_name_idx'],
        'purchases'=>[['branch_id','status','id'],'purchases_branch_status_idx'],
        'trip_staff'=>[['user_id','trip_id'],'trip_staff_user_trip_idx'],
        'trips'=>[['branch_id','status','id'],'trips_branch_status_idx'],
        'supplier_payments'=>[['purchase_id','status'],'supplier_payments_purchase_status_idx'],
        'mobile_devices'=>[['user_id','revoked_at','id'],'mobile_devices_user_active_idx'],
        'sync_events'=>[['mobile_device_id','created_at','id'],'sync_events_device_cursor_idx'],
    ];
    public function up():void
    {
        // SQLite rebuilds tables for ALTER TABLE operations and cannot rebuild a
        // referenced table while the reporting view still points at it.
        DB::statement('DROP VIEW IF EXISTS v_receivable_balances');
        Schema::table('schedule_adjustments',fn(Blueprint $t)=>$t->decimal('fee_credit',18,2)->default(0));
        Schema::table('receivable_ledger',fn(Blueprint $t)=>$t->foreignId('installment_adjustment_id')->nullable()->unique()->constrained()->restrictOnDelete());
        foreach($this->indexes as $table=>[$columns,$name])Schema::table($table,fn(Blueprint $t)=>$t->index($columns,$name));
        Schema::table('trips',fn(Blueprint $t)=>$t->index(['branch_id','updated_at','id'],'trips_branch_updated_idx'));
        DB::statement('DROP VIEW IF EXISTS v_installment_schedule_balances');
        DB::statement('CREATE OR REPLACE VIEW v_installment_schedule_balances AS SELECT s.id AS schedule_id,s.installment_account_id,a.branch_id,a.customer_id,s.number,COALESCE(d.new_due_date,s.due_date) AS due_date,s.principal-COALESCE(j.principal_credit,0) AS principal,s.interest-COALESCE(j.interest_credit,0) AS interest,COALESCE(j.fee_debit,0)-COALESCE(j.fee_credit,0) AS fee,COALESCE(p.principal_paid,0) AS principal_paid,COALESCE(p.interest_paid,0) AS interest_paid,COALESCE(f.fee_paid,0) AS fee_paid,(s.principal+s.interest-COALESCE(j.principal_credit,0)-COALESCE(j.interest_credit,0)+COALESCE(j.fee_debit,0)-COALESCE(j.fee_credit,0)-COALESCE(p.principal_paid,0)-COALESCE(p.interest_paid,0)-COALESCE(f.fee_paid,0)) AS outstanding FROM installment_schedules s JOIN installment_accounts a ON a.id=s.installment_account_id LEFT JOIN (SELECT x.installment_schedule_id,SUM(x.principal) AS principal_paid,SUM(x.interest) AS interest_paid FROM payment_allocations x LEFT JOIN payment_reversals r ON r.installment_payment_id=x.installment_payment_id WHERE r.id IS NULL GROUP BY x.installment_schedule_id) p ON p.installment_schedule_id=s.id LEFT JOIN (SELECT x.installment_schedule_id,SUM(x.amount) AS fee_paid FROM fee_allocations x LEFT JOIN payment_reversals r ON r.installment_payment_id=x.installment_payment_id WHERE r.id IS NULL GROUP BY x.installment_schedule_id) f ON f.installment_schedule_id=s.id LEFT JOIN (SELECT installment_schedule_id,SUM(principal_credit) AS principal_credit,SUM(interest_credit) AS interest_credit,SUM(fee_debit) AS fee_debit,SUM(fee_credit) AS fee_credit,MAX(CASE WHEN new_due_date IS NOT NULL THEN id END) AS latest_date_id FROM schedule_adjustments GROUP BY installment_schedule_id) j ON j.installment_schedule_id=s.id LEFT JOIN schedule_adjustments d ON d.id=j.latest_date_id');
        foreach(['tracking_movements','schedule_adjustments','fee_allocations','sync_events'] as $table)foreach(['UPDATE','DELETE']as$action){$name='guard_'.$table.'_'.strtolower($action);if(in_array(DB::getDriverName(),['mysql','mariadb']))DB::unprepared("CREATE TRIGGER $name BEFORE $action ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Append-only transaction record'");elseif(DB::getDriverName()==='sqlite')DB::unprepared("CREATE TRIGGER $name BEFORE $action ON $table BEGIN SELECT RAISE(ABORT,'Append-only transaction record'); END");}
        DB::statement('CREATE OR REPLACE VIEW v_receivable_balances AS SELECT a.id AS installment_account_id, a.branch_id, a.customer_id, COALESCE(SUM(l.debit-l.credit),0) AS outstanding FROM installment_accounts a LEFT JOIN receivable_ledger l ON l.installment_account_id=a.id GROUP BY a.id,a.branch_id,a.customer_id');
    }
    public function down():void
    {
        foreach(['tracking_movements','schedule_adjustments','fee_allocations','sync_events']as$table)foreach(['update','delete']as$action)DB::unprepared("DROP TRIGGER IF EXISTS guard_{$table}_{$action}");
        DB::statement('DROP VIEW IF EXISTS v_installment_schedule_balances');
        DB::statement('DROP VIEW IF EXISTS v_receivable_balances');
        foreach($this->indexes as$table=>[$columns,$name])Schema::table($table,fn(Blueprint $t)=>$t->dropIndex($name));
        Schema::table('receivable_ledger',fn(Blueprint $t)=>$t->dropConstrainedForeignId('installment_adjustment_id'));Schema::table('schedule_adjustments',fn(Blueprint $t)=>$t->dropColumn('fee_credit'));
    }
};
