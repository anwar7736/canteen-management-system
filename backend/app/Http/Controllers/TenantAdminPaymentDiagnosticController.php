<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TenantAdminPaymentDiagnosticController extends Controller
{
    private const ISSUE_TYPES = [
        'debit_not_reflected',
        'pending_too_long',
        'failed_but_debited',
        'other',
    ];

    public function index()
    {
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        return Payment::query()
            ->where('tenant_id', $tenantId)
            ->orderByDesc('payment_date')
            ->limit(100)
            ->get(['id', 'token_no', 'year', 'month', 'amount', 'status', 'payment_date']);
    }

    public function diagnose(Request $request)
    {
        $validated = $request->validate([
            'payment_id' => ['required', 'integer'],
            'issue_type' => ['required', Rule::in(self::ISSUE_TYPES)],
        ]);

        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');
        $payment = Payment::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($validated['payment_id'])
            ->firstOrFail();
        $status = (string) $payment->status;

        if (in_array($status, Payment::SETTLED_STATUSES, true)) {
            $guidance = 'This payment is recorded as settled. Check the member’s monthly statement. If the balance is incorrect, review the payment record; do not create a duplicate payment.';
        } elseif (in_array(strtolower($status), ['pending', 'processing'], true)) {
            $guidance = 'The payment is not confirmed as settled. Check the gateway and bank records before taking action; do not mark it paid based only on an assistant suggestion.';
        } elseif (in_array(strtolower($status), ['failed', 'canceled', 'cancelled'], true)) {
            $guidance = 'This attempt is recorded as failed or canceled. Verify gateway and bank records before advising another attempt. If funds were deducted, do not recommend retrying until the original transaction is reconciled.';
        } else {
            $guidance = 'This payment status needs manual review against the gateway and bank records. No payment data has been changed.';
        }

        return response()->json([
            'payment' => [
                'id' => (int) $payment->getKey(),
                'token_no' => (string) $payment->token_no,
                'year' => (int) $payment->year,
                'month' => $payment->month,
                'payment_date' => $payment->payment_date,
                'amount' => (float) $payment->amount,
                'status' => $status,
            ],
            'issue_type' => $validated['issue_type'],
            'guidance' => $guidance,
            'support_path' => '/admin/make_payment',
        ]);
    }
}
