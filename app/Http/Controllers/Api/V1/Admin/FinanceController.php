<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FinanceController extends Controller
{
    public function invoiceIndex(Request $request): JsonResponse
    {
        $query = Invoice::query()->with(['student.applicant', 'lines']);
        if ($request->filled('student_id')) {
            $query->where('student_id', $request->integer('student_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        return response()->json(['data' => $query->latest('issued_at')->paginate($request->integer('per_page', 50))]);
    }

    public function paymentIndex(Request $request): JsonResponse
    {
        $query = Payment::query()->with(['student.applicant', 'allocations.invoice']);
        if ($request->filled('student_id')) {
            $query->where('student_id', $request->integer('student_id'));
        }

        return response()->json(['data' => $query->latest('received_at')->paginate($request->integer('per_page', 50))]);
    }

    public function recordPayment(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['required', 'string', 'size:3'],
            'method' => ['required', 'string', 'max:30'],
            'reference' => ['nullable', 'string', 'max:120'],
            'invoice_id' => ['nullable', 'integer', 'exists:invoices,id'],
        ]);
        $actor = $this->actor($request);

        $payment = DB::transaction(function () use ($validated, $actor, $auditLogger, $request): Payment {
            $payment = Payment::query()->create([
                'receipt_number' => 'RCT-'.now()->format('Y').'-'.str_pad((string) (Payment::query()->count() + 1), 6, '0', STR_PAD_LEFT),
                'student_id' => $validated['student_id'],
                'amount' => $validated['amount'],
                'currency' => $validated['currency'],
                'method' => $validated['method'],
                'reference' => $validated['reference'] ?? null,
                'status' => 'completed',
                'received_at' => now(),
                'received_by' => $actor->id,
            ]);

            $remaining = (float) $validated['amount'];
            $invoiceQuery = Invoice::query()
                ->where('student_id', $validated['student_id'])
                ->where('status', '!=', 'void');
            if (! empty($validated['invoice_id'])) {
                $invoiceQuery->whereKey($validated['invoice_id']);
            }
            $invoices = $invoiceQuery->whereRaw('paid_amount < total_amount')->orderBy('issued_at')->lockForUpdate()->get();
            foreach ($invoices as $invoice) {
                if ($remaining <= 0) {
                    break;
                }
                $balance = (float) $invoice->total_amount - (float) $invoice->paid_amount;
                $allocationAmount = min($remaining, $balance);
                PaymentAllocation::query()->create([
                    'payment_id' => $payment->id,
                    'invoice_id' => $invoice->id,
                    'amount' => $allocationAmount,
                ]);
                $invoice->paid_amount = (float) $invoice->paid_amount + $allocationAmount;
                $invoice->status = (float) $invoice->paid_amount >= (float) $invoice->total_amount ? 'paid' : 'partial';
                $invoice->save();
                $remaining -= $allocationAmount;
            }
            $auditLogger->record($actor, 'Payments', 'payment_recorded', 'payment', $payment->id, afterValues: ['receipt_number' => $payment->receipt_number, 'amount' => $payment->amount, 'student_id' => $payment->student_id], request: $request);

            return $payment;
        });

        return response()->json(['data' => $payment->load('allocations.invoice')], 201);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
