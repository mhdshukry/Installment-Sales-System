<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class LedgerController extends Controller
{
    public function __construct(private readonly LedgerService $ledgers)
    {
    }

    public function meta(Request $request): JsonResponse
    {
        Gate::authorize('reports.view');

        return response()->json($this->ledgers->meta($request->user()));
    }

    public function index(Request $request, string $type): JsonResponse
    {
        Gate::authorize('reports.view');

        $filters = $request->only([
            'start_date',
            'end_date',
            'branch_id',
            'account_code',
            'source',
            'hide_zero',
            'customer_id',
            'supplier_id',
            'account_scope',
            'product_id',
            'location_id',
            'facility_role',
            'movement_type',
            'staff_id',
            'category_id',
            'search',
        ]);

        return response()->json($this->ledgers->generate($type, $filters, $request->user()));
    }

    public function csv(Request $request, string $type): Response
    {
        Gate::authorize('reports.view');
        Gate::authorize('reports.export');

        $filters = $request->only([
            'start_date',
            'end_date',
            'branch_id',
            'account_code',
            'source',
            'hide_zero',
            'customer_id',
            'supplier_id',
            'account_scope',
            'product_id',
            'location_id',
            'facility_role',
            'movement_type',
            'staff_id',
            'category_id',
            'search',
        ]);

        $ledger = $this->ledgers->generate($type, $filters, $request->user());
        $csv = $this->ledgers->buildCsv($ledger);

        $filename = sprintf(
            'ledger_%s_%s_to_%s.csv',
            $type,
            $ledger['period']['start_date'],
            $ledger['period']['end_date']
        );

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }
}
