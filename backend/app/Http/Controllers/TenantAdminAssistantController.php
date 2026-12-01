<?php

namespace App\Http\Controllers;

use App\Models\TenantFaq;
use App\Models\DeliveryPartner;
use App\Models\User;
use App\Services\N8nAssistantService;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TenantAdminAssistantController extends Controller
{
    public function members(Request $request)
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $members = User::query()
            ->where('tenant_id', $tenantId)
            ->where('role', 'user');
        if (($validated['status'] ?? 'all') !== 'all') {
            $members->where('status', $validated['status']);
        }
        if (!empty($validated['q'])) {
            $search = trim($validated['q']);
            $members->where(function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('token_no', 'like', "%{$search}%");
            });
        }

        return $members
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(25, ['id', 'name', 'username', 'token_no', 'email', 'phone', 'status']);
    }

    public function message(Request $request, N8nAssistantService $assistant)
    {
        $validated = $request->validate([
            'messages' => ['required', 'array', 'min:1', 'max:8'],
            'messages.*.role' => ['required', Rule::in(['user', 'assistant'])],
            'messages.*.content' => ['required', 'string', 'max:2000'],
        ]);

        $lastMessage = $validated['messages'][array_key_last($validated['messages'])];
        if ($lastMessage['role'] !== 'user') {
            throw ValidationException::withMessages([
                'messages' => 'The latest message must come from the administrator.',
            ]);
        }

        $faqEntries = TenantFaq::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(30)
            ->get(['question', 'answer'])
            ->map(fn (TenantFaq $faq) => [
                'question' => $faq->question,
                'answer' => $faq->answer,
            ])
            ->all();

        $sensitiveMemberValues = User::query()
            ->where('role', 'user')
            ->get(['name', 'username', 'token_no'])
            ->flatMap(fn (User $member) => [$member->name, $member->username, $member->token_no])
            ->all();
        $sensitiveDeliveryPartnerValues = DeliveryPartner::query()
            ->get(['name', 'phone'])
            ->flatMap(fn (DeliveryPartner $partner) => [$partner->name, $partner->phone])
            ->all();

        return response()->json($assistant->reply(
            $validated['messages'],
            $faqEntries,
            'tenant_admin',
            array_merge($sensitiveMemberValues, $sensitiveDeliveryPartnerValues)
        ));
    }
}
