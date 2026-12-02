<?php

namespace App\Services;

use App\Models\PlatformIntegrationSetting;
use Illuminate\Support\Facades\Crypt;

class N8nAssistantConfiguration
{
    public function get(): array
    {
        $settings = PlatformIntegrationSetting::query()->find(1);
        if ($settings === null) {
            return [
                'webhook_url' => config('services.n8n_assistant.webhook_url'),
                'webhook_token' => config('services.n8n_assistant.webhook_token'),
            ];
        }

        return [
            'webhook_url' => $settings->n8n_webhook_url,
            'webhook_token' => $settings->n8n_webhook_token !== null
                ? Crypt::decryptString($settings->n8n_webhook_token)
                : null,
        ];
    }

    public function save(?string $webhookUrl, ?string $webhookToken, bool $clearWebhookToken): array
    {
        $settings = PlatformIntegrationSetting::query()->find(1);
        $currentToken = $settings !== null
            ? ($settings->n8n_webhook_token !== null
                ? Crypt::decryptString($settings->n8n_webhook_token)
                : null)
            : config('services.n8n_assistant.webhook_token');

        $token = $clearWebhookToken
            ? null
            : ($webhookToken !== null && $webhookToken !== '' ? $webhookToken : $currentToken);

        $settings = PlatformIntegrationSetting::query()->updateOrCreate(
            ['id' => 1],
            [
                'n8n_webhook_url' => filled($webhookUrl) ? trim($webhookUrl) : null,
                'n8n_webhook_token' => is_string($token) && $token !== ''
                    ? Crypt::encryptString($token)
                    : null,
            ]
        );

        return [
            'webhook_url' => $settings->n8n_webhook_url,
            'webhook_token' => $token,
        ];
    }
}
