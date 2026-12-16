<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\Trip;
use App\Services\AuditService;
use App\Services\TripService;
use App\Support\BranchAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RouteOperationsController extends Controller
{
    public function visits(Request $r, int $id, TripService $service)
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('trips.view') || $user->can('trips.operate') || $user->can('trips.manage') || $user->can('trips.approve') || $user->can('gps.view')),
            403,
            'This action is unauthorized.'
        );
        $trip = Trip::findOrFail($id);
        $service->access($r->user(), $trip);
        return DB::table('trip_stop_visits')->where('trip_id', $id)->get(['stop_key', 'visited', 'outcome']);
    }

    public function saveVisit(Request $r, int $id, TripService $service)
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('trips.view') || $user->can('trips.operate') || $user->can('trips.manage') || $user->can('trips.approve')),
            403,
            'This action is unauthorized.'
        );
        $data = $r->validate(['stop_key' => 'required|string|max:100', 'visited' => 'required|boolean', 'outcome' => 'nullable|required_if:visited,true|string|max:1000']);
        return DB::transaction(function () use ($r, $id, $service, $data) {
            $trip = Trip::whereKey($id)->lockForUpdate()->firstOrFail();
            $service->access($r->user(), $trip);
            abort_unless($trip->status === 'in_progress', 409, 'Visits can only be changed during an active trip.');
            $route = DeliveryRoute::findOrFail($trip->route_id);
            $stops = $route->planning['stops'] ?? [];
            $keys = collect(is_array($stops) ? $stops : [])->values()->map(fn ($stop, $index) => (string) ($stop['id'] ?? $index + 1));
            abort_unless($keys->contains($data['stop_key']), 422, 'Stop is not part of this route.');
            DB::table('trip_stop_visits')->updateOrInsert(['trip_id' => $id, 'stop_key' => $data['stop_key']], ['visited' => $data['visited'], 'outcome' => $data['visited'] ? $data['outcome'] : null, 'updated_by' => $r->user()->id, 'updated_at' => now(), 'created_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $trip->branch_id, 'trips.stop_visit', 'trip', $id, $data);
            return response()->noContent();
        });
    }
    public function stops(Request $r, int $route)
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('routes.view') || $user->can('routes.create') || $user->can('routes.update') || $user->can('trips.view') || $user->can('trips.operate') || $user->can('trips.manage') || $user->can('trips.approve')),
            403,
            'This action is unauthorized.'
        );
        $record = DeliveryRoute::findOrFail($route);
        BranchAccess::ensure($r->user(), $record->branch_id);

        return DB::table('route_stops as s')->join('customers as c', 'c.id', '=', 's.customer_id')->where('route_id', $route)->orderBy('sequence')->select('s.*', 'c.name', 'c.address')->get();
    }

    public function saveStops(Request $r, int $route)
    {
        Gate::authorize('routes.update');
        $record = DeliveryRoute::findOrFail($route);
        BranchAccess::ensure($r->user(), $record->branch_id);
        $data = $r->validate([
            'customer_ids' => 'present|array|max:1000',
            'customer_ids.*' => 'integer|distinct|exists:customers,id',
            'stop_ids' => 'sometimes|array',
            'stop_ids.*' => 'nullable|string|max:64',
        ]);
        foreach ($data['customer_ids'] as $id) {
            abort_unless(Customer::findOrFail($id)->branch_id === $record->branch_id, 422, 'Customer is outside the route branch.');
        }

        return DB::transaction(function () use ($r, $record, $data) {
            DeliveryRoute::whereKey($record->id)->lockForUpdate()->firstOrFail();
            abort_if(Trip::where('route_id', $record->id)->whereNotNull('active_vehicle_id')->exists(), 409, 'Cannot change stops while this route has an active trip.');
            DB::table('route_stops')->where('route_id', $record->id)->delete();
            $stopIds = $data['stop_ids'] ?? [];
            foreach ($data['customer_ids'] as $i => $id) {
                $stopKey = $stopIds[$id] ?? ($stopIds[(string) $id] ?? ($stopIds[$i] ?? null));
                DB::table('route_stops')->insert([
                    'route_id' => $record->id,
                    'stop_id' => $stopKey !== null ? (string) $stopKey : null,
                    'customer_id' => $id,
                    'sequence' => $i + 1,
                ]);
            }
            app(AuditService::class)->record($r->user()->id, $record->branch_id, 'routes.stops', 'route', $record->id);

            return response()->noContent();
        });
    }

    public function consent(Request $r, int $id, TripService $service)
    {
        Gate::authorize('gps.capture');
        $trip = Trip::findOrFail($id);
        $service->access($r->user(), $trip);
        abort_unless($trip->staff()->whereKey($r->user()->id)->exists(), 403, 'Only assigned staff can consent.');
        $data = $r->validate(['consent' => 'required|boolean', 'notice_version' => 'required|in:trip-location-v1']);
        DB::transaction(function () use ($r, $trip, $data) {
            DB::table('gps_consents')->updateOrInsert(['trip_id' => $trip->id, 'user_id' => $r->user()->id], ['notice_version' => $data['notice_version'], 'consented_at' => now(), 'revoked_at' => $data['consent'] ? null : now()]);
            app(AuditService::class)->record($r->user()->id, $trip->branch_id, 'gps.consent', 'trip', $trip->id, $data);
        });

        return response()->noContent();
    }

    public function capture(Request $r, int $id, TripService $service)
    {
        Gate::authorize('gps.capture');
        abort_unless(config('erp.gps_enabled'), 403, 'GPS capture is disabled.');
        $data = $r->validate(['device_event_id' => 'required|uuid', 'latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180',
            'accuracy_meters' => 'required|numeric|min:0|max:100000', 'captured_at' => 'required|date']);

        return DB::transaction(function () use ($r, $id, $service, $data) {
            $trip = Trip::whereKey($id)->lockForUpdate()->firstOrFail();
            $service->access($r->user(), $trip);
            abort_unless($trip->status === 'in_progress' && $trip->staff()->whereKey($r->user()->id)->exists(), 403, 'GPS requires an assigned active trip.');
            abort_unless(DB::table('gps_consents')->where(['trip_id' => $id, 'user_id' => $r->user()->id])->whereNull('revoked_at')->exists(), 403, 'Active location consent is required.');
            $captured = CarbonImmutable::parse($data['captured_at']);
            abort_if($captured->gt(now()->addMinutes(2)) || $captured->lt($trip->started_at), 422, 'Capture time is outside the active trip.');
            $existing = DB::table('gps_locations')->where(['user_id' => $r->user()->id, 'device_event_id' => $data['device_event_id']])->first();
            if ($existing) {
                abort_unless($existing->trip_id === $id && number_format((float) $existing->latitude, 7, '.', '') === number_format((float) $data['latitude'], 7, '.', '') && number_format((float) $existing->longitude, 7, '.', '') === number_format((float) $data['longitude'], 7, '.', ''), 409, 'GPS event key was replayed with different coordinates.');

                return response()->json(['id' => $existing->id]);
            }
            $data['captured_at'] = $captured->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
            $point = DB::table('gps_locations')->insertGetId($data + ['trip_id' => $id, 'user_id' => $r->user()->id, 'received_at' => now()]);

            return response()->json(['id' => $point], 201);
        });
    }

    public function history(Request $r, int $id, TripService $service)
    {
        Gate::authorize('gps.view');
        $trip = Trip::findOrFail($id);
        $service->access($r->user(), $trip);
        app(AuditService::class)->record($r->user()->id, $trip->branch_id, 'gps.view', 'trip', $id);

        return DB::table('gps_locations')->where('trip_id', $id)->orderByDesc('captured_at')->paginate(100);
    }
}
