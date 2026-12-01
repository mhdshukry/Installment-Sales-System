<?php

namespace App\Services;

use App\Models\{Product, User};
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

class PricingService
{
    public function line(User $actor, Product $product, int $branch, array $item, string $saleType = 'cash', bool $explicitSaleType = false): array
    {
        $quantity = Decimal::scaled((string) $item['quantity'], 3);

        $batchId = $item['batch_id'] ?? null;
        $batchNumber = $item['batch_number'] ?? ($item['tracking']['batches'][0]['number'] ?? null);
        $batchRecord = null;
        if ($batchId) {
            $batchRecord = DB::table('product_batches')->where('id', $batchId)->where('product_id', $product->id)->first();
        } elseif ($batchNumber) {
            $batchRecord = DB::table('product_batches')->where('number', $batchNumber)->where('product_id', $product->id)->first();
        }

        if ($saleType === 'wholesale') {
            if ($batchRecord && ! empty($batchRecord->wholesale_price) && (float) $batchRecord->wholesale_price > 0) {
                $price = Decimal::scaled((string) $batchRecord->wholesale_price);
            } elseif (! empty($product->wholesale_price) && (float) $product->wholesale_price > 0) {
                $price = Decimal::scaled((string) $product->wholesale_price);
            } elseif ($batchRecord && ! empty($batchRecord->cash_price) && (float) $batchRecord->cash_price > 0) {
                $price = Decimal::scaled((string) $batchRecord->cash_price);
            } else {
                $price = Decimal::scaled($product->cash_price);
            }
        } elseif ($saleType === 'installment') {
            $rawProductInstallment = $product->getRawOriginal('installment_price');
            if ($batchRecord && ! empty($batchRecord->installment_price) && (float) $batchRecord->installment_price > 0) {
                $price = Decimal::scaled((string) $batchRecord->installment_price);
            } elseif ($batchRecord && ! empty($batchRecord->cash_price) && (float) $batchRecord->cash_price > 0) {
                $price = Decimal::scaled((string) $batchRecord->cash_price);
            } elseif ($explicitSaleType) {
                $price = Decimal::scaled((string) $product->installment_price);
            } elseif ($rawProductInstallment !== null && (float) $rawProductInstallment > 0) {
                $price = Decimal::scaled((string) $rawProductInstallment);
            } else {
                $price = Decimal::scaled($product->cash_price);
            }
        } elseif ($batchRecord && ! empty($batchRecord->cash_price) && (float) $batchRecord->cash_price > 0) {
            $price = Decimal::scaled((string) $batchRecord->cash_price);
        } else {
            $price = Decimal::scaled($product->cash_price);
        }

        $gross = intdiv($price * $quantity + 500, 1000);
        abort_if($gross > 9999999999, 422, 'Line exceeds transaction limit.');

        $isFreeGift = !empty($item['is_free_gift']);

        $qtyFloat = (float) $item['quantity'];
        $today = now()->toDateString();

        $manual = Decimal::scaled((string) ($item['discount_percent'] ?? '0'), 4);
        $limit = Decimal::scaled((string) ($actor->max_discount_percent ?? '0'), 4);
        if (! $isFreeGift && $manual > 0) {
            $isPromoAuthorized = !empty($item['promotion_id']) || !empty($item['promotion_code']) ||
                DB::table('promotions')
                    ->where('active', true)
                    ->where('starts_on', '<=', $today)
                    ->where('ends_on', '>=', $today)
                    ->where(function ($q) use ($branch, $product) {
                        $q->where('product_id', $product->id)
                          ->orWhere('category_id', $product->category_id)
                          ->orWhere(fn($s) => $s->whereNull('product_id')->whereNull('category_id'));
                    })
                    ->exists();

            if (! $isPromoAuthorized) {
                abort_if($manual > 1000000 || ($manual > $limit && ! $actor->can('pricing.override')), 403, 'Discount exceeds your authorized limit.');
            }
        }

        // Find active promotions that match product, product's category, or store-wide
        $promotions = DB::table('promotions')
            ->where('active', true)
            ->where('starts_on', '<=', $today)
            ->where('ends_on', '>=', $today)
            ->where(function ($q) use ($branch) {
                $q->whereNull('branch_id')->orWhere('branch_id', $branch);
            })
            ->where(function ($q) use ($product) {
                $q->where('product_id', $product->id)
                    ->orWhere(function ($sub) use ($product) {
                        $sub->whereNull('product_id')
                            ->where('category_id', $product->category_id);
                    })
                    ->orWhere(function ($sub) {
                        $sub->whereNull('product_id')
                            ->whereNull('category_id');
                    });
            })
            ->where('min_quantity', '<=', $qtyFloat)
            ->get();

        $bestDiscount = 0;
        $bestPercent = $manual;
        $bestPromo = null;
        $freeIssueData = null;
        $bxgyData = null;

        // Calculate discount for each matching promotion
        foreach ($promotions as $promo) {
            $promoDiscount = 0;
            $type = $promo->type ?? 'product_discount';

            if ($type === 'flat_discount') {
                $flatAmt = Decimal::scaled((string) ($promo->discount_amount ?? 0), 2);
                $promoDiscount = min($gross, $flatAmt);
                if ($promoDiscount > $bestDiscount) {
                    $bestDiscount = $promoDiscount;
                    $bestPromo = $promo;
                }
            } elseif ($type === 'product_discount') {
                $pPercent = Decimal::scaled((string) ($promo->discount_percent ?? 0), 4);
                $pDisc = intdiv($gross * $pPercent + 500000, 1000000);
                if ($pDisc > $bestDiscount || ($pPercent > $bestPercent)) {
                    $bestDiscount = $pDisc;
                    $bestPercent = max($manual, $pPercent);
                    $bestPromo = $promo;
                }
            } elseif ($type === 'free_issue') {
                if ($promo->free_product_id && $promo->free_quantity > 0) {
                    $multiplier = (int) floor($qtyFloat / max(1, (float) $promo->min_quantity));
                    if ($multiplier > 0) {
                        $freeQty = $multiplier * (float) $promo->free_quantity;
                        $freeProd = DB::table('products')->find($promo->free_product_id);
                        $freeIssueData = [
                            'promotion_id' => $promo->id,
                            'promotion_code' => $promo->code,
                            'free_product_id' => $promo->free_product_id,
                            'product_name' => $freeProd?->name ?? 'Free Complimentary Item',
                            'sku' => $freeProd?->sku ?? '',
                            'quantity' => $freeQty,
                            'unit_price' => $freeProd?->cash_price ?? '0.00',
                        ];
                        if (!$bestPromo) {
                            $bestPromo = $promo;
                        }
                    }
                }
            } elseif ($type === 'bxgy') {
                if ($promo->get_product_id && $promo->get_quantity > 0) {
                    $reqBuy = max(1, (float) ($promo->buy_quantity ?? 1));
                    $multiplier = (int) floor($qtyFloat / $reqBuy);
                    if ($multiplier > 0) {
                        $getYQty = $multiplier * (float) $promo->get_quantity;
                        $getProd = DB::table('products')->find($promo->get_product_id);
                        $bxgyData = [
                            'promotion_id' => $promo->id,
                            'promotion_code' => $promo->code,
                            'buy_product_id' => $promo->buy_product_id ?? $product->id,
                            'get_product_id' => $promo->get_product_id,
                            'get_product_name' => $getProd?->name ?? 'Complimentary Bundle Item',
                            'get_sku' => $getProd?->sku ?? '',
                            'quantity' => $getYQty,
                            'discount_percent' => (float) $promo->get_discount_percent,
                            'regular_price' => $getProd?->cash_price ?? '0.00',
                        ];
                        if (!$bestPromo) {
                            $bestPromo = $promo;
                        }
                    }
                }
            }
        }

        if ($isFreeGift) {
            $discount = $gross;
            $percent = Decimal::scaled('100', 4);
            $net = 0;
            $tax = 0;
            $rate = 0;
            $inclusive = false;
            $taxRecord = null;
            $total = 0;
        } else {
            // Apply manual percent discount if it gives higher reduction
            $manualDiscount = intdiv($gross * $manual + 500000, 1000000);
            if ($manualDiscount >= $bestDiscount && $manual > 0) {
                $discount = $manualDiscount;
                $percent = $manual;
            } else {
                $discount = $bestDiscount;
                $percent = $bestPercent;
            }

            $net = $gross - $discount;
            $tax = 0;
            $rate = 0;
            $inclusive = false;
            $taxRecord = null;

            if ($product->tax_rate_id) {
                $taxRecord = DB::table('tax_rates')->find($product->tax_rate_id);
                abort_unless($taxRecord && $taxRecord->effective_from <= $today && (! $taxRecord->effective_until || $taxRecord->effective_until >= $today), 422, 'Product tax rate is outside its effective period.');
                $rate = Decimal::scaled((string) $taxRecord->rate, 4);
                $inclusive = (bool) $taxRecord->inclusive;
                $denominator = $inclusive ? 1000000 + $rate : 1000000;
                $tax = intdiv($net * $rate + intdiv($denominator, 2), $denominator);
            }

            $total = $net + ($inclusive ? 0 : $tax);
        }

        $snapshot = [
            'gross' => Decimal::format($gross),
            'sale_type' => $saleType,
            'batch_unit_price' => Decimal::format($price),
            'tax_inclusive' => $inclusive,
            'tax_id' => $taxRecord?->id,
            'batch_id' => $batchRecord?->id,
            'batch_number' => $batchRecord?->number,
            'batch_cash_price' => $batchRecord?->cash_price,
            'batch_wholesale_price' => $batchRecord?->wholesale_price,
            'batch_installment_price' => $batchRecord?->installment_price,
            'discount_percent' => Decimal::format($percent, 4),
            'discount_amount' => Decimal::format($discount),
            'promotion_id' => $bestPromo ? $bestPromo->id : ($item['promotion_id'] ?? null),
            'promotion_code' => $bestPromo ? $bestPromo->code : ($item['promotion_code'] ?? ($isFreeGift ? 'FREE-GIFT' : null)),
            'promotion_name' => $bestPromo ? ($bestPromo->name ?? $bestPromo->code) : ($isFreeGift ? 'Complimentary Promotional Gift' : null),
            'promotion_type' => $bestPromo ? ($bestPromo->type ?? 'product_discount') : ($isFreeGift ? 'free_issue' : null),
            'is_free_gift' => $isFreeGift,
        ];

        if ($freeIssueData) {
            $snapshot['free_issue'] = $freeIssueData;
        }
        if ($bxgyData) {
            $snapshot['bxgy'] = $bxgyData;
        }

        $trackingPayload = $item['tracking'] ?? null;
        if (!$trackingPayload && $batchRecord && $product->batch_tracked) {
            $trackingPayload = [
                'batches' => [
                    [
                        'number' => $batchRecord->number,
                        'quantity' => (string) $item['quantity'],
                    ],
                ],
            ];
        }

        return [
            'product_id' => $product->id,
            'quantity' => Decimal::format($quantity, 3),
            'unit_price' => Decimal::format($price),
            'line_total' => Decimal::format($total),
            'discount' => Decimal::format($discount),
            'tax' => Decimal::format($tax),
            'tax_rate' => Decimal::format($rate, 4),
            'pricing_snapshot' => $snapshot,
            'tracking' => $trackingPayload,
        ];
    }
}
