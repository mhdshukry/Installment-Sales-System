<?php
namespace App\Services;
use App\Models\{InstallmentAccount,User};
use App\Support\{BranchAccess,Decimal};
use Illuminate\Support\Facades\{DB,Gate};
class InstallmentAdjustmentService
{
    public function lines(int $account){return DB::table('v_installment_schedule_balances')->where('installment_account_id',$account)->orderBy('number')->get();}
    private function basis(int $account):string{return hash('sha256',json_encode(['balance'=>app(InstallmentService::class)->balance($account),'lines'=>$this->lines($account)->all()],JSON_THROW_ON_ERROR));}
    private function policySettings(): array
    {
        $defaults = \App\Http\Controllers\Api\SystemSettingsController::getDefaults();
        try {
            $stored = DB::table('system_settings')->pluck('value', 'key')->all();
            return array_merge($defaults, $stored);
        } catch (\Throwable) {
            return $defaults;
        }
    }

    public function settlement(int $account):array
    {
        $settings = $this->policySettings();
        $mode = (string) ($settings['early_settlement_rebate_mode'] ?? 'rule_of_78');
        $adminFee = Decimal::scaled((string) ($settings['settlement_admin_fee'] ?? '0'));

        $credits=[];$rebate=0;$allLines=$this->lines($account);
        $totalRemainingLines = $allLines->filter(fn($l) => $l->due_date > now()->toDateString() && (Decimal::scaled((string)$l->interest)-Decimal::scaled((string)$l->interest_paid)) > 0)->count();

        if ($mode !== 'none') {
            $k = $totalRemainingLines;
            $n = max(1, $allLines->count());
            $ruleFactor = $mode === 'rule_of_78' && $n > 1 && $k > 0
                ? min(1.0, ($k * ($k + 1)) / ($n * ($n + 1)))
                : 1.0;

            foreach($allLines as $line){
                $interest=Decimal::scaled((string)$line->interest)-Decimal::scaled((string)$line->interest_paid);
                if($line->due_date>now()->toDateString() && $interest>0){
                    $rebateLine = $mode === 'flat_prorata' ? $interest : (int) round($interest * $ruleFactor);
                    if ($rebateLine > 0) {
                        $credits[]=['schedule_id'=>$line->schedule_id,'interest'=>Decimal::format($rebateLine)];
                        $rebate+=$rebateLine;
                    }
                }
            }
        }
        $balance=Decimal::scaled(app(InstallmentService::class)->balance($account));
        $settlementAmount = max(0, $balance - $rebate + $adminFee);
        return [
            'outstanding'=>Decimal::format($balance),
            'future_interest_rebate'=>Decimal::format($rebate),
            'settlement_admin_fee'=>Decimal::format($adminFee),
            'settlement_amount'=>Decimal::format($settlementAmount),
            'rebate_mode'=>$mode,
            'lines'=>$credits,
        ];
    }
    public function propose(User $actor,int $id,array $data):array
    {
        Gate::forUser($actor)->authorize('installments.adjust.create');
        $settings = $this->policySettings();
        if (($settings['waiver_require_justification'] ?? '1') === '1' && ($data['type'] ?? '') === 'waiver') {
            abort_if(strlen(trim((string) ($data['reason'] ?? ''))) < 5, 422, 'Waiver justification (minimum 5 characters) is required by policy.');
        }
        return app(IdempotencyService::class)->run($actor,'installments.adjust.create',$data['idempotency_key'],['account_id'=>$id]+$data,function()use($actor,$id,$data){
            $account=InstallmentAccount::whereKey($id)->lockForUpdate()->firstOrFail();BranchAccess::ensure($actor,$account->branch_id);abort_unless($account->status==='active',409,'Account is not active.');
            $payload=$data['payload']??[];if($data['type']==='settlement')$payload=$this->settlement($id);
            $this->validatePayload($id,$data['type'],$payload);
            $request=DB::table('installment_adjustments')->insertGetId(['installment_account_id'=>$id,'created_by'=>$actor->id,'type'=>$data['type'],'payload'=>json_encode($payload,JSON_THROW_ON_ERROR),'basis_hash'=>$this->basis($id),'status'=>'pending','reason'=>$data['reason'],'created_at'=>now(),'updated_at'=>now()]);
            app(AuditService::class)->record($actor->id,$account->branch_id,'installments.adjust.request','installment_adjustment',$request,['type'=>$data['type']]);return ['id'=>$request,'status'=>'pending','payload'=>$payload];
        });
    }
    private function validatePayload(int $account,string $type,array $payload):void
    {
        $lines=$this->lines($account)->keyBy('schedule_id');
        if(in_array($type,['waiver','settlement'])){
            $sum=0;$seen=[];foreach($payload['lines']??[]as$credit){$id=(int)($credit['schedule_id']??0);abort_if(isset($seen[$id]) || !isset($lines[$id]),422,'Use unique schedules from this account.');$seen[$id]=true;$line=$lines[$id];foreach(['principal','interest','fee']as$component){$value=Decimal::scaled((string)($credit[$component]??'0'));$remaining=Decimal::scaled((string)$line->$component)-Decimal::scaled((string)$line->{$component.'_paid'});abort_if($value>$remaining,422,'Adjustment exceeds unpaid '.$component);$sum+=$value;}}
            abort_if($sum===0 && $type==='waiver',422,'Specify a positive waiver.');
        }elseif($type==='penalty'){
            abort_unless(isset($lines[(int)($payload['schedule_id']??0)]) && Decimal::scaled((string)($payload['amount']??'0'))>0,422,'Penalty requires an account schedule and positive amount.');
            abort_if(Decimal::scaled((string)$payload['amount'])>9999999999,422,'Penalty exceeds transaction limit.');
        }elseif($type==='reschedule'){
            $dates=[];foreach($payload['dates']??[]as$date){$id=(int)($date['schedule_id']??0);abort_if(!isset($lines[$id]) || isset($dates[$id]) || $lines[$id]->outstanding<=0,422,'Use unique unpaid account schedules.');$value=$date['due_date']??'';$parsed=\Carbon\CarbonImmutable::createFromFormat('!Y-m-d',$value);abort_unless($parsed && $parsed->format('Y-m-d')===$value && $value>=now()->toDateString(),422,'Reschedule dates must be today or later.');$dates[$id]=$value;}abort_if(!$dates,422,'Provide new schedule dates.');$previous='';foreach($lines as$line){$date=$dates[$line->schedule_id]??$line->due_date;abort_if($date<$previous,422,'Schedule dates must remain ordered.');$previous=$date;}
        }
    }
    public function approve(User $actor,int $id,array $data):array
    {
        Gate::forUser($actor)->authorize('installments.adjust.approve');
        $settings = $this->policySettings();
        return app(IdempotencyService::class)->run($actor,'installments.adjust.approve',$data['idempotency_key'],['adjustment_id'=>$id]+$data,function()use($actor,$id,$data,$settings){
            $request=DB::table('installment_adjustments')->where('id',$id)->lockForUpdate()->first();abort_unless($request,404);$account=InstallmentAccount::whereKey($request->installment_account_id)->lockForUpdate()->firstOrFail();BranchAccess::ensure($actor,$account->branch_id);
            $makerCheckerRequired = ($settings['maker_checker_waivers'] ?? '1') !== '0' || $request->type !== 'waiver';
            if ($makerCheckerRequired) {
                abort_if($request->created_by===$actor->id && !$actor->hasRole('Super Administrator'),403,'Maker cannot approve their own financial adjustment.');
            }
            abort_unless($request->status==='pending',409,'Adjustment already processed.');abort_unless(hash_equals($request->basis_hash,$this->basis($account->id)),409,'Account changed; request a fresh adjustment.');
            $payload=json_decode($request->payload,true,flags:JSON_THROW_ON_ERROR);$this->validatePayload($account->id,$request->type,$payload);$credit=0;$debit=0;$entries=[];
            if ($request->type === 'waiver') {
                $requiredLevel = (string) ($settings['waiver_approval_level'] ?? 'Branch Manager');
                if ($requiredLevel === 'Super Admin' && ! $actor->hasRole('Super Administrator')) {
                    abort(403, 'Waiver approvals require Super Administrator authority under current policy.');
                }
                if (
                    $requiredLevel === 'Area Credit Controller'
                    && ! $actor->hasAnyRole(['Super Administrator', 'Company Administrator', 'Finance Manager', 'Area Credit Controller'])
                ) {
                    abort(403, 'Waiver approvals require Area Credit Controller or higher authority under current policy.');
                }
                $waiverLimit = Decimal::scaled((string) ($settings['waiver_limit_branch_mgr'] ?? '2500'));
                $waiverTotal = 0;
                foreach ($payload['lines'] ?? [] as $line) {
                    $waiverTotal += Decimal::scaled((string) ($line['principal'] ?? '0'))
                        + Decimal::scaled((string) ($line['interest'] ?? '0'))
                        + Decimal::scaled((string) ($line['fee'] ?? '0'));
                }
                if ($waiverTotal > $waiverLimit && ! $actor->hasAnyRole(['Super Administrator', 'Company Administrator', 'Finance Manager'])) {
                    abort(403, 'Waiver exceeds the Branch Manager approval limit configured in Interest & Penalty Policies.');
                }
            }
            if(in_array($request->type,['waiver','settlement']))foreach($payload['lines']??[]as$line){$p=Decimal::scaled((string)($line['principal']??'0'));$i=Decimal::scaled((string)($line['interest']??'0'));$f=Decimal::scaled((string)($line['fee']??'0'));$credit+=$p+$i+$f;$entries[]=['installment_schedule_id'=>$line['schedule_id'],'principal_credit'=>Decimal::format($p),'interest_credit'=>Decimal::format($i),'fee_credit'=>Decimal::format($f)];}
            elseif($request->type==='penalty'){$debit=Decimal::scaled((string)$payload['amount']);$entries[]=['installment_schedule_id'=>$payload['schedule_id'],'fee_debit'=>Decimal::format($debit)];}
            elseif($request->type==='reschedule')foreach($payload['dates']as$date)$entries[]=['installment_schedule_id'=>$date['schedule_id'],'new_due_date'=>$date['due_date']];
            foreach($entries as$entry)DB::table('schedule_adjustments')->insert($entry+['installment_adjustment_id'=>$id]);
            if($debit || $credit)DB::table('receivable_ledger')->insert(['installment_account_id'=>$account->id,'installment_adjustment_id'=>$id,'debit'=>Decimal::format($debit),'credit'=>Decimal::format($credit),'type'=>$request->type,'created_at'=>now()]);
            $result=['id'=>$id,'status'=>'approved'];
            if($request->type==='settlement'){
                $balance=app(InstallmentService::class)->balance($account->id);abort_unless(isset($data['amount']) && Decimal::scaled((string)$data['amount'])===Decimal::scaled($balance),422,'Confirm the exact settlement payment amount.');
                if(Decimal::scaled($balance)>0){abort_unless(in_array($data['method']??'',['cash','card','bank_transfer']),422,'Settlement payment method is required.');if($data['method']!=='cash')abort_if(empty($data['external_reference']),422,'Non-cash settlement requires a reference.');$result['payment']=app(InstallmentService::class)->collect($actor,$account->id,['amount'=>$balance,'method'=>$data['method'],'external_reference'=>$data['external_reference']??null,'idempotency_key'=>$data['idempotency_key']]);}
            }
            if(Decimal::scaled(app(InstallmentService::class)->balance($account->id))===0)$account->update(['status'=>'settled']);
            DB::table('installment_adjustments')->where('id',$id)->update(['status'=>'approved','approved_by'=>$actor->id,'updated_at'=>now()]);app(AuditService::class)->record($actor->id,$account->branch_id,'installments.adjust.approve','installment_adjustment',$id,['type'=>$request->type]);return $result+['outstanding'=>app(InstallmentService::class)->balance($account->id)];
        });
    }

    public function reject(User $actor, int $id, array $data): array
    {
        Gate::forUser($actor)->authorize('installments.adjust.approve');
        return app(IdempotencyService::class)->run($actor, 'installments.adjust.reject', $data['idempotency_key'] ?? (string) \Illuminate\Support\Str::uuid(), ['adjustment_id' => $id] + $data, function () use ($actor, $id, $data) {
            $request = DB::table('installment_adjustments')->where('id', $id)->lockForUpdate()->first();
            abort_unless($request, 404);
            $account = InstallmentAccount::whereKey($request->installment_account_id)->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($actor, $account->branch_id);
            abort_if($request->created_by === $actor->id && ! $actor->hasRole('Super Administrator'), 403, 'Maker cannot reject their own adjustment.');
            abort_unless($request->status === 'pending', 409, 'Adjustment already processed.');

            DB::table('installment_adjustments')->where('id', $id)->update([
                'status' => 'rejected',
                'approved_by' => $actor->id,
                'updated_at' => now(),
            ]);

            app(AuditService::class)->record($actor->id, $account->branch_id, 'installments.adjust.reject', 'installment_adjustment', $id, [
                'type' => $request->type,
                'reason' => $data['reason'] ?? 'Rejected by supervisor',
            ]);

            return ['id' => $id, 'status' => 'rejected'];
        });
    }
}
