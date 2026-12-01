<?php

namespace App\Http\Controllers;

use App\Models\DailyMealItem;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DailyMealItemController extends Controller
{
    public function index()
    {
        return DailyMealItem::query()->orderBy('id')->get();
    }

    public function store(Request $request)
    {
        $menu = new DailyMealItem();
        $validated = $this->validatedMenu($request);
        $menu->day = $validated['day'];
        $menu->lunch_item = $validated['lunch_item'];
        $menu->dinner_item = $validated['dinner_item'];
        $menu->save();

        return response()->json($menu, 201);
    }

    public function update(Request $request, DailyMealItem $mealMenu)
    {
        $validated = $this->validatedMenu($request, (int) $mealMenu->getKey());
        $mealMenu->day = $validated['day'];
        $mealMenu->lunch_item = $validated['lunch_item'];
        $mealMenu->dinner_item = $validated['dinner_item'];
        $mealMenu->save();

        return response()->json($mealMenu);
    }

    public function destroy(DailyMealItem $mealMenu)
    {
        $mealMenu->delete();

        return response()->noContent();
    }

    public function GetDayWiseMealItem()
    {
        $data = DailyMealItem::all();
        return $data;
    }
    
    public function DayWiseMealItemById($id)
    {
        $data = DailyMealItem::where('id', $id)->get();
        return $data;
    }
    
    public function EditDayWiseMealItem(Request $req)
    {
        $item_id     = $req->item_id;
        $lunch_item  = $req->lunch_item;
        $dinner_item = $req->dinner_item;
        
        $item = DailyMealItem::find($item_id);
        $item->lunch_item  = $lunch_item;
        $item->dinner_item = $dinner_item;
        $result = $item->save();
        return $result;

    }

    private function validatedMenu(Request $request, ?int $ignoreId = null): array
    {
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $dayRule = Rule::unique('daily_meal_items', 'day')->where('tenant_id', $tenantId);
        if ($ignoreId !== null) {
            $dayRule->ignore($ignoreId);
        }

        $validated = $request->validate([
            'day' => ['required', 'string', 'max:50', $dayRule],
            'lunch_item' => ['required', 'string', 'max:255'],
            'dinner_item' => ['required', 'string', 'max:255'],
        ]);
        $day = trim($validated['day']);

        $duplicateDay = DailyMealItem::query()
            ->whereRaw('LOWER(day) = ?', [mb_strtolower($day)])
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists();
        if ($duplicateDay) {
            throw ValidationException::withMessages([
                'day' => ['A meal menu already exists for this day.'],
            ]);
        }

        return [
            'day' => $day,
            'lunch_item' => trim($validated['lunch_item']),
            'dinner_item' => trim($validated['dinner_item']),
        ];
    }
}
