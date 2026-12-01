<?php
namespace App\Services;
use App\Models\Product;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
class TrackingService
{
    public function post(Product $product,int $location,int $delta,string $type,int $movement,?int $sale,array $tracking,?string $unitCost=null): void
    {
        abort_if($product->serial_tracked && $product->batch_tracked,422,'Use serial or batch tracking, not both on one SKU.');
        if ($product->serial_tracked) {
            $numbers = $tracking['serials'] ?? [];
            abort_unless($delta%1000===0 && count($numbers)===intdiv(abs($delta),1000) && count(array_unique($numbers))===count($numbers),422,'Supply exactly one unique serial number per unit.');
            sort($numbers,SORT_STRING);
            if ($numbers === []) {
                return;
            }

            $existingByNumber = collect();
            foreach (array_chunk($numbers, 500) as $chunk) {
                $existingByNumber = $existingByNumber->merge(
                    DB::table('product_serials')->whereIn('number', $chunk)->lockForUpdate()->get()
                );
            }
            $existingByNumber = $existingByNumber->keyBy('number');

            $now = now();
            if ($delta < 0) {
                $idsToMove = [];
                foreach ($numbers as $number) {
                    $serial = $existingByNumber->get($number);
                    abort_unless($serial && $serial->product_id === $product->id && $serial->inventory_location_id === $location && $serial->status === 'available', 422, 'Serial is not available at this location.');
                    $idsToMove[] = $serial->id;
                }
                $targetStatus = $type === 'sale' ? 'sold' : (in_array($type, ['transfer', 'vehicle_load', 'vehicle_unload']) ? 'transit' : 'removed');
                foreach (array_chunk($idsToMove, 500) as $idChunk) {
                    DB::table('product_serials')->whereIn('id', $idChunk)->update([
                        'inventory_location_id' => null,
                        'sale_id' => $sale,
                        'status' => $targetStatus,
                        'updated_at' => $now,
                    ]);
                }
                $movementRows = array_map(fn ($id) => ['stock_movement_id' => $movement, 'product_serial_id' => $id, 'quantity' => '-1.000'], $idsToMove);
                foreach (array_chunk($movementRows, 500) as $mvChunk) {
                    DB::table('tracking_movements')->insert($mvChunk);
                }
            } else {
                $newInserts = [];
                $newNumbers = [];
                $existingIds = [];
                foreach ($numbers as $number) {
                    $serial = $existingByNumber->get($number);
                    if (! $serial) {
                        abort_unless(in_array($type, ['purchase', 'adjustment', 'excess']), 422, 'This serial must already exist.');
                        $newInserts[] = [
                            'product_id' => $product->id,
                            'number' => $number,
                            'inventory_location_id' => $location,
                            'status' => 'available',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        $newNumbers[] = $number;
                    } else {
                        $eligible = $serial->product_id === $product->id && ($serial->status === 'transit' || ($type === 'return' && $serial->status === 'sold' && $serial->sale_id === $sale));
                        abort_unless($eligible, 422, 'Serial is duplicated or is not eligible for this receipt.');
                        $existingIds[] = $serial->id;
                    }
                }
                if ($existingIds !== []) {
                    foreach (array_chunk($existingIds, 500) as $idChunk) {
                        DB::table('product_serials')->whereIn('id', $idChunk)->update([
                            'inventory_location_id' => $location,
                            'sale_id' => null,
                            'status' => 'available',
                            'updated_at' => $now,
                        ]);
                    }
                }
                $allIds = $existingIds;
                if ($newInserts !== []) {
                    foreach (array_chunk($newInserts, 500) as $insertChunk) {
                        DB::table('product_serials')->insert($insertChunk);
                    }
                    foreach (array_chunk($newNumbers, 500) as $numChunk) {
                        $allIds = array_merge($allIds, DB::table('product_serials')->whereIn('number', $numChunk)->pluck('id')->all());
                    }
                }
                $movementRows = array_map(fn ($id) => ['stock_movement_id' => $movement, 'product_serial_id' => $id, 'quantity' => '1.000'], $allIds);
                foreach (array_chunk($movementRows, 500) as $mvChunk) {
                    DB::table('tracking_movements')->insert($mvChunk);
                }
            }
        } elseif($product->batch_tracked) {
            $batches=$tracking['batches']??[];$sum=0;$seen=[];
            foreach($batches as $entry) {
                $qty=Decimal::scaled((string)$entry['quantity'],3);abort_if($qty<=0 || in_array($entry['number'],$seen,true),422,'Batch allocations must be positive and unique.');$seen[]=$entry['number'];$sum+=$qty;
                $batch=DB::table('product_batches')->where(['product_id'=>$product->id,'number'=>$entry['number']])->lockForUpdate()->first();
                if(!$batch) {
                    abort_unless($delta>0 && in_array($type,['purchase','adjustment','excess']),422,'Unknown batch.');
                    $batchCost = $entry['cost_price'] ?? ($delta > 0 && isset($unitCost) ? $unitCost : $product->cost_price);
                    $batchCash = $entry['cash_price'] ?? $product->cash_price;
                    $batchWholesale = $entry['wholesale_price'] ?? round((float) $product->cash_price * 0.92, 2);
                    $batchInstallment = $entry['installment_price'] ?? $product->cash_price;
                    $id=DB::table('product_batches')->insertGetId([
                        'product_id'=>$product->id,
                        'number'=>$entry['number'],
                        'expires_on'=>$entry['expires_on']??null,
                        'cost_price'=>$batchCost,
                        'cash_price'=>$batchCash,
                        'wholesale_price'=>$batchWholesale,
                        'installment_price'=>$batchInstallment,
                        'notes'=>$entry['notes']??null,
                        'created_at'=>now(),
                        'updated_at'=>now()
                    ]);
                    $batch=DB::table('product_batches')->find($id);
                } else {
                    if(isset($entry['expires_on'])) abort_unless($batch->expires_on===$entry['expires_on'],422,'Batch expiry cannot change.');
                    if(is_null($batch->cost_price) && $delta>0 && isset($unitCost)) {
                        DB::table('product_batches')->where('id',$batch->id)->update([
                            'cost_price'=>$unitCost,
                            'cash_price'=>$batch->cash_price ?: $product->cash_price,
                            'wholesale_price'=>$batch->wholesale_price ?: round((float) $product->cash_price * 0.92, 2),
                            'installment_price'=>$batch->installment_price ?: $product->cash_price,
                            'updated_at'=>now(),
                        ]);
                    }
                }
                if($type==='sale' || $type==='vehicle_load') abort_if($batch->expires_on && $batch->expires_on<now()->toDateString(),422,'Expired batch cannot be sold or loaded.');
                $key=['product_batch_id'=>$batch->id,'inventory_location_id'=>$location];
                DB::table('batch_balances')->insertOrIgnore($key+['quantity'=>'0.000']);$balance=DB::table('batch_balances')->where($key)->lockForUpdate()->first();
                $new=Decimal::scaled((string)$balance->quantity,3)+($delta>0?$qty:-$qty);abort_if($new<0,422,'Insufficient stock in the selected batch.');
                DB::table('batch_balances')->where('id',$balance->id)->update(['quantity'=>Decimal::format($new,3)]);
                DB::table('tracking_movements')->insert(['stock_movement_id'=>$movement,'product_batch_id'=>$batch->id,'quantity'=>Decimal::format($delta>0?$qty:-$qty,3)]);
            }
            abort_unless($sum===abs($delta),422,'Batch allocations must equal the movement quantity.');
        } else abort_if(!empty($tracking['serials']) || !empty($tracking['batches']),422,'Tracking data supplied for an untracked SKU.');
    }
    public function at(int $location,int $product): array
    {
        $serials=DB::table('product_serials')->where(['inventory_location_id'=>$location,'product_id'=>$product,'status'=>'available'])->orderBy('number')->pluck('number')->all();
        $batches=DB::table('batch_balances as b')->join('product_batches as p','p.id','=','b.product_batch_id')->where('b.inventory_location_id',$location)->where('p.product_id',$product)->where('b.quantity','>',0)->orderBy('p.id')->select('p.id','p.number','p.expires_on','p.cost_price','p.cash_price','p.wholesale_price','p.installment_price','b.quantity')->get()->map(fn($r)=>(array)$r)->all();
        return ['serials'=>$serials,'batches'=>$batches];
    }
    public function difference(array $expected,array $physical): array
    {
        $result=['serials'=>array_values(array_diff($expected['serials']??[],$physical['serials']??[])),'batches'=>[]];
        $counts=[];foreach($physical['batches']??[] as $b) $counts[$b['number']]=($counts[$b['number']]??0)+Decimal::scaled((string)$b['quantity'],3);
        foreach($expected['batches']??[] as $b){$quantity=Decimal::scaled((string)$b['quantity'],3)-($counts[$b['number']]??0);if($quantity>0)$result['batches'][]=array_merge($b,['quantity'=>Decimal::format($quantity,3)]);}
        return $result;
    }
    public function combine(array $a,array $b): array
    {
        $serials=array_merge($a['serials']??[],$b['serials']??[]);abort_unless(count($serials)===count(array_unique($serials)),422,'A serial cannot be both good and damaged.');
        $batches=[];foreach(array_merge($a['batches']??[],$b['batches']??[]) as $batch){$number=$batch['number'];if(isset($batches[$number]))$batches[$number]['quantity']=Decimal::format(Decimal::scaled((string)$batches[$number]['quantity'],3)+Decimal::scaled((string)$batch['quantity'],3),3);else $batches[$number]=$batch;}
        return ['serials'=>$serials,'batches'=>array_values($batches)];
    }
}
