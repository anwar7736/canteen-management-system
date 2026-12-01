<?php

namespace App\Http\Controllers;

use App\Models\OrderMeal;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MemberReportController extends Controller
{
    private const MAX_REPORT_DAYS = 366;
    private const MAX_REPORT_ROWS = 500;

    public function generate(Request $request)
    {
        $validated = $request->validate([
            'report_type' => ['required', Rule::in(['meal_activity', 'payment_summary'])],
            'from_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:to_date'],
            'to_date' => [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:from_date',
                'before_or_equal:'.now('Asia/Dhaka')->toDateString(),
            ],
        ]);

        $fromDate = Carbon::createFromFormat('Y-m-d', $validated['from_date'], 'Asia/Dhaka');
        $toDate = Carbon::createFromFormat('Y-m-d', $validated['to_date'], 'Asia/Dhaka');
        if ($fromDate->diffInDays($toDate) > self::MAX_REPORT_DAYS - 1) {
            throw ValidationException::withMessages([
                'from_date' => ['Reports can cover up to 366 days.'],
            ]);
        }

        return match ($validated['report_type']) {
            'meal_activity' => $this->mealActivity($request->user(), $validated),
            'payment_summary' => $this->paymentSummary($request->user(), $validated),
        };
    }

    private function mealActivity(User $member, array $period)
    {
        $orders = OrderMeal::query()
            ->where('user_id', $member->getKey())
            ->whereBetween('meal_given_date', [$period['from_date'], $period['to_date']]);

        $totals = (clone $orders)->selectRaw(
            'COUNT(*) as order_count,
             COALESCE(SUM(lunch), 0) as lunch_quantity,
             COALESCE(SUM(dinner), 0) as dinner_quantity,
             COALESCE(SUM(total_meal), 0) as meal_quantity,
             COALESCE(SUM(total_amount), 0) as order_amount,
             COALESCE(SUM(delivery_charge), 0) as delivery_charge'
        )->first();

        $rows = (clone $orders)->selectRaw(
            'meal_given_date as date,
             COUNT(*) as order_count,
             COALESCE(SUM(lunch), 0) as lunch_quantity,
             COALESCE(SUM(dinner), 0) as dinner_quantity,
             COALESCE(SUM(total_meal), 0) as meal_quantity,
             COALESCE(SUM(total_amount), 0) as order_amount,
             COALESCE(SUM(delivery_charge), 0) as delivery_charge'
        )
            ->groupBy('meal_given_date')
            ->orderBy('meal_given_date')
            ->limit(self::MAX_REPORT_DAYS)
            ->get();

        return response()->json([
            'report_type' => 'meal_activity',
            'period' => $this->period($period),
            'totals' => [
                'order_count' => (int) $totals->order_count,
                'lunch_quantity' => (int) $totals->lunch_quantity,
                'dinner_quantity' => (int) $totals->dinner_quantity,
                'meal_quantity' => (int) $totals->meal_quantity,
                'order_amount' => (float) $totals->order_amount,
                'delivery_charge' => (float) $totals->delivery_charge,
            ],
            'rows' => $rows,
        ]);
    }

    private function paymentSummary(User $member, array $period)
    {
        $payments = Payment::query()
            ->where('token_no', $member->token_no)
            ->whereBetween('payment_date', [$period['from_date'], $period['to_date']]);
        $settledStatuses = Payment::SETTLED_STATUSES;
        $placeholders = implode(', ', array_fill(0, count($settledStatuses), '?'));

        $totals = (clone $payments)->selectRaw(
            "COUNT(*) as payment_count,
             COALESCE(SUM(CASE WHEN status IN ({$placeholders}) THEN 1 ELSE 0 END), 0) as settled_payment_count,
             COALESCE(SUM(CASE WHEN status IN ({$placeholders}) THEN amount ELSE 0 END), 0) as settled_amount,
             COALESCE(SUM(CASE WHEN status NOT IN ({$placeholders}) THEN 1 ELSE 0 END), 0) as other_payment_count,
             COALESCE(SUM(CASE WHEN status NOT IN ({$placeholders}) THEN amount ELSE 0 END), 0) as other_amount",
            [
                ...$settledStatuses,
                ...$settledStatuses,
                ...$settledStatuses,
                ...$settledStatuses,
            ]
        )->first();

        $rows = (clone $payments)->selectRaw(
            'payment_date as date, status, COUNT(*) as payment_count, COALESCE(SUM(amount), 0) as amount'
        )
            ->groupBy('payment_date', 'status')
            ->orderBy('payment_date')
            ->orderBy('status')
            ->limit(self::MAX_REPORT_ROWS + 1)
            ->get();
        $rowsTruncated = $rows->count() > self::MAX_REPORT_ROWS;

        return response()->json([
            'report_type' => 'payment_summary',
            'period' => $this->period($period),
            'totals' => [
                'payment_count' => (int) $totals->payment_count,
                'settled_payment_count' => (int) $totals->settled_payment_count,
                'settled_amount' => (float) $totals->settled_amount,
                'other_payment_count' => (int) $totals->other_payment_count,
                'other_amount' => (float) $totals->other_amount,
            ],
            'rows' => $rows->take(self::MAX_REPORT_ROWS)->values(),
            'rows_truncated' => $rowsTruncated,
        ]);
    }

    private function period(array $period): array
    {
        return [
            'from_date' => $period['from_date'],
            'to_date' => $period['to_date'],
        ];
    }
}
