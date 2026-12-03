<?php

namespace App\Services\Finance;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class InvoiceBalance
{
    /**
     * @return Builder<Invoice>
     */
    public function outstandingInvoices(): Builder
    {
        return Invoice::query()
            ->whereNull('voided_at')
            ->whereIn('status', ['issued', 'partial'])
            ->whereColumn('paid_amount', '<', 'total_amount');
    }

    /**
     * @param  Builder<Invoice>  $invoices
     */
    public function amount(Builder $invoices): float
    {
        return (float) $invoices
            ->selectRaw('COALESCE(SUM(total_amount - paid_amount), 0) as balance')
            ->value('balance');
    }

    /**
     * @param  Builder<Invoice>  $invoices
     * @return Collection<int, array{currency: string, outstanding_amount: string}>
     */
    public function amountsByCurrency(Builder $invoices): Collection
    {
        return $invoices
            ->select('currency')
            ->selectRaw('CAST(COALESCE(SUM(total_amount - paid_amount), 0) AS DECIMAL(12, 2)) as outstanding_amount')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get()
            ->map(fn (Invoice $invoice): array => [
                'currency' => $invoice->currency,
                'outstanding_amount' => number_format((float) $invoice->getAttribute('outstanding_amount'), 2, '.', ''),
            ]);
    }

    /**
     * @param  list<int>  $studentIds
     * @return Collection<int, list<array{currency: string, outstanding_amount: string}>>
     */
    public function amountsByStudent(array $studentIds): Collection
    {
        if ($studentIds === []) {
            return collect();
        }

        return $this->outstandingInvoices()
            ->whereIn('student_id', $studentIds)
            ->select(['student_id', 'currency'])
            ->selectRaw('CAST(COALESCE(SUM(total_amount - paid_amount), 0) AS DECIMAL(12, 2)) as outstanding_amount')
            ->groupBy('student_id', 'currency')
            ->orderBy('currency')
            ->get()
            ->groupBy('student_id')
            ->map(fn (Collection $balances): array => $balances
                ->map(fn (Invoice $invoice): array => [
                    'currency' => $invoice->currency,
                    'outstanding_amount' => number_format((float) $invoice->getAttribute('outstanding_amount'), 2, '.', ''),
                ])
                ->values()
                ->all());
    }
}
