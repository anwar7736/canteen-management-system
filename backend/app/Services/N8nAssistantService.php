<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class N8nAssistantService
{
    public function reply(
        array $messages,
        array $faqEntries = [],
        string $panel = 'member',
        array $sensitiveValues = []
    ): array
    {
        $configuration = app(N8nAssistantConfiguration::class)->get();
        abort_unless(
            in_array($panel, ['member', 'tenant_admin', 'platform_admin'], true),
            422,
            'The assistant panel is not supported.'
        );

        $webhookUrl = $configuration['webhook_url'] ?? null;
        $webhookToken = $configuration['webhook_token'] ?? null;

        if (!is_string($webhookUrl) || $webhookUrl === '') {
            abort(503, 'The assistant is not configured yet.');
        }

        if (!$this->isSecureWebhookUrl($webhookUrl)) {
            Log::warning('n8n assistant webhook URL is not allowed.');

            abort(503, 'The assistant webhook must use HTTPS.');
        }

        $now = now('Asia/Dhaka');
        $context = [
            'panel' => $panel,
            'today' => $now->toDateString(),
            'timezone' => 'Asia/Dhaka',
            'capabilities' => match ($panel) {
                'member' => ['faq', 'meal_order_draft', 'member_report'],
                'tenant_admin' => [
                    'faq',
                    'tenant_report',
                    'bazar_cost_report',
                    'send_all_members_announcement',
                    'send_platform_admin_notice',
                    'manage_bazar_costs',
                    'list_members',
                    'set_member_status',
                    'update_meal_menu',
                    'update_meal_rate',
                    'update_delivery_rate',
                    'list_delivery_partners',
                    'create_delivery_partner',
                    'update_delivery_partner',
                    'set_delivery_partner_status',
                ],
                'platform_admin' => ['send_selected_tenant_admin_notice', 'set_tenant_status'],
            },
            'verified_faq_facts' => $panel === 'member' ? [
                'Member meal orders can be placed for tomorrow or a later date.',
                'Lunch and dinner quantities must each be between 0 and 5, with at least one meal selected.',
            ] : [],
            'faq_entries' => $faqEntries,
        ];
        if ($panel === 'member') {
            $context['order_rules'] = [
                'earliest_meal_date' => $now->copy()->addDay()->toDateString(),
                'max_quantity_per_meal' => 5,
                'parcel_supported' => true,
            ];
        }

        $payload = [
            'messages' => array_map(fn (array $message) => [
                'role' => $message['role'],
                'content' => $this->redactSensitiveText(
                    $message['content'],
                    $sensitiveValues,
                    $panel === 'tenant_admin'
                ),
            ], $messages),
            'context' => $context,
        ];

        try {
            $request = Http::acceptJson()
                ->withOptions(['allow_redirects' => false])
                ->timeout(20);
            if (is_string($webhookToken) && $webhookToken !== '') {
                $request = $request->withToken($webhookToken);
            }
            $response = $request->post($webhookUrl, $payload);
        } catch (ConnectionException $exception) {
            Log::warning('n8n assistant webhook is unavailable.', [
                'exception_class' => get_class($exception),
            ]);

            abort(502, 'The assistant service is temporarily unavailable.');
        }

        if (!$response->successful()) {
            Log::warning('n8n assistant webhook returned an unsuccessful status.', [
                'status' => $response->status(),
            ]);

            abort(502, 'The assistant service could not process this request.');
        }

        $result = $response->json();
        if (!is_array($result) || array_is_list($result)) {
            Log::warning('n8n assistant webhook returned an invalid response shape.');

            abort(502, 'The assistant service returned an invalid response.');
        }

        return $this->validateResponse($result, $panel);
    }

    private function validateResponse(array $result, string $panel): array
    {
        $allowedTypes = match ($panel) {
            'member' => ['faq', 'clarification', 'meal_order_draft', 'report_draft'],
            'tenant_admin' => ['faq', 'clarification', 'report_draft', 'action_draft'],
            'platform_admin' => ['clarification', 'action_draft'],
        };
        $validator = Validator::make($result, [
            'type' => ['required', Rule::in($allowedTypes)],
            'message' => ['required', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            Log::warning('n8n assistant webhook returned an invalid response.');

            abort(502, 'The assistant service returned an invalid response.');
        }

        $validated = $validator->validated();
        $orderDraft = null;
        $reportDraft = null;
        $actionDraft = null;

        if ($validated['type'] === 'meal_order_draft') {
            $orderDraft = $result['order_draft'] ?? null;
            if (!is_array($orderDraft)) {
                Log::warning('n8n assistant webhook returned an invalid meal order draft.');

                abort(502, 'The assistant service returned an invalid order draft.');
            }

            $now = now('Asia/Dhaka');
            $draftValidator = Validator::make($orderDraft, [
                'meal_given_date' => [
                    'required',
                    'date_format:Y-m-d',
                    'after_or_equal:'.$now->copy()->addDay()->toDateString(),
                ],
                'lunch' => ['required', 'integer', 'min:0', 'max:5'],
                'dinner' => ['required', 'integer', 'min:0', 'max:5'],
                'parcel' => ['required', 'boolean'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ]);

            if ($draftValidator->fails()) {
                Log::warning('n8n assistant webhook returned an invalid meal order draft.');

                abort(502, 'The assistant service returned an invalid order draft.');
            }

            $orderDraft = $draftValidator->validated();
            if ((int) $orderDraft['lunch'] === 0 && (int) $orderDraft['dinner'] === 0) {
                Log::warning('n8n assistant webhook returned an empty meal order draft.');

                abort(502, 'The assistant service returned an invalid order draft.');
            }
        }

        if ($validated['type'] === 'report_draft') {
            $reportDraft = $result['report_draft'] ?? null;
            if (!is_array($reportDraft)) {
                Log::warning('n8n assistant webhook returned an invalid report draft.');

                abort(502, 'The assistant service returned an invalid report draft.');
            }

            $now = now('Asia/Dhaka');
            $allowedReportTypes = $panel === 'tenant_admin'
                ? ['meal_activity', 'payment_summary', 'bazar_costs']
                : ['meal_activity', 'payment_summary'];
            $reportValidator = Validator::make($reportDraft, [
                'report_type' => ['required', Rule::in($allowedReportTypes)],
                'from_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:to_date'],
                'to_date' => [
                    'required',
                    'date_format:Y-m-d',
                    'after_or_equal:from_date',
                    'before_or_equal:'.$now->toDateString(),
                ],
            ]);

            if ($reportValidator->fails()) {
                Log::warning('n8n assistant webhook returned an invalid report draft.');

                abort(502, 'The assistant service returned an invalid report draft.');
            }

            $reportDraft = $reportValidator->validated();
            $fromDate = Carbon::createFromFormat('Y-m-d', $reportDraft['from_date'], 'Asia/Dhaka');
            $toDate = Carbon::createFromFormat('Y-m-d', $reportDraft['to_date'], 'Asia/Dhaka');
            if ($fromDate->diffInDays($toDate) > 365) {
                Log::warning('n8n assistant webhook returned an oversized report range.');

                abort(502, 'The assistant service returned an invalid report period.');
            }
        }

        if ($validated['type'] === 'action_draft') {
            $actionDraft = $result['action_draft'] ?? null;
            $allowedActions = $panel === 'tenant_admin'
                ? [
                    'send_all_members_announcement',
                    'send_platform_admin_notice',
                    'create_bazar_cost',
                    'update_bazar_cost',
                    'archive_bazar_cost',
                    'restore_bazar_cost',
                    'list_members',
                    'set_member_status',
                    'update_meal_menu',
                    'update_meal_rate',
                    'update_delivery_rate',
                    'list_delivery_partners',
                    'create_delivery_partner',
                    'update_delivery_partner',
                    'set_delivery_partner_status',
                ]
                : ['send_selected_tenant_admin_notice', 'set_tenant_status'];
            if (!is_array($actionDraft)) {
                Log::warning('n8n assistant webhook returned an invalid action draft.');

                abort(502, 'The assistant service returned an invalid action draft.');
            }

            // the model's schema makes it send every field, with null (or "") for those it is not changing: leave them
            // out, or "change only the lunch rate" is rejected because dinner_rate is there but empty
            $actionDraft = array_filter($actionDraft, fn ($value) => $value !== null && $value !== '');

            $action = $actionDraft['action'] ?? null;
            $actionRules = [
                'action' => ['required', Rule::in($allowedActions)],
            ];
            if (in_array($action, [
                'send_all_members_announcement',
                'send_platform_admin_notice',
                'send_selected_tenant_admin_notice',
            ], true)) {
                $actionRules += [
                    'title' => ['required', 'string', 'max:255'],
                    'body' => ['required', 'string', 'max:5000'],
                ];
            } elseif (in_array($action, ['create_bazar_cost', 'update_bazar_cost'], true)) {
                $actionRules += [
                    'date' => ['required', 'date_format:Y-m-d'],
                    'name' => ['required', 'string', 'max:255'],
                    'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999.99'],
                ];
            } elseif (in_array($action, ['archive_bazar_cost', 'restore_bazar_cost'], true)) {
                $actionRules['date'] = ['required', 'date_format:Y-m-d'];
            } elseif ($action === 'set_member_status') {
                $actionRules['status'] = ['required', Rule::in(['active', 'inactive'])];
            } elseif ($action === 'update_meal_menu') {
                $actionRules += [
                    'day' => ['required', 'string', 'max:50'],
                    'lunch_item' => ['required', 'string', 'max:255'],
                    'dinner_item' => ['required', 'string', 'max:255'],
                ];
            } elseif ($action === 'update_meal_rate') {
                $actionRules += [
                    'lunch_rate' => ['sometimes', 'required', 'integer', 'min:0', 'max:999999'],
                    'dinner_rate' => ['sometimes', 'required', 'integer', 'min:0', 'max:999999'],
                    'lunch_expiry_time' => ['sometimes', 'required', 'date_format:H:i'],
                    'dinner_expiry_time' => ['sometimes', 'required', 'date_format:H:i'],
                ];
                $mealRateFields = array_intersect(
                    ['lunch_rate', 'dinner_rate', 'lunch_expiry_time', 'dinner_expiry_time'],
                    array_keys($actionDraft)
                );
                if ($mealRateFields === []) {
                    Log::warning('n8n assistant returned a meal-rate draft with no changes.');

                    abort(502, 'The assistant service returned an invalid meal-rate draft.');
                }
            } elseif ($action === 'update_delivery_rate') {
                $actionRules['default_charge'] = ['required', 'integer', 'min:0', 'max:1000000'];
            } elseif ($action === 'set_delivery_partner_status') {
                $actionRules['status'] = ['required', Rule::in(['active', 'inactive'])];
            } elseif ($action === 'set_tenant_status' && $panel === 'platform_admin') {
                $actionRules['status'] = ['required', Rule::in(['active', 'suspended'])];
            }
            $actionValidator = Validator::make($actionDraft, $actionRules);

            if ($actionValidator->fails()) {
                Log::warning('n8n assistant webhook returned an invalid action draft.');

                abort(502, 'The assistant service returned an invalid action draft.');
            }

            $actionDraft = $actionValidator->validated();
        }

        return [
            'type' => $validated['type'],
            'message' => $validated['message'],
            'order_draft' => $orderDraft,
            'report_draft' => $reportDraft,
            'action_draft' => $actionDraft,
        ];
    }

    private function isSecureWebhookUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) ||
            isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }

        if (strtolower($parts['scheme']) === 'https') {
            return filter_var($url, FILTER_VALIDATE_URL) !== false;
        }

        return app()->environment(['local', 'testing'])
            && strtolower($parts['scheme']) === 'http'
            && in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '::1'], true)
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private function redactSensitiveText(
        string $text,
        array $sensitiveValues = [],
        bool $redactPartnerDetails = false
    ): string
    {
        if ($redactPartnerDetails) {
            $redacted = preg_replace_callback(
                '/\b((?:add|create|register|edit|update|change|set|activate|deactivate|enable|disable|remove|delete)\s+(?:(?:a|an|the|this|that|new)\s+)*(?:delivery\s+)?partner)\b([^.!?;\n]*)/iu',
                function (array $matches): string {
                    preg_match('/\b(active|inactive)\b/iu', $matches[2], $status);

                    return $matches[1]
                        .(isset($status[1]) ? ' '.$status[1] : '')
                        .' [redacted partner details]';
                },
                $text
            );
            if ($redacted === null) {
                abort(422, 'The message could not be safely processed.');
            }
            $text = $redacted;
        }

        $patterns = [
            '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu' => '[redacted email]',
            '/(?<!\d)(?:\+?88)?01[3-9]\d{8}(?!\d)/u' => '[redacted phone]',
            '/(?<!\d)(?:\d[ -]?){13,19}(?!\d)/u' => '[redacted number]',
            '/\b(otp|password|passcode|secret|api[\s_-]?key|token)\s*[:=]\s*\S+/iu' => '$1: [redacted]',
            '/\b(?:otp|one[- ]time code|verification code)\D{0,12}\d{4,8}\b/iu' => '[redacted code]',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $redacted = preg_replace($pattern, $replacement, $text);
            if ($redacted === null) {
                abort(422, 'The message could not be safely processed.');
            }
            $text = $redacted;
        }

        foreach (array_unique(array_filter(array_map(
            fn ($value) => is_scalar($value) ? trim((string) $value) : '',
            $sensitiveValues
        ))) as $sensitiveValue) {
            if (mb_strlen($sensitiveValue) < 2) {
                continue;
            }

            $pattern = '/(?<![\p{L}\p{N}_])'.preg_quote($sensitiveValue, '/').'(?![\p{L}\p{N}_])/iu';
            $redacted = preg_replace($pattern, '[redacted member]', $text);
            if ($redacted === null) {
                abort(422, 'The message could not be safely processed.');
            }
            $text = $redacted;
        }

        return $text;
    }
}
