<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaleRequest;
use App\Models\Sale;
use App\Services\SaleService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SaleController extends Controller
{
    public function index(Request $r)
    {
        Gate::authorize('sales.view');

        $perPage = max(1, min(100, (int) $r->query('per_page', 25)));

        $query = BranchAccess::query(Sale::query(), $r->user())
            ->with(['customer', 'branch', 'items.product', 'payments', 'installmentAccount', 'user']);

        if ($r->filled('trip_id')) {
            $query->where('trip_id', $r->integer('trip_id'));
        }

        return $query->latest('id')->paginate($perPage);
    }

    public function show(Request $r, int $id)
    {
        Gate::authorize('sales.view');

        return BranchAccess::query(Sale::query(), $r->user())
            ->with(['customer', 'branch', 'items.product', 'payments', 'installmentAccount.schedules', 'installmentAccount.guarantors', 'user'])
            ->findOrFail($id);
    }

    public function store(SaleRequest $r, SaleService $service)
    {
        return response()->json($service->post($r->user(), $r->validated()), 201);
    }
}
