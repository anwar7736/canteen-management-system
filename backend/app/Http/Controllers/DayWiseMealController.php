<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\OrderMeal;
use App\Tenancy\TenantContext;
use DB;

class DayWiseMealController extends Controller
{
    public function GetAllMealByUser(Request $req)
    {
        $user_id = $req->user_id;
        $data = OrderMeal::with('deliveryPartner:id,name')->where('user_id', $user_id)
                        ->orderBy('id', 'desc')->get();
        return $data;
    }
    
    public function GetMealByOrderId(Request $req)
    {
        $order_id = $req->order_id;
        $tenantId = app(TenantContext::class)->id();
        $details = DB::table('users')
                ->join('order_meals', 'order_meals.user_id', 'users.id')
                ->where(['order_meals.id'=>$order_id])
                ->where('users.tenant_id', $tenantId)
                ->where('order_meals.tenant_id', $tenantId)
                ->get();
                
        return $details;
    }
    
    public function GetAllMealDetails(Request $req)
    {
        $data = OrderMeal::with('deliveryPartner:id,name')->orderBy('id', 'desc')->get();
        return $data;
    }
    
    public function GetMealFilterByDate(Request $req)
    {
        $validated = $req->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);
        $data = OrderMeal::with('deliveryPartner:id,name')->whereBetween('meal_given_date', [$validated['from_date'], $validated['to_date']])
                    ->where('user_id', $validated['user_id'])
                    ->orderBy('id', 'desc')->get();
        return $data;
    }
    
    public function GetMealByFilter(Request $req)
    {
        $validated = $req->validate([
            'token_no' => ['nullable', 'integer', 'exists:users,token_no', 'required_without_all:from_date,to_date'],
            'from_date' => ['nullable', 'required_with:to_date', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'required_with:from_date', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);
        $orders = OrderMeal::with('deliveryPartner:id,name');
        if (!empty($validated['from_date']) && !empty($validated['to_date'])) {
            $orders->whereBetween('meal_given_date', [$validated['from_date'], $validated['to_date']]);
        }
        if (!empty($validated['token_no'])) {
            $orders->where('token_no', $validated['token_no']);
        }

        return $orders->orderByDesc('id')->get();
    }
}
