<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GlobalSearchController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        if (strlen($q) < 2) {
            return response()->json(['results' => []]);
        }

        $user = $request->user();
        $like = "%{$q}%";
        $results = [];

        // Products (catalog-wide, gated by inventory/sales view or basic authenticated lookup)
        if ($user->can('products.view') || $user->can('sales.create') || $user->hasRole('Super Administrator')) {
            $products = Product::where(function ($query) use ($like) {
                $query->where('name', 'like', $like)
                    ->orWhere('sku', 'like', $like)
                    ->orWhere('barcode', 'like', $like);
            })->select('id', 'name', 'sku', 'barcode', 'cash_price')->limit(5)->get();

            foreach ($products as $p) {
                $results[] = [
                    'id'       => "prod-{$p->id}",
                    'type'     => 'Product',
                    'title'    => $p->name,
                    'subtitle' => "SKU: {$p->sku} | Price: Rs. " . number_format((float) $p->cash_price) . ($p->barcode ? " | Barcode: {$p->barcode}" : ''),
                    'path'     => ($user->can('products.view') || $user->hasRole('Super Administrator')) ? "/inventory/products/{$p->id}" : '/pos',
                ];
            }
        }

        // Customers (branch-scoped)
        if ($user->can('customers.view') || $user->can('sales.create') || $user->hasRole('Super Administrator')) {
            $customers = BranchAccess::query(Customer::query(), $user)
                ->where(function ($query) use ($like) {
                    $query->where('name', 'like', $like)
                        ->orWhere('identity_number', 'like', $like)
                        ->orWhere('phone', 'like', $like);
                })->select('id', 'name', 'identity_number', 'phone')->limit(5)->get();

            foreach ($customers as $c) {
                $results[] = [
                    'id'       => "cust-{$c->id}",
                    'type'     => 'Customer',
                    'title'    => $c->name,
                    'subtitle' => ($user->can('customers.view') || $user->hasRole('Super Administrator'))
                        ? "NIC: {$c->identity_number} | Phone: {$c->phone}"
                        : "Phone: {$c->phone}",
                    'path'     => ($user->can('customers.view') || $user->hasRole('Super Administrator')) ? "/customers/{$c->id}" : '/pos',
                ];
            }
        }

        // Vehicles (branch-scoped, real columns only)
        if ($user->can('vehicles.view') || $user->can('trips.view') || $user->hasRole('Super Administrator')) {
            $vehicles = BranchAccess::query(Vehicle::query(), $user)
                ->where(function ($query) use ($like) {
                    $query->where('registration_number', 'like', $like)
                        ->orWhere('make', 'like', $like)
                        ->orWhere('model', 'like', $like);
                })->select('id', 'registration_number', 'make', 'model', 'type')->limit(3)->get();

            foreach ($vehicles as $v) {
                $results[] = [
                    'id'       => "veh-{$v->id}",
                    'type'     => 'Vehicle',
                    'title'    => $v->registration_number,
                    'subtitle' => trim("{$v->make} {$v->model}") . ($v->type ? " | {$v->type}" : ''),
                    'path'     => ($user->can('vehicles.view') || $user->hasRole('Super Administrator')) ? "/vehicles/{$v->id}" : '/trips',
                ];
            }
        }

        // Trips (branch-scoped)
        if ($user->can('trips.view') || $user->hasRole('Super Administrator')) {
            $trips = BranchAccess::query(Trip::query(), $user)
                ->where(function ($query) use ($like, $q) {
                    $query->where('reference', 'like', $like)
                        ->orWhereHas('route', fn ($r) => $r->where('name', 'like', $like))
                        ->orWhereHas('vehicle', fn ($v) => $v->where('registration_number', 'like', $like));
                    if (is_numeric($q)) {
                        $query->orWhere('id', (int) $q);
                    }
                })->with('route:id,name', 'vehicle:id,registration_number')
                ->select('id', 'reference', 'route_id', 'vehicle_id')
                ->limit(3)->get();

            foreach ($trips as $t) {
                $results[] = [
                    'id'       => "trp-{$t->id}",
                    'type'     => 'Trip',
                    'title'    => "TRP-{$t->id}",
                    'subtitle' => 'Route: ' . ($t->route->name ?? '—') . ' | Vehicle: ' . ($t->vehicle->registration_number ?? '—'),
                    'path'     => "/trips/{$t->id}",
                ];
            }
        }

        return response()->json(['results' => array_slice($results, 0, 10)]);
    }
}
