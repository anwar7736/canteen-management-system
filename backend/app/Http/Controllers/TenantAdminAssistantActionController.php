<?php

namespace App\Http\Controllers;

use App\Events\UserAccessRevoked;
use App\Models\AssistantActionAudit;
use App\Models\DailyBazarCost;
use App\Models\DailyMealItem;
use App\Models\DeliveryPartner;
use App\Models\MealRate;
use App\Models\TenantDeliverySetting;
use App\Models\User;
use App\Services\NotificationDeliveryService;
use App\Services\RealtimeEventPublisher;
use App\Services\TenantAdminPlatformNoticeDeliveryService;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TenantAdminAssistantActionController extends Controller
{
    private const MEMBER_STATUS_ACTION = 'set_member_status';

    private const MEAL_SETTINGS_ACTIONS = [
        'update_meal_menu',
        'update_meal_rate',
    ];

    private const DELIVERY_ACTIONS = [
        'update_delivery_rate',
        'create_delivery_partner',
        'update_delivery_partner',
        'set_delivery_partner_status',
    ];

    private const BAZAR_COST_ACTIONS = [
        'create_bazar_cost',
        'update_bazar_cost',
        'archive_bazar_cost',
        'restore_bazar_cost',
    ];

    public function createBazarCostDraft(Request $request)
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(self::BAZAR_COST_ACTIONS)],
            'date' => ['required', 'date_format:Y-m-d'],
            'name' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999.99'],
        ]);
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $action = $validated['action'];
        $date = $validated['date'];
        if ($action === 'create_bazar_cost') {
            if ($date !== now('Asia/Dhaka')->toDateString()) {
                throw ValidationException::withMessages([
                    'date' => ['New bazar costs can only be recorded for today.'],
                ]);
            }
            $this->validateCostFields($validated);
        } elseif (!$this->isCurrentMonth($date)) {
            throw ValidationException::withMessages([
                'date' => ['Only this month’s bazar costs can be changed.'],
            ]);
        }

        $cost = DailyBazarCost::query()->where('date', $date)->first();
        if ($action === 'create_bazar_cost' && $cost !== null) {
            throw ValidationException::withMessages([
                'date' => ['A bazar cost already exists for this date. Edit or restore that entry instead.'],
            ]);
        }
        if (in_array($action, ['update_bazar_cost', 'archive_bazar_cost'], true)
            && ($cost === null || $cost->deleted_at !== null)) {
            throw ValidationException::withMessages([
                'date' => ['No active bazar cost exists for this date.'],
            ]);
        }
        if ($action === 'restore_bazar_cost' && ($cost === null || $cost->deleted_at === null)) {
            throw ValidationException::withMessages([
                'date' => ['No archived bazar cost exists for this date.'],
            ]);
        }
        if ($action === 'update_bazar_cost') {
            $this->validateCostFields($validated);
        }

        $payload = ['date' => $date];
        if ($action === 'create_bazar_cost') {
            $payload += [
                'name' => $validated['name'],
                'amount' => (float) $validated['amount'],
            ];
        } else {
            $payload['cost_id'] = $cost->getKey();
            $payload['previous_name'] = $cost->name;
            $payload['previous_amount'] = (float) $cost->amount;
            if ($action === 'update_bazar_cost') {
                $payload += [
                    'name' => $validated['name'],
                    'amount' => (float) $validated['amount'],
                ];
            }
        }

        $draft = AssistantActionAudit::create([
            'id' => (string) Str::uuid(),
            'actor_id' => $request->user()->getKey(),
            'actor_role' => 'admin',
            'tenant_id' => $tenantId,
            'action' => $action,
            'status' => 'pending',
            'payload' => $payload,
            'expires_at' => now()->addMinutes(15),
        ]);

        return response()->json([
            'draft_id' => $draft->getKey(),
            'action' => $action,
            'date' => $date,
            'name' => $payload['name'] ?? $cost?->name,
            'amount' => $payload['amount'] ?? ($cost ? (float) $cost->amount : null),
            'previous_name' => $action === 'update_bazar_cost' ? $payload['previous_name'] : null,
            'previous_amount' => $action === 'update_bazar_cost' ? $payload['previous_amount'] : null,
            'expires_at' => $draft->expires_at->toIso8601String(),
        ], 201);
    }

    public function confirmBazarCost(Request $request, string $draftId)
    {
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $result = DB::transaction(function () use ($request, $draftId, $tenantId) {
            $draft = AssistantActionAudit::query()
                ->whereKey($draftId)
                ->where('actor_id', $request->user()->getKey())
                ->where('actor_role', 'admin')
                ->where('tenant_id', $tenantId)
                ->whereIn('action', self::BAZAR_COST_ACTIONS)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($draft->status === 'pending', 409, 'This bazar cost draft has already been used.');
            if ($draft->expires_at->isPast()) {
                $draft->update(['status' => 'expired', 'payload' => []]);

                return ['expired' => true];
            }

            $payload = $draft->payload;
            if ($draft->action === 'create_bazar_cost') {
                abort_if(
                    $payload['date'] !== now('Asia/Dhaka')->toDateString(),
                    409,
                    'This bazar cost draft is no longer for today. Create a new draft.'
                );
                DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
                $existing = DailyBazarCost::query()->where('date', $payload['date'])->first();
                abort_if($existing !== null, 409, 'A bazar cost now exists for this date. Create a new draft to edit it.');

                $date = Carbon::createFromFormat('Y-m-d', $payload['date'], 'Asia/Dhaka');
                DailyBazarCost::create([
                    'date' => $payload['date'],
                    'year' => (int) $date->format('Y'),
                    'month' => $date->format('F'),
                    'name' => $payload['name'],
                    'amount' => $payload['amount'],
                ]);
            } else {
                abort_unless(
                    $this->isCurrentMonth($payload['date']),
                    409,
                    'This bazar cost is no longer editable. Create a new draft.'
                );
                $cost = DailyBazarCost::query()
                    ->where('date', $payload['date'])
                    ->lockForUpdate()
                    ->firstOrFail();
                $shouldBeArchived = $draft->action === 'restore_bazar_cost';
                abort_if(($cost->deleted_at !== null) !== $shouldBeArchived, 409, 'This bazar cost changed after the preview. Create a new draft.');
                abort_if(
                    $cost->name !== $payload['previous_name']
                        || (float) $cost->amount !== (float) $payload['previous_amount'],
                    409,
                    'This bazar cost changed after the preview. Create a new draft.'
                );

                if ($draft->action === 'update_bazar_cost') {
                    $cost->update([
                        'name' => $payload['name'],
                        'amount' => $payload['amount'],
                    ]);
                } elseif ($draft->action === 'archive_bazar_cost') {
                    $cost->deleted_at = now();
                    $cost->save();
                } else {
                    $cost->deleted_at = null;
                    $cost->save();
                }
            }

            $draft->update([
                'status' => 'confirmed',
                'payload' => [
                    'change_sha256' => hash('sha256', json_encode([
                        'action' => $draft->action,
                        'date' => $payload['date'],
                        'name' => $payload['name'] ?? $payload['previous_name'] ?? null,
                        'amount' => $payload['amount'] ?? $payload['previous_amount'] ?? null,
                    ], JSON_THROW_ON_ERROR)),
                ],
                'confirmed_at' => now(),
            ]);

            return ['expired' => false, 'action' => $draft->action];
        });

        if ($result['expired']) {
            return response()->json(['message' => 'This bazar cost draft has expired.'], 410);
        }

        return response()->json([
            'message' => match ($result['action']) {
                'create_bazar_cost' => 'Bazar cost recorded.',
                'update_bazar_cost' => 'Bazar cost updated.',
                'archive_bazar_cost' => 'Bazar cost archived and can be restored.',
                'restore_bazar_cost' => 'Bazar cost restored.',
            },
        ]);
    }

    public function createMemberStatusDraft(Request $request)
    {
        $validated = $request->validate([
            'member_id' => ['required', 'integer'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $member = User::query()
            ->where('tenant_id', $tenantId)
            ->where('role', 'user')
            ->findOrFail($validated['member_id']);
        if ($member->status === $validated['status']) {
            throw ValidationException::withMessages([
                'status' => ['The member already has the requested status.'],
            ]);
        }

        $draft = AssistantActionAudit::create([
            'id' => (string) Str::uuid(),
            'actor_id' => $request->user()->getKey(),
            'actor_role' => 'admin',
            'tenant_id' => $tenantId,
            'action' => self::MEMBER_STATUS_ACTION,
            'status' => 'pending',
            'payload' => [
                'member_id' => $member->getKey(),
                'previous_status' => $member->status,
                'status' => $validated['status'],
            ],
            'expires_at' => now()->addMinutes(15),
        ]);

        return response()->json([
            'draft_id' => $draft->getKey(),
            'member_id' => $member->getKey(),
            'name' => $member->name,
            'username' => $member->username,
            'token_no' => $member->token_no,
            'previous_status' => $member->status,
            'status' => $validated['status'],
            'expires_at' => $draft->expires_at->toIso8601String(),
        ], 201);
    }

    public function confirmMemberStatus(Request $request, string $draftId)
    {
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $result = DB::transaction(function () use ($request, $draftId, $tenantId) {
            $draft = AssistantActionAudit::query()
                ->whereKey($draftId)
                ->where('actor_id', $request->user()->getKey())
                ->where('actor_role', 'admin')
                ->where('tenant_id', $tenantId)
                ->where('action', self::MEMBER_STATUS_ACTION)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($draft->status === 'pending', 409, 'This member status draft has already been used.');
            if ($draft->expires_at->isPast()) {
                $draft->update(['status' => 'expired', 'payload' => []]);

                return ['expired' => true];
            }

            $payload = $draft->payload;
            $member = User::query()
                ->where('tenant_id', $tenantId)
                ->where('role', 'user')
                ->whereKey($payload['member_id'])
                ->lockForUpdate()
                ->firstOrFail();
            abort_if(
                $member->status !== $payload['previous_status'],
                409,
                'This member status changed after the preview. Create a new draft.'
            );

            $member->status = $payload['status'];
            $member->save();
            if ($payload['status'] === 'inactive') {
                $member->tokens()->delete();
            }

            $draft->update([
                'status' => 'confirmed',
                'payload' => [
                    'change_sha256' => hash('sha256', json_encode([
                        'member_id' => $payload['member_id'],
                        'previous_status' => $payload['previous_status'],
                        'status' => $payload['status'],
                    ], JSON_THROW_ON_ERROR)),
                ],
                'confirmed_at' => now(),
            ]);

            return [
                'expired' => false,
                'status' => $payload['status'],
                'member_id' => (int) $member->getKey(),
            ];
        });

        if ($result['expired']) {
            return response()->json(['message' => 'This member status draft has expired.'], 410);
        }

        if ($result['status'] === 'inactive') {
            app(RealtimeEventPublisher::class)->publish(
                new UserAccessRevoked($result['member_id'], 'suspended')
            );
        }

        return response()->json([
            'message' => 'Member status updated to '.$result['status'].'.',
            'status' => $result['status'],
        ]);
    }

    public function createMealSettingsDraft(Request $request)
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(self::MEAL_SETTINGS_ACTIONS)],
        ]);
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        if ($validated['action'] === 'update_meal_menu') {
            $menuInput = $request->validate([
                'day' => ['required', 'string', 'max:50'],
                'lunch_item' => ['required', 'string', 'max:255'],
                'dinner_item' => ['required', 'string', 'max:255'],
            ]);
            $requestedDay = mb_strtolower(trim($menuInput['day']));
            $menu = DailyMealItem::query()->get()->first(
                fn (DailyMealItem $item) => mb_strtolower(trim($item->day)) === $requestedDay
            );
            if ($menu === null) {
                throw ValidationException::withMessages([
                    'day' => ['No meal menu exists for that day in this workspace.'],
                ]);
            }

            $previous = [
                'lunch_item' => $menu->lunch_item,
                'dinner_item' => $menu->dinner_item,
            ];
            $next = [
                'lunch_item' => trim($menuInput['lunch_item']),
                'dinner_item' => trim($menuInput['dinner_item']),
            ];
            if ($previous === $next) {
                throw ValidationException::withMessages([
                    'action' => ['The requested meal menu is already set.'],
                ]);
            }
            $payload = [
                'record_id' => $menu->getKey(),
                'day' => $menu->day,
                'previous' => $previous,
                'next' => $next,
            ];
        } else {
            $rateInput = Validator::make($request->all(), [
                'lunch_rate' => ['sometimes', 'required', 'integer', 'min:0', 'max:999999'],
                'dinner_rate' => ['sometimes', 'required', 'integer', 'min:0', 'max:999999'],
                'lunch_expiry_time' => ['sometimes', 'required', 'date_format:H:i'],
                'dinner_expiry_time' => ['sometimes', 'required', 'date_format:H:i'],
            ])->validate();
            $changes = array_intersect_key($rateInput, array_flip([
                'lunch_rate',
                'dinner_rate',
                'lunch_expiry_time',
                'dinner_expiry_time',
            ]));
            if ($changes === []) {
                throw ValidationException::withMessages([
                    'action' => ['Provide at least one meal rate or ordering deadline to update.'],
                ]);
            }

            $rate = MealRate::query()->orderBy('id')->first();
            if ($rate === null) {
                throw ValidationException::withMessages([
                    'action' => ['Meal rate settings are not configured for this workspace.'],
                ]);
            }
            $previous = $this->mealRateSnapshot($rate);
            $next = $previous;
            foreach ($changes as $field => $value) {
                $next[$field] = $value;
            }
            if (array_key_exists('lunch_rate', $changes)) {
                $next['lunch_rate_bangla'] = $this->toBanglaDigits((string) $next['lunch_rate']);
            }
            if (array_key_exists('dinner_rate', $changes)) {
                $next['dinner_rate_bangla'] = $this->toBanglaDigits((string) $next['dinner_rate']);
            }
            $next['total_rate'] = (int) $next['lunch_rate'] + (int) $next['dinner_rate'];
            if ($previous === $next) {
                throw ValidationException::withMessages([
                    'action' => ['The requested meal rate settings are already set.'],
                ]);
            }
            $payload = [
                'record_id' => $rate->getKey(),
                'previous' => $previous,
                'next' => $next,
            ];
        }

        $draft = AssistantActionAudit::create([
            'id' => (string) Str::uuid(),
            'actor_id' => $request->user()->getKey(),
            'actor_role' => 'admin',
            'tenant_id' => $tenantId,
            'action' => $validated['action'],
            'status' => 'pending',
            'payload' => $payload,
            'expires_at' => now()->addMinutes(15),
        ]);

        return response()->json([
            'draft_id' => $draft->getKey(),
            'action' => $draft->action,
            'day' => $payload['day'] ?? null,
            'previous' => $payload['previous'],
            'next' => $payload['next'],
            'expires_at' => $draft->expires_at->toIso8601String(),
        ], 201);
    }

    public function confirmMealSettings(Request $request, string $draftId)
    {
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $result = DB::transaction(function () use ($request, $draftId, $tenantId) {
            $draft = AssistantActionAudit::query()
                ->whereKey($draftId)
                ->where('actor_id', $request->user()->getKey())
                ->where('actor_role', 'admin')
                ->where('tenant_id', $tenantId)
                ->whereIn('action', self::MEAL_SETTINGS_ACTIONS)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($draft->status === 'pending', 409, 'This meal settings draft has already been used.');
            if ($draft->expires_at->isPast()) {
                $draft->update(['status' => 'expired', 'payload' => []]);

                return ['expired' => true];
            }

            $payload = $draft->payload;
            if ($draft->action === 'update_meal_menu') {
                $menu = DailyMealItem::query()
                    ->whereKey($payload['record_id'])
                    ->lockForUpdate()
                    ->firstOrFail();
                abort_if(
                    $menu->day !== $payload['day']
                        || $menu->lunch_item !== $payload['previous']['lunch_item']
                        || $menu->dinner_item !== $payload['previous']['dinner_item'],
                    409,
                    'This meal menu changed after the preview. Create a new draft.'
                );
                $menu->lunch_item = $payload['next']['lunch_item'];
                $menu->dinner_item = $payload['next']['dinner_item'];
                $menu->save();
            } else {
                $rate = MealRate::query()
                    ->whereKey($payload['record_id'])
                    ->lockForUpdate()
                    ->firstOrFail();
                abort_if(
                    $this->mealRateSnapshot($rate) !== $payload['previous'],
                    409,
                    'Meal rate settings changed after the preview. Create a new draft.'
                );
                $rate->fill($payload['next']);
                $rate->save();
            }

            $draft->update([
                'status' => 'confirmed',
                'payload' => [
                    'change_sha256' => hash('sha256', json_encode([
                        'action' => $draft->action,
                        'previous' => $payload['previous'],
                        'next' => $payload['next'],
                    ], JSON_THROW_ON_ERROR)),
                ],
                'confirmed_at' => now(),
            ]);

            return ['expired' => false, 'action' => $draft->action];
        });

        if ($result['expired']) {
            return response()->json(['message' => 'This meal settings draft has expired.'], 410);
        }

        return response()->json([
            'message' => $result['action'] === 'update_meal_menu'
                ? 'Meal menu updated.'
                : 'Meal rate settings updated.',
        ]);
    }

    public function createDeliveryManagementDraft(Request $request)
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(self::DELIVERY_ACTIONS)],
        ]);
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $action = $validated['action'];
        if ($action === 'update_delivery_rate') {
            $input = $request->validate([
                'default_charge' => ['required', 'integer', 'min:0', 'max:1000000'],
            ]);
            $settings = TenantDeliverySetting::query()->firstOrCreate([], ['default_charge' => 10]);
            $previous = ['default_charge' => (int) $settings->default_charge];
            $next = ['default_charge' => (int) $input['default_charge']];
            if ($previous === $next) {
                throw ValidationException::withMessages([
                    'default_charge' => ['The delivery rate is already set to this amount.'],
                ]);
            }
            $payload = [
                'record_id' => $settings->getKey(),
                'previous' => $previous,
                'next' => $next,
            ];
        } elseif ($action === 'create_delivery_partner') {
            $input = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'phone' => ['required', 'string', 'max:32'],
            ]);
            $payload = [
                'previous' => null,
                'next' => [
                    'name' => trim($input['name']),
                    'phone' => trim($input['phone']),
                    'status' => 'active',
                ],
            ];
        } else {
            $input = $action === 'set_delivery_partner_status'
                ? $request->validate([
                    'partner_id' => ['required', 'integer'],
                    'status' => ['required', Rule::in(['active', 'inactive'])],
                ])
                : $request->validate([
                    'partner_id' => ['required', 'integer'],
                    'name' => ['required', 'string', 'max:255'],
                    'phone' => ['required', 'string', 'max:32'],
                    'status' => ['required', Rule::in(['active', 'inactive'])],
                ]);
            $partner = DeliveryPartner::query()->findOrFail($input['partner_id']);
            $previous = [
                'name' => $partner->name,
                'phone' => $partner->phone,
                'status' => $partner->status,
            ];
            if ($action === 'set_delivery_partner_status') {
                $next = $previous;
                $next['status'] = $input['status'];
            } else {
                $next = [
                    'name' => trim($input['name']),
                    'phone' => trim($input['phone']),
                    'status' => $input['status'],
                ];
            }
            if ($previous === $next) {
                throw ValidationException::withMessages([
                    'action' => ['The requested delivery partner settings are already set.'],
                ]);
            }
            $payload = [
                'record_id' => $partner->getKey(),
                'previous' => $previous,
                'next' => $next,
            ];
        }

        $draft = AssistantActionAudit::create([
            'id' => (string) Str::uuid(),
            'actor_id' => $request->user()->getKey(),
            'actor_role' => 'admin',
            'tenant_id' => $tenantId,
            'action' => $action,
            'status' => 'pending',
            'payload' => $payload,
            'expires_at' => now()->addMinutes(15),
        ]);

        return response()->json([
            'draft_id' => $draft->getKey(),
            'action' => $draft->action,
            'previous' => $payload['previous'],
            'next' => $payload['next'],
            'expires_at' => $draft->expires_at->toIso8601String(),
        ], 201);
    }

    public function confirmDeliveryManagement(Request $request, string $draftId)
    {
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $result = DB::transaction(function () use ($request, $draftId, $tenantId) {
            $draft = AssistantActionAudit::query()
                ->whereKey($draftId)
                ->where('actor_id', $request->user()->getKey())
                ->where('actor_role', 'admin')
                ->where('tenant_id', $tenantId)
                ->whereIn('action', self::DELIVERY_ACTIONS)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($draft->status === 'pending', 409, 'This delivery settings draft has already been used.');
            if ($draft->expires_at->isPast()) {
                $draft->update(['status' => 'expired', 'payload' => []]);

                return ['expired' => true];
            }

            $payload = $draft->payload;
            if ($draft->action === 'update_delivery_rate') {
                $settings = TenantDeliverySetting::query()
                    ->whereKey($payload['record_id'])
                    ->lockForUpdate()
                    ->firstOrFail();
                abort_if(
                    (int) $settings->default_charge !== $payload['previous']['default_charge'],
                    409,
                    'The delivery rate changed after the preview. Create a new draft.'
                );
                $settings->default_charge = $payload['next']['default_charge'];
                $settings->save();
            } elseif ($draft->action === 'create_delivery_partner') {
                DeliveryPartner::create($payload['next']);
            } else {
                $partner = DeliveryPartner::query()
                    ->whereKey($payload['record_id'])
                    ->lockForUpdate()
                    ->firstOrFail();
                $current = [
                    'name' => $partner->name,
                    'phone' => $partner->phone,
                    'status' => $partner->status,
                ];
                abort_if(
                    $current !== $payload['previous'],
                    409,
                    'The delivery partner changed after the preview. Create a new draft.'
                );
                $partner->update($payload['next']);
            }

            $draft->update([
                'status' => 'confirmed',
                'payload' => [
                    'change_sha256' => hash('sha256', json_encode([
                        'action' => $draft->action,
                        'previous' => $payload['previous'],
                        'next' => $payload['next'],
                    ], JSON_THROW_ON_ERROR)),
                ],
                'confirmed_at' => now(),
            ]);

            return ['expired' => false, 'action' => $draft->action];
        });

        if ($result['expired']) {
            return response()->json(['message' => 'This delivery settings draft has expired.'], 410);
        }

        return response()->json([
            'message' => match ($result['action']) {
                'update_delivery_rate' => 'Default delivery charge updated.',
                'create_delivery_partner' => 'Delivery partner added.',
                'set_delivery_partner_status' => 'Delivery partner status updated.',
                default => 'Delivery partner updated.',
            },
        ]);
    }

    public function createAnnouncementDraft(Request $request)
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['send_all_members_announcement'])],
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:5000'],
        ]);
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $recipientCount = User::query()
            ->where('tenant_id', $tenantId)
            ->where('role', 'user')
            ->where('status', 'active')
            ->count();
        if ($recipientCount === 0) {
            throw ValidationException::withMessages([
                'action' => ['There are no active members to receive this announcement.'],
            ]);
        }

        $draft = AssistantActionAudit::create([
            'id' => (string) Str::uuid(),
            'actor_id' => $request->user()->getKey(),
            'actor_role' => 'admin',
            'tenant_id' => $tenantId,
            'action' => $validated['action'],
            'status' => 'pending',
            'payload' => [
                'title' => $validated['title'],
                'body' => $validated['body'],
            ],
            'recipient_count' => $recipientCount,
            'expires_at' => now()->addMinutes(15),
        ]);

        return response()->json([
            'draft_id' => $draft->getKey(),
            'action' => $draft->action,
            'title' => $validated['title'],
            'body' => $validated['body'],
            'recipient_count' => $recipientCount,
            'expires_at' => $draft->expires_at->toIso8601String(),
        ], 201);
    }

    public function createPlatformNoticeDraft(Request $request)
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['send_platform_admin_notice'])],
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:5000'],
        ]);
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $recipientCount = User::withoutGlobalScope(TenantScope::class)
            ->whereNull('tenant_id')
            ->where('role', 'platform_admin')
            ->where('status', 'active')
            ->count();
        if ($recipientCount === 0) {
            throw ValidationException::withMessages([
                'action' => ['There are no active platform administrators to receive this notice.'],
            ]);
        }

        $draft = AssistantActionAudit::create([
            'id' => (string) Str::uuid(),
            'actor_id' => $request->user()->getKey(),
            'actor_role' => 'admin',
            'tenant_id' => $tenantId,
            'action' => 'send_platform_admin_notice',
            'status' => 'pending',
            'payload' => [
                'title' => $validated['title'],
                'body' => $validated['body'],
            ],
            'recipient_count' => $recipientCount,
            'expires_at' => now()->addMinutes(15),
        ]);

        return response()->json([
            'draft_id' => $draft->getKey(),
            'action' => $draft->action,
            'title' => $validated['title'],
            'body' => $validated['body'],
            'recipient_count' => $recipientCount,
            'expires_at' => $draft->expires_at->toIso8601String(),
        ], 201);
    }

    public function confirmPlatformNotice(
        Request $request,
        string $draftId,
        TenantAdminPlatformNoticeDeliveryService $delivery
    ) {
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $result = DB::transaction(function () use ($request, $draftId, $delivery, $tenantId) {
            $draft = AssistantActionAudit::query()
                ->whereKey($draftId)
                ->where('actor_id', $request->user()->getKey())
                ->where('actor_role', 'admin')
                ->where('tenant_id', $tenantId)
                ->where('action', 'send_platform_admin_notice')
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($draft->status === 'pending', 409, 'This platform notice draft has already been used.');
            if ($draft->expires_at->isPast()) {
                $draft->update(['status' => 'expired', 'payload' => []]);
                return ['expired' => true];
            }

            $payload = $draft->payload;
            $recipientCount = $delivery->send(
                $request->user(),
                $payload['title'],
                $payload['body']
            );
            $draft->update([
                'status' => 'confirmed',
                'payload' => [
                    'content_sha256' => hash('sha256', $payload['title']."\n".$payload['body']),
                    'recipient_scope' => 'active_platform_admins',
                ],
                'recipient_count' => $recipientCount,
                'confirmed_at' => now(),
            ]);

            return ['expired' => false, 'recipient_count' => $recipientCount];
        });

        if ($result['expired']) {
            return response()->json(['message' => 'This platform notice draft has expired.'], 410);
        }

        return response()->json([
            'message' => 'Notice sent to active platform administrators.',
            'recipient_count' => $result['recipient_count'],
        ]);
    }

    public function confirmAnnouncement(
        Request $request,
        string $draftId,
        NotificationDeliveryService $delivery
    ) {
        $tenantId = app(TenantContext::class)->id();
        abort_if($tenantId === null, 403, 'A tenant workspace is required.');

        $result = DB::transaction(function () use ($request, $draftId, $delivery, $tenantId) {
            $draft = AssistantActionAudit::query()
                ->whereKey($draftId)
                ->where('actor_id', $request->user()->getKey())
                ->where('actor_role', 'admin')
                ->where('tenant_id', $tenantId)
                ->where('action', 'send_all_members_announcement')
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($draft->status === 'pending', 409, 'This announcement draft has already been used.');
            if ($draft->expires_at->isPast()) {
                $draft->update(['status' => 'expired', 'payload' => []]);
                return ['expired' => true];
            }

            $payload = $draft->payload;
            $recipientCount = User::query()
                ->where('tenant_id', $tenantId)
                ->where('role', 'user')
                ->where('status', 'active')
                ->count();
            if ($recipientCount === 0) {
                throw ValidationException::withMessages([
                    'action' => ['There are no active members to receive this announcement.'],
                ]);
            }

            $notificationId = $delivery->send(
                $request->user(),
                User::query()
                    ->where('tenant_id', $tenantId)
                    ->where('role', 'user')
                    ->where('status', 'active')
                    ->orderBy('id')
                    ->cursor(),
                $payload['title'],
                $payload['body'],
                '/admin_notification'
            );
            if ($notificationId === null) {
                throw ValidationException::withMessages([
                    'action' => ['The announcement could not be delivered to an active member.'],
                ]);
            }

            $draft->update([
                'status' => 'confirmed',
                'payload' => [
                    'content_sha256' => hash('sha256', $payload['title']."\n".$payload['body']),
                    'recipient_scope' => 'active_members',
                ],
                'recipient_count' => $recipientCount,
                'confirmed_at' => now(),
            ]);

            return [
                'expired' => false,
                'notification_id' => $notificationId,
                'recipient_count' => $recipientCount,
            ];
        });

        if ($result['expired']) {
            return response()->json(['message' => 'This announcement draft has expired.'], 410);
        }

        return response()->json([
            'message' => 'Announcement sent to active members.',
            'recipient_count' => $result['recipient_count'],
        ]);
    }

    private function validateCostFields(array $validated): void
    {
        Validator::make($validated, [
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999.99'],
        ])->validate();
    }

    private function isCurrentMonth(string $date): bool
    {
        return Carbon::createFromFormat('Y-m-d', $date, 'Asia/Dhaka')
            ->isSameMonth(now('Asia/Dhaka'));
    }

    private function mealRateSnapshot(MealRate $rate): array
    {
        return [
            'lunch_rate' => (int) $rate->lunch_rate,
            'lunch_rate_bangla' => $rate->lunch_rate_bangla,
            'dinner_rate' => (int) $rate->dinner_rate,
            'dinner_rate_bangla' => $rate->dinner_rate_bangla,
            'total_rate' => (int) $rate->total_rate,
            'lunch_expiry_time' => $rate->lunch_expiry_time,
            'dinner_expiry_time' => $rate->dinner_expiry_time,
        ];
    }

    private function toBanglaDigits(string $value): string
    {
        return strtr($value, [
            '0' => '০',
            '1' => '১',
            '2' => '২',
            '3' => '৩',
            '4' => '৪',
            '5' => '৫',
            '6' => '৬',
            '7' => '৭',
            '8' => '৮',
            '9' => '৯',
        ]);
    }
}
