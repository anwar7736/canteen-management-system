<?php

namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Models\OrderMeal;
use App\Models\DeliveryPartner;
use App\Models\MealRate;
use App\Models\Payment;
use App\Models\User;
use App\Models\TenantDeliverySetting;
use App\Tenancy\TenantContext;
use App\Services\NotificationDeliveryService;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;

class OrderMealController extends Controller
{
    private function notifyOrderChange(User $actor, User $member, string $title, string $body): void
    {
        $recipients = $actor->role === 'admin'
            ? collect([$member])
            : User::where('role', 'admin')->get();

        app(NotificationDeliveryService::class)->send(
            $actor,
            $recipients,
            $title,
            $body,
            $actor->role === 'admin' ? '/order_daily_meal' : '/admin/order_daily_meal'
        );
    }

    private function defaultDeliveryCharge(): int
    {
        return (int) (TenantDeliverySetting::query()->value('default_charge') ?? 10);
    }

    private function memberOrderPermissions(OrderMeal $order, ?MealRate $mealRate = null, bool $allowDeleted = false): array
    {
        $denied = [
            'lunch_editable' => false,
            'dinner_editable' => false,
            'details_editable' => false,
            'order_editable' => false,
            'cancel_editable' => false,
        ];
        if (
            $order->status !== 'Pending'
            || ($order->trashed() && !$allowDeleted)
            || (!$order->trashed() && $allowDeleted)
        ) {
            return $denied;
        }

        $mealRate = $mealRate ?? MealRate::first();
        abort_unless(
            $mealRate && $mealRate->lunch_expiry_time && $mealRate->dinner_expiry_time,
            503,
            'Meal deadlines are not configured.'
        );

        $mealDay = Carbon::parse($order->meal_given_date, 'Asia/Dhaka')->startOfDay();
        $cutoffDay = $mealDay->copy()->subDay();
        $lunchCutoff = $cutoffDay->copy()->setTimeFromTimeString($mealRate->lunch_expiry_time);
        $dinnerCutoff = $cutoffDay->copy()->setTimeFromTimeString($mealRate->dinner_expiry_time);
        $now = now('Asia/Dhaka');
        $lunchEditable = $now->lt($lunchCutoff);
        $dinnerEditable = $now->lt($dinnerCutoff);

        $orderedMealCutoffs = [];
        if ((int) $order->lunch > 0) {
            $orderedMealCutoffs[] = $lunchCutoff;
        }
        if ((int) $order->dinner > 0) {
            $orderedMealCutoffs[] = $dinnerCutoff;
        }

        $detailsEditable = count($orderedMealCutoffs) > 0;
        $cancelEditable = count($orderedMealCutoffs) > 0;
        foreach ($orderedMealCutoffs as $cutoff) {
            if (!$now->lt($cutoff)) {
                $cancelEditable = false;
            }
        }
        if ($detailsEditable) {
            usort($orderedMealCutoffs, fn (Carbon $left, Carbon $right) => $left->getTimestamp() <=> $right->getTimestamp());
            $detailsEditable = $now->lt($orderedMealCutoffs[0]);
        }

        return [
            'lunch_editable' => $lunchEditable,
            'dinner_editable' => $dinnerEditable,
            'details_editable' => $detailsEditable,
            'order_editable' => $lunchEditable || $dinnerEditable || $detailsEditable,
            'cancel_editable' => $cancelEditable,
        ];
    }

    public function CountSummary($token_no, ?string $date = null)
    {
        $now = $date ? Carbon::parse($date, 'Asia/Dhaka') : now('Asia/Dhaka');
        $first_day = $now->copy()->startOfMonth()->toDateString();
        $last_day = $now->copy()->endOfMonth()->toDateString();

        $meal_rate = MealRate::select('lunch_rate', 'dinner_rate')->first();
        abort_unless($meal_rate, 503, 'Meal rates are not configured.');
        $order_summary = OrderMeal::where('token_no', $token_no)
            ->where('status', 'Completed')
            ->whereBetween('meal_given_date', [$first_day, $last_day])
            ->selectRaw(
                'COALESCE(SUM(lunch), 0) as total_lunch,
                 COALESCE(SUM(dinner), 0) as total_dinner,
                 COALESCE(SUM(delivery_charge), 0) as total_delivery_cost'
            )
            ->first();
        $total_lunch = $order_summary->total_lunch;
        $lunch_cost = $meal_rate->lunch_rate * $total_lunch;
        $total_dinner = $order_summary->total_dinner;
        $total_delivery_cost = $order_summary->total_delivery_cost;
        $dinner_cost = $meal_rate->dinner_rate * $total_dinner;

        $total_meal = $total_lunch + $total_dinner;

        $total_cost = $lunch_cost +  $dinner_cost + $total_delivery_cost;

        $total_payment = Payment::settled()
            ->where('token_no', (string) $token_no)
            ->whereBetween('payment_date', [$first_day, $last_day])
            ->sum('amount');

        $give_take = $total_cost - $total_payment;

        $give = '';
        $take = '';

        if($give_take < 0)
        {
            $take = abs($give_take);
            $give = 0;
        }
        else {
            $take = 0;
            $give = $give_take;
        }

        $year = $now->year;
        $months = ["January", "February", "March", 
        "April", "May", "June", 
        "July", "August", "September", 
        "October", "November", "December"];
        $month = $months[$now->month - 1];
        return array(
            "total_lunch" => $total_lunch, 
            "lunch_cost" => $lunch_cost,  
            "total_dinner" => $total_dinner, 
            "dinner_cost" => $dinner_cost, 
            "total_meal" => $total_meal,
            "total_delivery_charge" => $total_delivery_cost,
            "total_cost" => $total_cost,
            "total_payment" => $total_payment,
            "give" => $give,
            "take" => $take,
            "year"  =>  $year,
            "month" => $month,
        );
    }

    private function refreshMonthlyStatement(string $tokenNo, string $mealDate): void
    {
        $summary = $this->CountSummary($tokenNo, $mealDate);
        DB::table('monthly_statements')->updateOrInsert(
            [
                'tenant_id' => app(TenantContext::class)->id(),
                'year' => $summary['year'],
                'month' => $summary['month'],
                'token_no' => $tokenNo,
            ],
            [
                'total_lunch' => $summary['total_lunch'],
                'lunch_cost' => $summary['lunch_cost'],
                'total_dinner' => $summary['total_dinner'],
                'dinner_cost' => $summary['dinner_cost'],
                'total_meal' => $summary['total_meal'],
                'total_delivery_charge' => $summary['total_delivery_charge'],
                'total_cost' => $summary['total_cost'],
                'total_payment' => $summary['total_payment'],
                'give' => $summary['give'],
                'take' => $summary['take'],
            ]
        );
    }
    public function OrderDailyMeal(Request $req)
    {
        $actor = $req->user();
        $deliveryRules = $actor->role === 'admin'
            ? [
                'delivery_partner_id' => [
                    'required_if:parcel,1',
                    'nullable',
                    'integer',
                    Rule::exists('delivery_partners', 'id')
                        ->where('tenant_id', app(TenantContext::class)->id())
                        ->where('status', 'active'),
                ],
                'delivery_charge' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            ]
            : [
                'delivery_partner_id' => ['prohibited'],
                'delivery_charge' => ['prohibited'],
            ];
        $mealDateRules = ['sometimes', 'date_format:Y-m-d'];
        if ($actor->role === 'user') {
            $mealDateRules[] = 'after_or_equal:'.now('Asia/Dhaka')->addDay()->toDateString();
        }

        $validated = $req->validate([
            'token_no' => ['required', 'string', 'max:50'],
            'lunch' => ['required', 'integer', 'min:0', 'max:5'],
            'dinner' => ['required', 'integer', 'min:0', 'max:5'],
            'parcel' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'meal_given_date' => $mealDateRules,
        ] + $deliveryRules);
        if ((int) $validated['lunch'] === 0 && (int) $validated['dinner'] === 0) {
            throw ValidationException::withMessages([
                'meal' => 'Choose at least one meal quantity.',
            ]);
        }

        $token_no = $actor->role === 'user' ? (string) $actor->token_no : $validated['token_no'];
        $lunch = (int) $validated['lunch'];
        $dinner = (int) $validated['dinner'];
        $parcel = (bool) $validated['parcel'];
        $notes = $validated['notes'] ?? null;
        $total_meal      =  $lunch + $dinner;
        
        $user = User::where('token_no', $token_no)->first();
        abort_unless($user, 404, 'The selected member could not be found.');
        $user_id = $user->getKey();

        $meal_given_date = $validated['meal_given_date'] ?? now('Asia/Dhaka')->addDay()->toDateString();

        $meal_rates    =  MealRate::first();
        abort_unless($meal_rates, 503, 'Meal rates are not configured.');
        $lunch_rate    =  $meal_rates->lunch_rate;
        $dinner_rate   =  $meal_rates->dinner_rate;
        $lunch_amount  =  $lunch_rate * $lunch ;
        $dinner_amount =  $dinner_rate * $dinner;
        $total_amount  =  $lunch_amount + $dinner_amount;
        $deliveryCharge = $parcel
            ? ($actor->role === 'admin' && isset($validated['delivery_charge'])
                ? (int) $validated['delivery_charge']
                : $this->defaultDeliveryCharge())
            : 0;

        $order = DB::transaction(function () use (
            $user_id,
            $token_no,
            $meal_given_date,
            $lunch,
            $dinner,
            $lunch_amount,
            $dinner_amount,
            $total_amount,
            $total_meal,
            $deliveryCharge,
            $actor,
            $parcel,
            $validated,
            $notes
        ) {
            User::query()->whereKey($user_id)->lockForUpdate()->firstOrFail();
            $existingOrder = OrderMeal::where([
                'user_id' => $user_id,
                'token_no' => $token_no,
                'meal_given_date' => $meal_given_date,
            ])->exists();
            if ($existingOrder) return null;

            $order = new OrderMeal;
            $order->user_id = $user_id;
            $order->token_no = $token_no;
            $order->lunch = $lunch;
            $order->lunch_amount = $lunch_amount;
            $order->dinner = $dinner;
            $order->dinner_amount = $dinner_amount;
            $order->total_meal = $total_meal;
            $order->delivery_charge = $deliveryCharge;
            $order->delivery_partner_id = $actor->role === 'admin' && $parcel
                ? ($validated['delivery_partner_id'] ?? null)
                : null;
            $order->is_parcel = $parcel ? 'Yes' : 'No';
            $order->total_amount = $total_amount + $deliveryCharge;
            $order->notes = $notes;
            $order->meal_given_date = $meal_given_date;
            $order->status = 'Pending';
            if (!$order->save()) {
                throw new \RuntimeException('The meal order could not be saved.');
            }

            return $order;
        });

        if (!$order) {
            return response()->json([
                'message' => "An order already exists for this member on {$meal_given_date}. Choose another date or update the existing order.",
            ], 409);
        }

        $this->refreshMonthlyStatement((string) $token_no, $meal_given_date);
        $this->notifyOrderChange(
            $actor,
            $user,
            $actor->role === 'admin' ? 'Meal order placed' : 'New meal order',
            $actor->role === 'admin'
                ? "Your meal order for {$meal_given_date} was placed by the admin."
                : e($actor->name)." placed a meal order for {$meal_given_date}."
        );

        return 1;
    }

    public function GetTodayOrderInfo(Request $req)
    {
        $validated = $req->validate([
            'date' => [
                'sometimes',
                'date_format:Y-m-d',
                'after_or_equal:'.now('Asia/Dhaka')->addDay()->toDateString(),
            ],
            'from_date' => ['sometimes', 'required_with:to_date', 'date_format:Y-m-d'],
            'to_date' => ['sometimes', 'required_with:from_date', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'include_cancelled' => ['sometimes', 'boolean'],
        ]);
        $user_id = $req->user_id;
        $token_no = $req->token_no;
        $orders = OrderMeal::with('deliveryPartner:id,name')->where([
            'user_id'=>$user_id, 
            'token_no'=>$token_no, 
        ]);
        if (isset($validated['from_date'], $validated['to_date'])) {
            $orders->whereBetween('meal_given_date', [$validated['from_date'], $validated['to_date']]);
        } else {
            $meal_given_date = $validated['date'] ?? now('Asia/Dhaka')->addDay()->toDateString();
            $orders->where('meal_given_date', $meal_given_date);
        }

        if ($req->boolean('include_cancelled')) {
            $orders->withTrashed();
        }

        $orders = $orders->orderByDesc('meal_given_date')->orderByDesc('id')->get();
        $mealRate = $orders->contains(fn (OrderMeal $order) => !$order->trashed())
            ? MealRate::first()
            : null;
        if ($orders->contains(fn (OrderMeal $order) => !$order->trashed())) {
            abort_unless($mealRate, 503, 'Meal deadlines are not configured.');
        }

        return $orders->map(function (OrderMeal $order) use ($mealRate) {
            if ($order->trashed()) {
                $order->setAttribute('status', 'Cancelled');
                $permissions = [
                    'lunch_editable' => false,
                    'dinner_editable' => false,
                    'details_editable' => false,
                    'order_editable' => false,
                    'cancel_editable' => false,
                ];
            } else {
                $permissions = $this->memberOrderPermissions($order, $mealRate);
            }

            foreach ($permissions as $key => $value) {
                $order->setAttribute($key, $value);
            }

            return $order;
        });
    }
    
    public function GetTodayOrderInfoByOrderId(Request $req)
    {
        $order_id = $req->order_id;
        $today_order_info = OrderMeal::with('deliveryPartner:id,name')->where('id', $order_id)->get();

        return  $today_order_info;
    }


    public function GetTodayAllOrderInfo(Request $req)
    {
        $validated = $req->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'from_date' => ['sometimes', 'required_with:to_date', 'date_format:Y-m-d'],
            'to_date' => ['sometimes', 'required_with:from_date', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);
        $orders = OrderMeal::with('deliveryPartner:id,name');
        if (isset($validated['from_date'], $validated['to_date'])) {
            $orders->whereBetween('meal_given_date', [$validated['from_date'], $validated['to_date']]);
        } else {
            $meal_given_date = $validated['date'] ?? now('Asia/Dhaka')->addDay()->toDateString();
            $orders->where('meal_given_date', $meal_given_date);
        }

        return $orders->orderByDesc('meal_given_date')->orderByDesc('id')->get();
    }

    public function ChangeOrderedMeal(Request $req)
    {
        $actor = $req->user();
        $deliveryRules = $actor->role === 'admin'
            ? [
                'delivery_partner_id' => [
                    'required_if:parcel,1',
                    'nullable',
                    'integer',
                    Rule::exists('delivery_partners', 'id')
                        ->where('tenant_id', app(TenantContext::class)->id()),
                ],
                'delivery_charge' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            ]
            : [
                'delivery_partner_id' => ['prohibited'],
                'delivery_charge' => ['prohibited'],
            ];
        $validated = $req->validate([
            'order_id' => ['required', 'integer'],
            'token_no' => ['required', 'string', 'max:50'],
            'lunch' => ['required', 'integer', 'min:0', 'max:5'],
            'dinner' => ['required', 'integer', 'min:0', 'max:5'],
            'parcel' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'meal_given_date' => ['sometimes', 'date_format:Y-m-d'],
        ] + $deliveryRules);
        if ((int) $validated['lunch'] === 0 && (int) $validated['dinner'] === 0) {
            throw ValidationException::withMessages([
                'meal' => 'Choose at least one meal quantity.',
            ]);
        }
        $order_id = $validated['order_id'];
        $lunch = (int) $validated['lunch'];
        $dinner = (int) $validated['dinner'];
        $parcel = (bool) $validated['parcel'];
        $total_meal    =  $lunch + $dinner;
        $notes         =  $validated['notes'] ?? null;
        $meal_rates    =  MealRate::first();
        abort_unless($meal_rates, 503, 'Meal rates are not configured.');
        $lunch_rate    =  $meal_rates->lunch_rate;
        $dinner_rate   =  $meal_rates->dinner_rate;
        $lunch_amount  =  $lunch_rate * $lunch ;
        $dinner_amount =  $dinner_rate * $dinner;
        $total_amount  =  $lunch_amount + $dinner_amount;
        
        $orderQuery = OrderMeal::whereKey($order_id);
        if ($actor->role === 'user') {
            $orderQuery
                ->whereDate('meal_given_date', '>=', now('Asia/Dhaka')->addDay()->toDateString())
                ->where('user_id', $actor->getKey());
        }
        $ordered_meal = $orderQuery->firstOrFail();
        if ($ordered_meal->status === 'Completed') {
            throw ValidationException::withMessages([
                'order_id' => 'Completed meal orders cannot be edited.',
            ]);
        }
        if ($actor->role === 'user' && $ordered_meal->status !== 'Pending') {
            throw ValidationException::withMessages([
                'order_id' => 'Only pending meal orders can be edited.',
            ]);
        }
        if ($actor->role === 'user') {
            $permissions = $this->memberOrderPermissions($ordered_meal);
            if (!$permissions['order_editable']) {
                throw ValidationException::withMessages([
                    'order_id' => 'The meal order editing deadline has passed.',
                ]);
            }
            if (!$permissions['lunch_editable'] && $lunch !== (int) $ordered_meal->lunch) {
                throw ValidationException::withMessages([
                    'lunch' => 'The lunch editing deadline has passed.',
                ]);
            }
            if (!$permissions['dinner_editable'] && $dinner !== (int) $ordered_meal->dinner) {
                throw ValidationException::withMessages([
                    'dinner' => 'The dinner editing deadline has passed.',
                ]);
            }
            $parcelChanged = $parcel !== ($ordered_meal->is_parcel === 'Yes');
            $notesChanged = trim((string) $notes) !== trim((string) $ordered_meal->notes);
            if (!$permissions['details_editable'] && ($parcelChanged || $notesChanged)) {
                $errors = [];
                if ($parcelChanged) {
                    $errors['parcel'] = 'Delivery details can no longer be changed.';
                }
                if ($notesChanged) {
                    $errors['notes'] = 'Order notes can no longer be changed.';
                }
                throw ValidationException::withMessages($errors);
            }
        }
        $token_no = (string) $ordered_meal->token_no;
        $previousMealDate = $ordered_meal->meal_given_date;
        if ($actor->role === 'admin' && $parcel) {
            $partner = DeliveryPartner::findOrFail($validated['delivery_partner_id']);
            if ($partner->status !== 'active' && (int) $ordered_meal->delivery_partner_id !== (int) $partner->getKey()) {
                throw ValidationException::withMessages([
                    'delivery_partner_id' => 'Choose an active delivery partner.',
                ]);
            }
        }
        if ($actor->role === 'admin' && isset($validated['meal_given_date'])) {
            $duplicateOrder = OrderMeal::where('user_id', $ordered_meal->user_id)
                ->where('token_no', $token_no)
                ->whereDate('meal_given_date', $validated['meal_given_date'])
                ->where('id', '<>', $ordered_meal->getKey())
                ->exists();
            if ($duplicateOrder) {
                return response()->json(['message' => 'An order already exists for this member on that date.'], 409);
            }
            $ordered_meal->meal_given_date = $validated['meal_given_date'];
        }
        $ordered_meal->lunch  = $lunch;
        $ordered_meal->lunch_amount = $lunch_amount;
        $ordered_meal->dinner = $dinner;
        $ordered_meal->dinner_amount = $dinner_amount;
        $ordered_meal->total_meal = $total_meal;
        $deliveryCharge = 0;
        if ($parcel) {
            if ($actor->role === 'admin' && isset($validated['delivery_charge'])) {
                $deliveryCharge = (int) $validated['delivery_charge'];
            } elseif ($ordered_meal->is_parcel === 'Yes') {
                $deliveryCharge = (int) $ordered_meal->delivery_charge;
            } else {
                $deliveryCharge = $this->defaultDeliveryCharge();
            }
        }
        $ordered_meal->delivery_charge = $deliveryCharge;
        $ordered_meal->delivery_partner_id = $parcel
            ? ($actor->role === 'admin'
                ? ($validated['delivery_partner_id'] ?? null)
                : $ordered_meal->delivery_partner_id)
            : null;
        $ordered_meal->is_parcel = $parcel ? 'Yes' : 'No';
        $ordered_meal->total_amount = $total_amount + $deliveryCharge;
        $ordered_meal->notes = $notes;
        $result = $ordered_meal->save();
        if($result)
        {
            $this->refreshMonthlyStatement($token_no, $previousMealDate);
            if ($previousMealDate !== $ordered_meal->meal_given_date) {
                $this->refreshMonthlyStatement($token_no, $ordered_meal->meal_given_date);
            }
            $member = User::findOrFail($ordered_meal->user_id);
            $this->notifyOrderChange(
                $actor,
                $member,
                'Meal order updated',
                $actor->role === 'admin'
                    ? "Your meal order for {$ordered_meal->meal_given_date} was updated by the admin."
                    : e($actor->name)." updated a meal order for {$ordered_meal->meal_given_date}."
            );
            return $result;
        }
    }

    public function ChangeMealStatus(Request $req)
    {
        $validated = $req->validate([
            'order_id' => ['required', 'integer', 'exists:order_meals,id'],
            'meal_status' => ['required', 'in:Completed,Processing,Pending'],
        ]);

        $actor = $req->user();

        return DB::transaction(function () use ($validated, $actor) {
            $order = OrderMeal::whereKey($validated['order_id'])->lockForUpdate()->firstOrFail();
            $previousStatus = $order->status;
            $nextStatus = match ($previousStatus) {
                'Pending' => 'Processing',
                'Processing' => 'Completed',
                default => null,
            };
            if ($validated['meal_status'] !== $nextStatus) {
                throw ValidationException::withMessages([
                    'meal_status' => match ($previousStatus) {
                        'Completed' => 'Completed meal orders cannot be changed.',
                        'Pending' => 'Meal status can only move from Pending to Processing.',
                        'Processing' => 'Meal status can only move from Processing to Completed.',
                        default => 'This meal order status cannot be changed.',
                    },
                ]);
            }
            $order->status = $validated['meal_status'];
            $order->save();
            $this->refreshMonthlyStatement((string) $order->token_no, $order->meal_given_date);

            if ($previousStatus !== $order->status) {
                $member = User::findOrFail($order->user_id);
                $this->notifyOrderChange(
                    $actor,
                    $member,
                    'Meal status updated',
                    "Your meal order for {$order->meal_given_date} is now {$order->status}."
                );
            }

            return 1;
        });
    }

    public function DeleteTodayOrderedMeal(Request $req)
    {
        $actor = $req->user();
        $orderQuery = OrderMeal::whereKey($req->order_id);
        if ($actor->role === 'user') {
            $orderQuery->where('user_id', $actor->getKey());
        }
        $order = $orderQuery->firstOrFail();
        if ($order->status === 'Completed') {
            throw ValidationException::withMessages([
                'order_id' => 'Completed meal orders cannot be cancelled.',
            ]);
        }
        if ($actor->role === 'user' && $order->status !== 'Pending') {
            throw ValidationException::withMessages([
                'order_id' => 'Only pending meal orders can be cancelled.',
            ]);
        }
        if ($actor->role === 'user' && !$this->memberOrderPermissions($order)['cancel_editable']) {
            throw ValidationException::withMessages([
                'order_id' => 'The order cannot be cancelled because a meal cutoff has passed. You can still edit meals with an open deadline.',
            ]);
        }
        $token_no = (string) $order->token_no;
        $result = $order->delete();
        if($result)
        {
            $this->refreshMonthlyStatement((string) $token_no, $order->meal_given_date);
            $member = User::findOrFail($order->user_id);
            $this->notifyOrderChange(
                $actor,
                $member,
                'Meal order cancelled',
                $actor->role === 'admin'
                    ? "Your meal order for {$order->meal_given_date} was cancelled by the admin."
                    : e($actor->name)." cancelled a meal order for {$order->meal_given_date}."
            );
            return $result;
        }
       
    }
    
    public function RestoreTodayOrderedMeal(Request $req)
    {
        $actor = $req->user();
        $order_id = $req->order_id;
        $order = OrderMeal::withTrashed()->whereKey($order_id)->firstOrFail();
        if ($actor->role === 'user' && (int) $order->user_id !== (int) $actor->getKey()) {
            abort(403);
        }
        if ($order->status === 'Completed') {
            throw ValidationException::withMessages([
                'order_id' => 'Completed meal orders cannot be restored.',
            ]);
        }
        if ($actor->role === 'user' && !$this->memberOrderPermissions($order, allowDeleted: true)['cancel_editable']) {
            throw ValidationException::withMessages([
                'order_id' => 'The order cannot be restored because a meal cutoff has passed.',
            ]);
        }
        if (OrderMeal::where('user_id', $order->user_id)
            ->where('token_no', $order->token_no)
            ->whereDate('meal_given_date', $order->meal_given_date)
            ->where('id', '<>', $order->getKey())
            ->exists()) {
            return response()->json(['message' => 'An active order already exists for this member on that date.'], 409);
        }
        $token_no =  $order->token_no;
        $result   = $order->restore();
        if($result)
        {
            $this->refreshMonthlyStatement((string) $token_no, $order->meal_given_date);
            $member = User::findOrFail($order->user_id);
            $this->notifyOrderChange(
                $actor,
                $member,
                'Meal order restored',
                $actor->role === 'admin'
                    ? "Your meal order for {$order->meal_given_date} was restored by the admin."
                    : e($actor->name)." restored a meal order for {$order->meal_given_date}."
            );
            return $result;
        }
    }
}
