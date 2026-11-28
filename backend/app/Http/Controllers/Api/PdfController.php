<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\InstallmentAccount;
use App\Models\InstallmentPayment;
use App\Models\Sale;
use App\Services\AuditService;
use App\Services\InstallmentService;
use App\Support\BranchAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PdfController extends Controller
{
    public function sale(Request $r, int $id)
    {
        Gate::authorize('sales.view');
        $record = Sale::with('items.product', 'payments', 'customer')->findOrFail($id);
        BranchAccess::ensure($r->user(), $record->branch_id);

        return $this->render($r, 'Invoice', $record->toArray(), $record->items->toArray(), $record->branch_id);
    }

    public function contract(Request $r, int $id, InstallmentService $service)
    {
        Gate::authorize('installments.view');
        $record = InstallmentAccount::with('schedules')->findOrFail($id);
        BranchAccess::ensure($r->user(), $record->branch_id);
        $sale = Sale::with('customer')->findOrFail($record->sale_id);

        return $this->render($r, 'Installment agreement', $record->toArray() + ['customer' => $sale->customer?->toArray(), 'outstanding' => $service->balance($id), 'total' => bcadd($record->principal, $record->interest, 2)], $record->schedules->toArray(), $record->branch_id);
    }

    public function quotation(Request $r, int $id)
    {
        Gate::authorize('quotations.view');
        $record = DB::table('quotations')->find($id);
        abort_unless($record, 404);
        BranchAccess::ensure($r->user(), $record->branch_id);
        $items = DB::table('quotation_items as i')->join('products as p', 'p.id', '=', 'i.product_id')->where('quotation_id', $id)->select('i.*', 'p.name')->get()->map(fn ($row) => (array) $row)->all();

        return $this->render($r, 'Quotation', (array) $record + ['customer' => (array) DB::table('customers')->select('name', 'address', 'phone')->find($record->customer_id)], $items, $record->branch_id);
    }

    public function collection(Request $r, int $id, InstallmentService $service)
    {
        Gate::authorize('installments.view');
        $payment = InstallmentPayment::findOrFail($id);
        $account = InstallmentAccount::findOrFail($payment->installment_account_id);
        BranchAccess::ensure($r->user(), $account->branch_id);
        $sale = Sale::with('customer')->findOrFail($account->sale_id);
        $record = $payment->toArray() + ['reference' => $payment->receipt, 'total' => $payment->amount, 'customer' => $sale->customer?->toArray(), 'outstanding' => $service->balance($account->id)];
        $lines = [['name' => 'Collection for agreement '.$account->document_number, 'quantity' => '1', 'unit_price' => $payment->amount, 'line_total' => $payment->amount]];

        return $this->render($r, 'Collection receipt', $record, $lines, $account->branch_id);
    }

    private function render(Request $r, string $title, array $record, array $lines, int $branch)
    {
        $validated = $r->validate(['paper' => 'sometimes|in:a4,a5']);
        $paper = $validated['paper'] ?? 'a4';
        app(AuditService::class)->record($r->user()->id, $branch, 'documents.generate', $title, $record['id']);

        $orientation = $paper === 'a5' ? 'landscape' : 'portrait';
        $pdf = Pdf::loadView('documents.transaction', [
            'title' => $title,
            'record' => $record,
            'lines' => $lines,
            'company' => Company::first(),
            'paper' => $paper,
        ])->setPaper($paper, $orientation)->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false]);
        $pdf->render();
        $pdf->getDomPDF()->getCanvas()->page_text($paper === 'a5' ? 480 : 475, $paper === 'a5' ? 395 : 815, 'Page {PAGE_NUM} of {PAGE_COUNT}', null, 8);

        return $pdf->download(($record['document_number'] ?? $record['reference'] ?? 'document-'.$record['id']).'.pdf');
    }
}
