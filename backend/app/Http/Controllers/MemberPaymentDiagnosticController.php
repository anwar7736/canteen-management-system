<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MemberPaymentDiagnosticController extends Controller
{
    private const ISSUE_TYPES = [
        'debit_not_reflected',
        'pending_too_long',
        'failed_but_debited',
        'other',
    ];

    public function index(Request $request)
    {
        return Payment::query()
            ->where('token_no', $request->user()->token_no)
            ->orderByDesc('payment_date')
            ->limit(20)
            ->get(['id', 'year', 'month', 'amount', 'status', 'payment_date']);
    }

    public function diagnose(Request $request)
    {
        $validated = $request->validate([
            'payment_id' => ['required', 'integer'],
            'issue_type' => ['required', Rule::in(self::ISSUE_TYPES)],
        ]);

        $payment = Payment::query()
            ->where('token_no', $request->user()->token_no)
            ->whereKey($validated['payment_id'])
            ->firstOrFail();
        $status = (string) $payment->status;

        if (in_array($status, Payment::SETTLED_STATUSES, true)) {
            $guidance = 'This payment is recorded as settled. Check the matching monthly statement. If the balance is still incorrect, contact your canteen administrator and do not make a duplicate payment.';
        } elseif (in_array(strtolower($status), ['pending', 'processing'], true)) {
            $guidance = 'The payment has not been confirmed as settled yet. Check again later. If your bank account was charged, do not retry the payment; contact your canteen administrator.';
        } elseif (in_array(strtolower($status), ['failed', 'canceled', 'cancelled'], true)) {
            $guidance = 'This payment attempt is recorded as failed or canceled. Check your bank account first. If money was deducted, do not retry; contact your canteen administrator.';
        } else {
            $guidance = 'The payment status needs review by your canteen administrator. Do not share card numbers, PINs, passwords, or OTPs, and avoid making a duplicate payment.';
        }

        return response()->json([
            'payment' => [
                'year' => (int) $payment->year,
                'month' => $payment->month,
                'payment_date' => $payment->payment_date,
                'amount' => (float) $payment->amount,
                'status' => $status,
            ],
            'issue_type' => $validated['issue_type'],
            'guidance' => $guidance,
            'support_path' => '/send_message',
        ]);
    }
}
