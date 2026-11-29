<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceLog;
use App\Services\AuditService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class VehicleMaintenanceController extends Controller
{
    public function index(Request $r, int $vehicleId)
    {
        Gate::authorize('vehicles.view');
        $vehicle = Vehicle::findOrFail($vehicleId);
        BranchAccess::ensure($r->user(), $vehicle->branch_id);

        return $vehicle->maintenanceLogs()->with('creator:id,name')->paginate($r->integer('per_page', 50));
    }

    public function store(Request $r, int $vehicleId)
    {
        Gate::authorize('vehicles.update');
        $vehicle = Vehicle::findOrFail($vehicleId);
        BranchAccess::ensure($r->user(), $vehicle->branch_id);

        $data = $r->validate([
            'service_date' => 'required|date_format:Y-m-d',
            'odometer_km' => 'required|integer|min:0|max:99999999',
            'service_type' => 'required|string|max:100',
            'workshop_name' => 'required|string|max:255',
            'technician_name' => 'nullable|string|max:255',
            'cost_lkr' => 'required|numeric|min:0|max:99999999|decimal:0,2',
            'invoice_ref' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:2000',
        ]);

        $log = VehicleMaintenanceLog::create($data + [
            'vehicle_id' => $vehicle->id,
            'branch_id' => $vehicle->branch_id,
            'created_by' => $r->user()->id,
        ]);

        if ($data['odometer_km'] > $vehicle->mileage) {
            $vehicle->mileage = $data['odometer_km'];
            $vehicle->save();
        }

        app(AuditService::class)->record($r->user()->id, $vehicle->branch_id, 'vehicles.maintenance', 'vehicle', $vehicle->id, ['log_id' => $log->id, 'cost' => $data['cost_lkr']]);

        return response()->json($log, 201);
    }

    public function destroy(Request $r, int $vehicleId, int $logId)
    {
        Gate::authorize('vehicles.update');
        $vehicle = Vehicle::findOrFail($vehicleId);
        BranchAccess::ensure($r->user(), $vehicle->branch_id);

        $log = VehicleMaintenanceLog::where('vehicle_id', $vehicle->id)->where('id', $logId)->firstOrFail();
        $log->delete();

        app(AuditService::class)->record($r->user()->id, $vehicle->branch_id, 'vehicles.maintenance_delete', 'vehicle', $vehicle->id, ['log_id' => $logId]);

        return response()->json(['status' => 'deleted', 'id' => $logId]);
    }
}

