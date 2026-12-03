<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use App\Services\Finance\InvoiceBalance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FinanceController extends Controller
{
    public function invoiceIndex(Request $request, CampusAccess $campusAccess): JsonResponse
    {
        $query = Invoice::query()->with(['student.applicant', 'lines']);
        $this->scopeStudents($query, $request, $campusAccess);
        if ($request->filled('student_id')) {
            $query->where('student_id', $request->integer('student_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        return response()->json(['data' => $query->latest('issued_at')->paginate($request->integer('per_page', 50))]);
    }

    public function paymentIndex(Request $request, CampusAccess $campusAccess): JsonResponse
    {
        $query = Payment::query()->with(['student.applicant', 'allocations.invoice']);
        $this->scopePaymentStudents($query, $request, $campusAccess);
        if ($request->filled('student_id')) {
            $query->where('student_id', $request->integer('student_id'));
        }

        return response()->json(['data' => $query->latest('received_at')->paginate($request->integer('per_page', 50))]);
    }

    public function recordPayment(
        Request $request,
        AuditLogger $auditLogger,
        CampusAccess $campusAccess,
        InvoiceBalance $invoiceBalance,
    ): JsonResponse {
        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['required', 'string', 'size:3'],
            'method' => ['required', 'string', 'max:30'],
            'payment_date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:120'],
            'invoice_id' => ['nullable', 'integer', 'exists:invoices,id'],
        ]);
        $validated['currency'] = Str::upper($validated['currency']);
        $method = Str::lower(str_replace([' ', '-'], '_', trim($validated['method'])));
        $configuredMethods = DB::table('system_settings')->where('key', 'payment.methods')->value('value');
        $allowedMethods = $configuredMethods === null
            ? ['cash', 'bank_transfer', 'pos', 'cheque', 'online']
            : json_decode((string) $configuredMethods, true);
        if (! is_array($allowedMethods)) {
            throw new \RuntimeException('The configured payment methods setting must be an array.');
        }
        foreach ($allowedMethods as $configuredMethod) {
            if (! is_string($configuredMethod) || trim($configuredMethod) === '') {
                throw new \RuntimeException('Each configured payment method must be a non-empty string.');
            }
        }
        $allowedMethods = array_map(
            fn (string $configuredMethod): string => Str::lower(str_replace([' ', '-'], '_', trim($configuredMethod))),
            $allowedMethods,
        );
        if (! in_array($method, $allowedMethods, true)) {
            throw ValidationException::withMessages(['method' => ['The selected payment method is not enabled.']]);
        }
        if ($method !== 'cash' && empty($validated['reference'])) {
            throw ValidationException::withMessages(['reference' => ['A reference is required for non-cash payments.']]);
        }
        $paymentDate = Carbon::parse($validated['payment_date']);
        if ($paymentDate->isFuture()) {
            throw ValidationException::withMessages(['payment_date' => ['A payment date cannot be in the future.']]);
        }
        $actor = $this->actor($request);
        $student = Student::query()->findOrFail($validated['student_id']);
        if (! $actor->isBootstrapAdministrator() && $student->campus_id !== null) {
            $campusAccess->findFor($actor, $student->campus_id);
        }

        $result = DB::transaction(function () use ($validated, $method, $paymentDate, $actor, $auditLogger, $request, $invoiceBalance): array {
            $invoiceQuery = $invoiceBalance->outstandingInvoices()
                ->where('student_id', $validated['student_id'])
                ->where('currency', $validated['currency'])
                ->whereRaw('paid_amount < total_amount');
            if (! empty($validated['invoice_id'])) {
                $invoiceQuery->whereKey($validated['invoice_id']);
            }
            $invoices = $invoiceQuery->orderBy('issued_at')->lockForUpdate()->get();
            if ($invoices->isEmpty()) {
                throw ValidationException::withMessages([
                    'invoice_id' => ['No matching unpaid invoice exists for this student and currency.'],
                ]);
            }
            $outstanding = $invoices->sum(fn (Invoice $invoice): float => (float) $invoice->total_amount - (float) $invoice->paid_amount);
            $allowOverpaymentValue = DB::table('system_settings')->where('key', 'payment.allow_overpayment')->value('value');
            $allowOverpayment = $allowOverpaymentValue !== null
                && filter_var(json_decode((string) $allowOverpaymentValue, true), FILTER_VALIDATE_BOOLEAN);
            if ((float) $validated['amount'] > $outstanding && ! $allowOverpayment) {
                throw ValidationException::withMessages([
                    'amount' => ['The payment exceeds the outstanding invoice balance.'],
                ]);
            }
            $duplicateReference = ! empty($validated['reference']) && Payment::query()
                ->where('student_id', $validated['student_id'])
                ->where('method', $method)
                ->where('reference', $validated['reference'])
                ->exists();
            $payment = Payment::query()->create([
                'receipt_number' => 'RCT-'.now()->format('Y').'-'.Str::upper((string) Str::ulid()),
                'student_id' => $validated['student_id'],
                'amount' => $validated['amount'],
                'unallocated_amount' => 0,
                'currency' => $validated['currency'],
                'method' => $method,
                'reference' => $validated['reference'] ?? null,
                'status' => 'completed',
                'received_at' => $paymentDate,
                'received_by' => $actor->id,
            ]);

            $remaining = (float) $validated['amount'];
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
            $payment->update(['unallocated_amount' => max(0, $remaining)]);
            $auditLogger->record($actor, 'Payments', 'payment_recorded', 'payment', $payment->id, afterValues: ['receipt_number' => $payment->receipt_number, 'amount' => $payment->amount, 'student_id' => $payment->student_id], request: $request);

            return [
                'payment' => $payment,
                'warnings' => $duplicateReference ? ['A payment with this student, method, and reference already exists.'] : [],
            ];
        });

        return response()->json([
            'data' => $result['payment']->load('allocations.invoice'),
            'warnings' => $result['warnings'],
        ], 201);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    private function scopeStudents($query, Request $request, CampusAccess $campusAccess): void
    {
        $actor = $this->actor($request);
        if (! $actor->isBootstrapAdministrator()) {
            $campusIds = $campusAccess->queryFor($actor)->select('campuses.id');
            $query->whereHas('student', fn ($students) => $students->whereIn('campus_id', $campusIds));
        }
    }

    private function scopePaymentStudents($query, Request $request, CampusAccess $campusAccess): void
    {
        $this->scopeStudents($query, $request, $campusAccess);
    }
}
