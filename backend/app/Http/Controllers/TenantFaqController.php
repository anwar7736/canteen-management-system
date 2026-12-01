<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\TenantFaq;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TenantFaqController extends Controller
{
    private const MAX_ACTIVE_FAQS = 30;

    public function index()
    {
        return TenantFaq::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public function store(Request $request)
    {
        $validated = $this->validatedFaq($request);
        $validated['is_active'] = $validated['is_active'] ?? true;
        $validated['sort_order'] = $validated['sort_order'] ?? 0;

        return DB::transaction(function () use ($validated) {
            $this->lockTenant();
            $this->ensurePublicationCapacity($validated['is_active']);

            return response()->json(TenantFaq::create($validated), 201);
        });
    }

    public function update(Request $request, int $faqId)
    {
        $validated = $this->validatedFaq($request, $faqId);

        return DB::transaction(function () use ($validated, $faqId) {
            $this->lockTenant();
            $faq = TenantFaq::query()->whereKey($faqId)->lockForUpdate()->firstOrFail();
            $willBeActive = $validated['is_active'] ?? $faq->is_active;

            if ($willBeActive && !$faq->is_active) {
                $this->ensurePublicationCapacity(true);
            }

            $faq->fill($validated);
            $faq->save();

            return response()->json($faq->refresh());
        });
    }

    public function destroy(int $faqId)
    {
        DB::transaction(function () use ($faqId) {
            $this->lockTenant();
            TenantFaq::query()->whereKey($faqId)->lockForUpdate()->firstOrFail()->delete();
        });

        return response()->noContent();
    }

    private function validatedFaq(Request $request, ?int $faqId = null): array
    {
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $questionRule = Rule::unique('tenant_faqs', 'question')
            ->where('tenant_id', $tenantId);
        if ($faqId !== null) {
            $questionRule->ignore($faqId);
        }

        return $request->validate([
            'question' => [
                'required',
                'string',
                'max:255',
                $questionRule,
            ],
            'answer' => ['required', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ]);
    }

    private function lockTenant(): void
    {
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
    }

    private function ensurePublicationCapacity(bool $publishing): void
    {
        if (!$publishing || TenantFaq::query()->where('is_active', true)->count() < self::MAX_ACTIVE_FAQS) {
            return;
        }

        throw ValidationException::withMessages([
            'is_active' => ['A canteen can publish up to 30 FAQs. Deactivate one before publishing another.'],
        ]);
    }
}
