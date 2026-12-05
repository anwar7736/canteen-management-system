<?php

namespace App\Http\Controllers;

use App\Models\AssistantActionAudit;
use App\Models\Tenant;
use App\Models\User;
use App\Services\N8nAssistantService;
use App\Services\PlatformNoticeDeliveryService;
use App\Support\RichTextContent;
use App\Tenancy\TenantScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlatformAdminAssistantController extends Controller
{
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
                'messages' => 'The latest message must come from the platform administrator.',
            ]);
        }

        return response()->json($assistant->reply($validated['messages'], [], 'platform_admin'));
    }

    public function statusTenants(Request $request)
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        return Tenant::query()
            ->whereIn('status', ['active', 'suspended'])
            ->when(filled($validated['q'] ?? null), function ($query) use ($validated) {
                $search = trim($validated['q']);
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('slug', 'like', '%'.$search.'%');
                });
            })
            ->select(['id', 'name', 'slug', 'status'])
            ->orderBy('name')
            ->paginate(25);
    }

    public function noticeTenants(Request $request)
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $tenants = Tenant::query()
            ->where('status', 'active')
            ->when(filled($validated['q'] ?? null), function ($query) use ($validated) {
                $search = trim($validated['q']);
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('slug', 'like', '%'.$search.'%');
                });
            })
            ->select(['id', 'name', 'slug'])
            ->withCount([
                'users as active_admin_count' => fn ($query) => $query
                    ->withoutGlobalScope(TenantScope::class)
                    ->where('role', 'admin')
                    ->where('status', 'active'),
            ])
            ->orderBy('name')
            ->paginate(25);

        return response()->json($tenants);
    }

    public function createNoticeDraft(Request $request)
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['send_selected_tenant_admin_notice'])],
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:5000'],
            'all_tenants' => ['sometimes', 'boolean'],
            'tenant_ids' => ['required_unless:all_tenants,true', 'array', 'min:1', 'max:50'],
            'tenant_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('tenants', 'id')->where('status', 'active'),
            ],
        ]);
        $this->ensureNoticeBodyHasContent($validated['body']);
        $tenantIds = !empty($validated['all_tenants'])
            ? Tenant::query()
                ->where('status', 'active')
                ->whereHas('users', fn ($query) => $query
                    ->withoutGlobalScope(TenantScope::class)
                    ->where('role', 'admin')
                    ->where('status', 'active'))
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : array_values(array_unique(array_map('intval', $validated['tenant_ids'])));
        if ($tenantIds === []) {
            throw ValidationException::withMessages([
                'tenant_ids' => ['There are no active workspaces available for this notice.'],
            ]);
        }

        $tenants = Tenant::query()
            ->whereIn('id', $tenantIds)
            ->where('status', 'active')
            ->select(['id', 'name', 'slug'])
            ->withCount([
                'users as active_admin_count' => fn ($query) => $query
                    ->withoutGlobalScope(TenantScope::class)
                    ->where('role', 'admin')
                    ->where('status', 'active'),
            ])
            ->orderBy('name')
            ->get();

        if ($tenants->count() !== count($tenantIds)) {
            throw ValidationException::withMessages([
                'tenant_ids' => ['Review the selected active workspaces and try again.'],
            ]);
        }

        if ($tenants->contains(fn (Tenant $tenant) => $tenant->active_admin_count < 1)) {
            throw ValidationException::withMessages([
                'tenant_ids' => ['Every selected workspace must have an active administrator.'],
            ]);
        }

        $recipientCount = (int) $tenants->sum('active_admin_count');
        $draft = AssistantActionAudit::create([
            'id' => (string) Str::uuid(),
            'actor_id' => $request->user()->getKey(),
            'actor_role' => 'platform_admin',
            'tenant_id' => null,
            'action' => $validated['action'],
            'status' => 'pending',
            'payload' => [
                'title' => $validated['title'],
                'body' => $validated['body'],
                'tenant_ids' => $tenantIds,
            ],
            'recipient_count' => $recipientCount,
            'tenant_count' => $tenants->count(),
            'expires_at' => now()->addMinutes(15),
        ]);

        return response()->json([
            'draft_id' => $draft->getKey(),
            'action' => $draft->action,
            'title' => $validated['title'],
            'body' => $validated['body'],
            'tenant_count' => $tenants->count(),
            'recipient_count' => $recipientCount,
            'tenants' => $tenants->map(fn (Tenant $tenant) => [
                'id' => $tenant->getKey(),
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'active_admin_count' => (int) $tenant->active_admin_count,
            ]),
            'expires_at' => $draft->expires_at->toIso8601String(),
        ], 201);
    }

    public function createTenantStatusDraft(Request $request)
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['set_tenant_status'])],
            'tenant_id' => ['required', 'integer', Rule::exists('tenants', 'id')],
            'status' => ['required', Rule::in(['active', 'suspended'])],
        ]);
        $tenant = Tenant::query()->findOrFail($validated['tenant_id']);
        if ($tenant->status === $validated['status']) {
            throw ValidationException::withMessages([
                'status' => ['The tenant already has the requested status.'],
            ]);
        }

        $draft = AssistantActionAudit::create([
            'id' => (string) Str::uuid(),
            'actor_id' => $request->user()->getKey(),
            'actor_role' => 'platform_admin',
            'tenant_id' => $tenant->getKey(),
            'action' => $validated['action'],
            'status' => 'pending',
            'payload' => [
                'previous_status' => $tenant->status,
                'next_status' => $validated['status'],
            ],
            'expires_at' => now()->addMinutes(15),
        ]);

        return response()->json([
            'draft_id' => $draft->getKey(),
            'action' => $draft->action,
            'tenant' => $tenant->only(['id', 'name', 'slug']),
            'previous_status' => $tenant->status,
            'next_status' => $validated['status'],
            'expires_at' => $draft->expires_at->toIso8601String(),
        ], 201);
    }

    public function confirmTenantStatus(Request $request, string $draftId)
    {
        $result = DB::transaction(function () use ($request, $draftId) {
            $draft = AssistantActionAudit::query()
                ->whereKey($draftId)
                ->where('actor_id', $request->user()->getKey())
                ->where('actor_role', 'platform_admin')
                ->where('action', 'set_tenant_status')
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($draft->status === 'pending', 409, 'This tenant status draft has already been used.');
            if ($draft->expires_at->isPast()) {
                $draft->update(['status' => 'expired', 'payload' => []]);

                return ['expired' => true];
            }

            $tenant = Tenant::query()
                ->whereKey($draft->tenant_id)
                ->lockForUpdate()
                ->firstOrFail();
            $payload = $draft->payload;
            abort_if(
                $tenant->status !== $payload['previous_status'],
                409,
                'The tenant status changed after the preview. Create a new draft.'
            );

            $tenant->status = $payload['next_status'];
            $tenant->save();
            $draft->update([
                'status' => 'confirmed',
                'payload' => [
                    'change_sha256' => hash('sha256', json_encode([
                        'action' => $draft->action,
                        'tenant_id' => $tenant->getKey(),
                        'previous_status' => $payload['previous_status'],
                        'next_status' => $payload['next_status'],
                    ], JSON_THROW_ON_ERROR)),
                ],
                'confirmed_at' => now(),
            ]);

            return ['expired' => false, 'status' => $tenant->status];
        });

        if ($result['expired']) {
            return response()->json(['message' => 'This tenant status draft has expired.'], 410);
        }

        return response()->json([
            'message' => $result['status'] === 'suspended'
                ? 'Tenant suspended.'
                : 'Tenant reactivated.',
        ]);
    }

    public function confirmNotice(
        Request $request,
        string $draftId,
        PlatformNoticeDeliveryService $delivery
    ) {
        $result = DB::transaction(function () use ($request, $draftId, $delivery) {
            $draft = AssistantActionAudit::query()
                ->whereKey($draftId)
                ->where('actor_id', $request->user()->getKey())
                ->where('actor_role', 'platform_admin')
                ->whereNull('tenant_id')
                ->where('action', 'send_selected_tenant_admin_notice')
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($draft->status === 'pending', 409, 'This platform notice draft has already been used.');
            if ($draft->expires_at->isPast()) {
                $draft->update(['status' => 'expired', 'payload' => []]);
                return ['expired' => true];
            }

            $payload = $draft->payload;
            $deliveryResult = $delivery->send(
                $request->user(),
                $payload['tenant_ids'],
                $payload['title'],
                $payload['body']
            );
            $draft->update([
                'status' => 'confirmed',
                'payload' => [
                    'content_sha256' => hash('sha256', $payload['title']."\n".$payload['body']),
                    'tenant_ids' => $payload['tenant_ids'],
                ],
                'tenant_count' => $deliveryResult['tenant_count'],
                'recipient_count' => $deliveryResult['recipient_count'],
                'confirmed_at' => now(),
            ]);

            return ['expired' => false] + $deliveryResult;
        });

        if ($result['expired']) {
            return response()->json(['message' => 'This platform notice draft has expired.'], 410);
        }

        return response()->json([
            'message' => 'Notice sent to the selected tenant administrators.',
            'tenant_count' => $result['tenant_count'],
            'recipient_count' => $result['recipient_count'],
        ]);
    }

    private function ensureNoticeBodyHasContent(string $body): void
    {
        if (!RichTextContent::hasContent($body)) {
            throw ValidationException::withMessages([
                'body' => ['Enter your message.'],
            ]);
        }
    }
}
