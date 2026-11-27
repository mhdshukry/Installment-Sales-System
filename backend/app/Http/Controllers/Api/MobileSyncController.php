<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Trip;
use App\Services\TripService;
use App\Support\BranchAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class MobileSyncController extends Controller
{
    public function register(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'secret' => 'required|string|min:32|max:128']);
        $id = (string) Str::uuid();

        DB::table('mobile_devices')->insert([
            'id' => $id,
            'user_id' => $request->user()->id,
            'name' => $data['name'],
            'secret_hash' => Hash::make($data['secret']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id], 201);
    }

    public function sync(Request $request, TripService $trips)
    {
        $data = $request->validate([
            'device_id' => 'required|uuid',
            'device_secret' => 'required|string',
            'cursor' => 'nullable|string|max:2000',
            'events' => 'sometimes|array|max:100',
            'events.*.id' => 'required|uuid',
            'events.*.type' => 'required|in:gps',
            'events.*.trip_id' => 'required|integer|exists:trips,id',
            'events.*.payload' => 'required|array',
        ]);
        $device = DB::table('mobile_devices')->where('id', $data['device_id'])->where('user_id', $request->user()->id)->first();
        abort_unless($device && ! $device->revoked_at && Hash::check($data['device_secret'], $device->secret_hash), 401, 'Mobile device credentials are invalid.');

        $cursor = $data['cursor'] ?? null;
        $decoded = $cursor ? json_decode(base64_decode(strtr($cursor, '-_', '+/'), true) ?: '', true) : null;
        if (is_array($decoded) && ($decoded['version'] ?? null) === 1) {
            $valid = validator($decoded, ['trips.time' => 'required|date', 'trips.id' => 'required|integer|min:0', 'events.time' => 'required|date', 'events.id' => 'present|string|max:100']);
            abort_if($valid->fails(), 422, 'Invalid sync cursor.');
            $positions = $decoded;
        } else {
            if ($cursor) abort_unless(strtotime($cursor) !== false, 422, 'Invalid sync cursor.');
            $since = $cursor ? CarbonImmutable::parse($cursor)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s') : '1970-01-01 00:00:00';
            $positions = ['version' => 1, 'trips' => ['time' => $since, 'id' => 0], 'events' => ['time' => $since, 'id' => '']];
        }
        $results = [];
        DB::transaction(function () use ($request, $trips, $device, $data, &$results) {
            foreach ($data['events'] ?? [] as $event) {
                $trip = Trip::whereKey($event['trip_id'])->lockForUpdate()->firstOrFail();
                $trips->access($request->user(), $trip);
                $payload = $event['payload'];
                abort_unless($trip->status === 'in_progress' && $trip->staff()->whereKey($request->user()->id)->exists(), 403, 'GPS requires an assigned active trip.');
                abort_unless(config('erp.gps_enabled'), 403, 'GPS capture is disabled.');
                abort_unless(DB::table('gps_consents')->where(['trip_id' => $trip->id, 'user_id' => $request->user()->id])->whereNull('revoked_at')->exists(), 403, 'Active location consent is required.');
                $validated = validator($payload, ['device_event_id' => 'required|uuid', 'latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180', 'accuracy_meters' => 'required|numeric|min:0|max:100000', 'captured_at' => 'required|date'])->validate();
                $payloadHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
                $processed = DB::table('sync_events')->where('id', $event['id'])->first();
                if ($processed) {
                    abort_unless($processed->mobile_device_id === $device->id && hash_equals($processed->payload_hash, $payloadHash), 409, 'Sync event was replayed with different data.');
                    $results[] = ['id' => $event['id'], 'status' => 'accepted'];
                    continue;
                }
                $captured = CarbonImmutable::parse($validated['captured_at']);
                abort_if($captured->gt(now()->addMinutes(2)) || $captured->lt($trip->started_at), 422, 'Capture time is outside the active trip.');
                $existing = DB::table('gps_locations')->where(['user_id' => $request->user()->id, 'device_event_id' => $validated['device_event_id']])->first();
                if (! $existing) {
                    DB::table('gps_locations')->insert($validated + ['trip_id' => $trip->id, 'user_id' => $request->user()->id, 'captured_at' => $captured->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'), 'received_at' => now()]);
                } else {
                    abort_unless($existing->trip_id === $trip->id && number_format((float) $existing->latitude, 7, '.', '') === number_format((float) $validated['latitude'], 7, '.', '') && number_format((float) $existing->longitude, 7, '.', '') === number_format((float) $validated['longitude'], 7, '.', ''), 409, 'GPS event key was replayed with different data.');
                }
                DB::table('sync_events')->insert(['id' => $event['id'], 'mobile_device_id' => $device->id, 'user_id' => $request->user()->id, 'trip_id' => $trip->id, 'type' => 'gps', 'payload_hash' => $payloadHash, 'result' => json_encode(['accepted' => true], JSON_THROW_ON_ERROR), 'http_status' => 200, 'created_at' => now()]);
                $results[] = ['id' => $event['id'], 'status' => 'accepted'];
            }
            DB::table('mobile_devices')->where('id', $device->id)->update(['last_seen_at' => now(), 'updated_at' => now()]);
        }, 3);

        $tripPosition = $positions['trips'];
        $eventPosition = $positions['events'];
        $assignedTrips = Trip::query()->whereHas('staff', fn ($query) => $query->whereKey($request->user()->id))
            ->where(fn ($q) => $q->where('updated_at', '>', $tripPosition['time'])->orWhere(fn ($same) => $same->where('updated_at', $tripPosition['time'])->where('id', '>', $tripPosition['id'])))
            ->orderBy('updated_at')->orderBy('id')->limit(501)->get();
        $serverEvents = DB::table('sync_events')->where('mobile_device_id', $device->id)
            ->where(fn ($q) => $q->where('created_at', '>', $eventPosition['time'])->orWhere(fn ($same) => $same->where('created_at', $eventPosition['time'])->where('id', '>', $eventPosition['id'])))
            ->orderBy('created_at')->orderBy('id')->limit(501)->get();
        $hasMore = $assignedTrips->count() > 500 || $serverEvents->count() > 500;
        $assignedTrips = $assignedTrips->take(500)->values();
        $serverEvents = $serverEvents->take(500)->values();
        if ($last = $assignedTrips->last()) $positions['trips'] = ['time' => $last->updated_at->format('Y-m-d H:i:s'), 'id' => $last->id];
        if ($last = $serverEvents->last()) $positions['events'] = ['time' => (string) $last->created_at, 'id' => $last->id];
        $nextCursor = rtrim(strtr(base64_encode(json_encode($positions, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        return response()->json([
            'cursor' => $nextCursor,
            'has_more' => $hasMore,
            'events' => $results,
            'trips' => $assignedTrips,
            'server_events' => $serverEvents,
        ]);
    }
}
