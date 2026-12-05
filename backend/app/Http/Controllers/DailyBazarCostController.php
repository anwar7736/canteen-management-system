<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\DailyBazarCost;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class DailyBazarCostController extends Controller
{
    public function GetAllBazarCost()
    {
        return DailyBazarCost::query()
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->get();
    }

    public function GetBazarCostByDate(Request $request)
    {
        $validated = $request->validate([
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);

        return DailyBazarCost::query()
            ->whereNull('deleted_at')
            ->whereBetween('date', [$validated['from_date'], $validated['to_date']])
            ->get();
    }

    public function GetBazarCostById(Request $request)
    {
        $validated = $request->validate([
            'cost_id' => ['required', 'integer'],
        ]);

        return DailyBazarCost::query()
            ->whereNull('deleted_at')
            ->whereKey($validated['cost_id'])
            ->firstOrFail();
    }

    public function AddDailyBazarCost(Request $request)
    {
        $validated = $request->validate([
            'date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999.99'],
        ]);

        $date = $validated['date'] ?? now('Asia/Dhaka')->toDateString();
        $cost = DailyBazarCost::query()->where('date', $date)->first()
            ?? new DailyBazarCost(['date' => $date]);
        $this->fillDateParts($cost, $date);
        $cost->fill([
            'name' => $validated['name'],
            'amount' => $validated['amount'],
        ]);
        $cost->deleted_at = null;
        $cost->save();

        return 1;
    }

    public function EditDailyBazarCost(Request $request)
    {
        $validated = $request->validate([
            'cost_id' => ['required', 'integer'],
            'date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999.99'],
        ]);
        $cost = DailyBazarCost::query()
            ->whereNull('deleted_at')
            ->whereKey($validated['cost_id'])
            ->firstOrFail();
        if (!$this->isCurrentMonth($cost->date)) {
            return 0;
        }

        $date = $validated['date'] ?? $cost->date;
        if (!$this->isCurrentMonth($date)) {
            throw ValidationException::withMessages([
                'date' => 'The bazar date must stay within the current month when editing.',
            ]);
        }

        if ($date !== $cost->date && DailyBazarCost::query()->where('date', $date)->exists()) {
            throw ValidationException::withMessages([
                'date' => 'A bazar cost already exists for that date.',
            ]);
        }

        $this->fillDateParts($cost, $date);
        $cost->fill([
            'name' => $validated['name'],
            'amount' => $validated['amount'],
        ]);
        $cost->save();

        return 1;
    }

    public function DeleteDailyBazarCost(Request $request)
    {
        $validated = $request->validate([
            'cost_id' => ['required', 'integer'],
        ]);
        $cost = DailyBazarCost::query()
            ->whereNull('deleted_at')
            ->whereKey($validated['cost_id'])
            ->firstOrFail();
        if (!$this->isCurrentMonth($cost->date)) {
            return 0;
        }

        $cost->deleted_at = now();
        $cost->save();

        return 1;
    }

    private function fillDateParts(DailyBazarCost $cost, string $date): void
    {
        $parsed = Carbon::createFromFormat('Y-m-d', $date, 'Asia/Dhaka');
        $cost->fill([
            'date' => $date,
            'year' => (int) $parsed->format('Y'),
            'month' => $parsed->format('F'),
        ]);
    }

    private function isCurrentMonth(string $date): bool
    {
        return Carbon::createFromFormat('Y-m-d', $date, 'Asia/Dhaka')
            ->isSameMonth(now('Asia/Dhaka'));
    }
}
