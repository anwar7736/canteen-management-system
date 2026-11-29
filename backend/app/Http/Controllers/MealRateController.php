<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\MealRate;

class MealRateController extends Controller
{
    public function GetMealRate(Request $req)
    {
        $meal_rates = MealRate::all();
        return $meal_rates;
    }

    public function ChangeMealRate(Request $req)
    {
        $validated = $req->validate([
            'id' => ['required', 'integer'],
            'lunch_expiry_time' => ['required', 'string', 'max:255'],
            'dinner_expiry_time' => ['required', 'string', 'max:255'],
            'lunch_rate' => ['required', 'integer', 'min:0'],
            'lunch_rate_bangla' => ['nullable', 'string'],
            'dinner_rate' => ['required', 'integer', 'min:0'],
            'dinner_rate_bangla' => ['nullable', 'string'],
        ]);
        $lunch_rate = $validated['lunch_rate'];
        $dinner_rate = $validated['dinner_rate'];
        date_default_timezone_set("Asia/Dhaka");
        $meal_rate = MealRate::findOrFail($validated['id']);
        $meal_rate->lunch_expiry_time = $validated['lunch_expiry_time'];
        $meal_rate->dinner_expiry_time = $validated['dinner_expiry_time'];
        $meal_rate->lunch_rate = $lunch_rate;
        $meal_rate->lunch_rate_bangla = $validated['lunch_rate_bangla'] ?? '';
        $meal_rate->dinner_rate = $dinner_rate;
        $meal_rate->dinner_rate_bangla = $validated['dinner_rate_bangla'] ?? '';
        $meal_rate->total_rate = $lunch_rate + $dinner_rate;
        $result = $meal_rate->save();
        return $result;
    }
}
