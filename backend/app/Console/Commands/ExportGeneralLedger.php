<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\AccountingIntegrationController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ExportGeneralLedger extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'accounting:export-gl
                            {--from= : Start date (YYYY-MM-DD, defaults to 30 days ago)}
                            {--to= : End date (YYYY-MM-DD, defaults to today)}
                            {--branch= : Filter by branch ID}
                            {--format=json : Output format: json, xero, quickbooks, sage}
                            {--output= : Destination file path to save CSV or JSON}
                            {--webhook= : Destination webhook URL to push payload}
                            {--secret= : HMAC secret key (defaults to APP_KEY)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate and export balanced General Ledger journals for external accounting packages (Xero, QuickBooks, Sage 50) and dispatch webhooks';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $startDate = $this->option('from') ?: now()->subDays(30)->toDateString();
        $endDate = $this->option('to') ?: now()->toDateString();
        $branchId = $this->option('branch') ? (int) $this->option('branch') : null;
        $format = strtolower($this->option('format') ?: 'json');
        $outputPath = $this->option('output');
        $webhookUrl = $this->option('webhook');
        $secret = $this->option('secret') ?: config('app.key');

        $this->info("=== Installment365 General Ledger Export Engine ===");
        $this->line("Period: <comment>{$startDate}</comment> to <comment>{$endDate}</comment>");
        if ($branchId) {
            $this->line("Branch ID: <comment>{$branchId}</comment>");
        }
        $this->line("Format: <comment>{$format}</comment>");

        $entries = AccountingIntegrationController::buildJournalEntries($startDate, $endDate, $branchId);
        $totalDebits = array_sum(array_column($entries, 'debit'));
        $totalCredits = array_sum(array_column($entries, 'credit'));
        $isBalanced = abs($totalDebits - $totalCredits) < 0.01;

        $this->newLine();
        $this->table(
            ['Metric', 'Value'],
            [
                ['Total Journal Lines', count($entries)],
                ['Total Debits (LKR)', number_format($totalDebits, 2)],
                ['Total Credits (LKR)', number_format($totalCredits, 2)],
                ['Balanced State', $isBalanced ? '<info>BALANCED (0.00 Variance)</info>' : '<error>OUT OF BALANCE</error>'],
            ]
        );

        // Render file content based on requested format
        $content = '';
        if ($format === 'xero') {
            $res = AccountingIntegrationController::renderXeroCsv($entries, $startDate, $endDate);
            $content = $res->getContent();
        } elseif ($format === 'quickbooks') {
            $res = AccountingIntegrationController::renderQuickBooksCsv($entries, $startDate, $endDate);
            $content = $res->getContent();
        } elseif ($format === 'sage') {
            $res = AccountingIntegrationController::renderSageCsv($entries, $startDate, $endDate);
            $content = $res->getContent();
        } else {
            $content = json_encode([
                'system' => 'Installment365 General Ledger Engine',
                'period' => ['start_date' => $startDate, 'end_date' => $endDate],
                'total_journals' => count($entries),
                'total_debit' => round($totalDebits, 2),
                'total_credit' => round($totalCredits, 2),
                'balanced' => $isBalanced,
                'entries' => $entries,
            ], JSON_PRETTY_PRINT);
        }

        // Save to file if output specified
        if ($outputPath) {
            $dir = dirname($outputPath);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($outputPath, $content);
            $this->info("Export saved to: <comment>{$outputPath}</comment> (" . strlen($content) . " bytes)");
        }

        // Dispatch webhook if URL specified
        if ($webhookUrl) {
            $this->line("Dispatching outbound webhook to <comment>{$webhookUrl}</comment>...");
            $payload = [
                'system' => 'Installment365 General Ledger Engine',
                'period' => ['start_date' => $startDate, 'end_date' => $endDate],
                'total_journals' => count($entries),
                'total_debit' => round($totalDebits, 2),
                'total_credit' => round($totalCredits, 2),
                'balanced' => $isBalanced,
                'entries' => $entries,
            ];
            $jsonPayload = json_encode($payload);
            $signature = hash_hmac('sha256', $jsonPayload, $secret);

            try {
                $response = Http::timeout(15)->withHeaders([
                    'X-Installment365-Signature' => "sha256={$signature}",
                    'X-Installment365-Event' => 'accounting.gl.sync',
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'Installment365-GL-Bridge/2.4',
                ])->post($webhookUrl, $payload);

                if ($response->successful()) {
                    $this->info("Webhook dispatched successfully (HTTP {$response->status()}).");
                } else {
                    $this->warn("Webhook responded with HTTP {$response->status()}: " . Str::limit($response->body(), 200));
                }
            } catch (\Throwable $e) {
                $this->error("Webhook delivery failed: {$e->getMessage()}");
            }
        }

        return $isBalanced ? self::SUCCESS : self::FAILURE;
    }
}
