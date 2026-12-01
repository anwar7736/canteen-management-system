<?php

namespace App\Http\Controllers;

use App\Models\DeliveryPartner;
use App\Models\TenantDeliverySetting;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeliveryManagementController extends Controller
{
    private function settings(): TenantDeliverySetting
    {
        return TenantDeliverySetting::firstOrCreate([], ['default_charge' => 10]);
    }

    public function config()
    {
        return response()->json([
            'default_charge' => $this->settings()->default_charge,
        ]);
    }

    public function management()
    {
        return response()->json([
            'default_charge' => $this->settings()->default_charge,
            'partners' => DeliveryPartner::orderBy('name')->get(),
        ]);
    }

    public function updateSettings(Request $request)
    {
        $validated = $request->validate([
            'default_charge' => ['required', 'integer', 'min:0', 'max:1000000'],
        ]);

        $settings = $this->settings();
        $settings->default_charge = $validated['default_charge'];
        $settings->save();

        return response()->json(['default_charge' => $settings->default_charge]);
    }

    public function storePartner(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:32'],
        ]);

        $partner = DeliveryPartner::create($validated);

        return response()->json($partner->refresh(), 201);
    }

    public function updatePartner(Request $request, DeliveryPartner $partner)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:32'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        $partner->update($validated);

        return response()->json($partner->refresh());
    }
}
