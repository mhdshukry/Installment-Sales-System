<?php
namespace App\Support;
class TrackingRules
{
    public static function for(string $prefix): array
    {
        return [$prefix=>'sometimes|array',$prefix.'.serials'=>'sometimes|array|max:10000',$prefix.'.serials.*'=>'required|string|max:100|distinct',
            $prefix.'.batches'=>'sometimes|array|max:1000',$prefix.'.batches.*.number'=>'required|string|max:80',$prefix.'.batches.*.quantity'=>'required|numeric|gt:0|max:100000|decimal:0,3',$prefix.'.batches.*.expires_on'=>'nullable|date_format:Y-m-d'];
    }
}
