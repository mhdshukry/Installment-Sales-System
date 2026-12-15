<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerDocument;
use App\Services\AuditService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DocumentController extends Controller
{
    private function authorizeDocumentAccess(Request $r, string $docPermission, array $customerFallbackPermissions): void
    {
        $user = $r->user();
        if (! $user) {
            abort(403, 'This action is unauthorized.');
        }
        if ($user->can($docPermission)) {
            return;
        }
        foreach ($customerFallbackPermissions as $fallback) {
            if ($user->can($fallback)) {
                return;
            }
        }
        abort(403, 'This action is unauthorized.');
    }

    public function index(Request $r, int $customer)
    {
        $this->authorizeDocumentAccess($r, 'documents.view', ['customers.view']);
        $record = Customer::findOrFail($customer);
        BranchAccess::ensure($r->user(), $record->branch_id);

        return CustomerDocument::where('customer_id', $customer)->latest('id')->paginate(25);
    }

    public function store(Request $r, int $customer)
    {
        $this->authorizeDocumentAccess($r, 'documents.create', ['customers.create', 'customers.update']);
        $record = Customer::findOrFail($customer);
        BranchAccess::ensure($r->user(), $record->branch_id);
        $data = $r->validate([
            'type' => 'required|in:nic_front,nic_back,photo,supporting',
            'subtype' => 'nullable|string|max:64',
            'label' => 'nullable|string|max:255',
            'file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
        ]);
        $file = $data['file'];
        $bytes = $file->get();
        $reference = (string) Str::uuid();
        $path = 'customer-documents/'.$reference.'.enc';
        Storage::disk('local')->makeDirectory('customer-documents');
        abort_unless(Storage::disk('local')->put($path, Crypt::encryptString($bytes)), 500, 'Document storage failed.');
        try {
            return DB::transaction(function () use ($r, $record, $data, $file, $bytes, $reference, $path) {
                $document = CustomerDocument::create([
                    'reference' => $reference,
                    'customer_id' => $record->id,
                    'uploaded_by' => $r->user()->id,
                    'type' => $data['type'],
                    'subtype' => $data['subtype'] ?? null,
                    'label' => $data['label'] ?? $file->getClientOriginalName(),
                    'path' => $path,
                    'mime' => $file->getMimeType(),
                    'size' => strlen($bytes),
                    'sha256' => hash('sha256', $bytes),
                ]);
                app(AuditService::class)->record($r->user()->id, $record->branch_id, 'documents.upload', 'document', $document->id);

                return response()->json($document, 201);
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
    }

    public function download(Request $r, int $id)
    {
        $this->authorizeDocumentAccess($r, 'documents.view', ['customers.view']);
        $document = CustomerDocument::with('customer')->findOrFail($id);
        BranchAccess::ensure($r->user(), $document->customer->branch_id);
        $bytes = Crypt::decryptString(Storage::disk('local')->get($document->path));
        abort_unless(hash_equals($document->sha256, hash('sha256', $bytes)), 500, 'Document integrity check failed.');
        app(AuditService::class)->record($r->user()->id, $document->customer->branch_id, 'documents.download', 'document', $id);
        $extension = match ($document->mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'pdf',
        };

        return response($bytes)->header('Content-Type', $document->mime)->header('Content-Disposition', 'attachment; filename="'.$document->reference.'.'.$extension.'"')->header('Cache-Control', 'no-store')->header('X-Content-Type-Options', 'nosniff')->header('Content-Security-Policy', 'sandbox');
    }

    public function destroy(Request $r, int $id)
    {
        Gate::authorize('documents.delete');
        $disk = Storage::disk('local');
        $original = null;
        $staged = null;
        try {
            DB::transaction(function () use ($r, $id, $disk, &$original, &$staged) {
                $document = CustomerDocument::with('customer')->whereKey($id)->lockForUpdate()->firstOrFail();
                BranchAccess::ensure($r->user(), $document->customer->branch_id);
                $original = $document->path;
                $staged = 'customer-documents/deleting-'.Str::uuid().'.enc';
                abort_unless($disk->move($original, $staged), 500, 'Document could not be staged for deletion.');
                app(AuditService::class)->record($r->user()->id, $document->customer->branch_id, 'documents.delete', 'document', $document->id);
                $document->delete();
            });
        } catch (\Throwable $exception) {
            if ($staged && $original && $disk->exists($staged)) $disk->move($staged, $original);
            throw $exception;
        }
        if ($staged && ! $disk->delete($staged)) {
            report(new \RuntimeException('Could not remove staged encrypted document: '.$staged));
        }

        return response()->noContent();
    }
}
