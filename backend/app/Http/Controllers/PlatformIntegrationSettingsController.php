<?php

namespace App\Http\Controllers;

use App\Services\N8nAssistantConfiguration;
use App\Services\N8nAssistantService;
use App\Services\PusherConfiguration;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PlatformIntegrationSettingsController extends Controller
{
    public function show(N8nAssistantConfiguration $configuration)
    {
        $settings = $configuration->get();

        return response()->json([
            'webhook_url' => $settings['webhook_url'] ?? '',
            'secret_configured' => is_string($settings['webhook_token'] ?? null)
                && $settings['webhook_token'] !== '',
        ]);
    }

    public function update(Request $request, N8nAssistantConfiguration $configuration)
    {
        $validated = $request->validate([
            'webhook_url' => [
                'nullable',
                'string',
                'max:2048',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (!is_string($value) || !filled($value)) {
                        return;
                    }

                    if (!$this->isSecureWebhookUrl($value)) {
                        $fail('Use a valid HTTPS webhook URL. HTTP is allowed only for localhost in development.');
                    }
                },
            ],
            'webhook_secret' => ['nullable', 'string', 'max:500'],
            'clear_webhook_secret' => ['sometimes', 'boolean'],
        ]);

        if (($validated['clear_webhook_secret'] ?? false)
            && ($validated['webhook_secret'] ?? null) !== null
            && $validated['webhook_secret'] !== '') {
            throw ValidationException::withMessages([
                'webhook_secret' => ['Leave the secret blank when choosing to remove it.'],
            ]);
        }

        $settings = $configuration->save(
            $validated['webhook_url'] ?? null,
            $validated['webhook_secret'] ?? null,
            (bool) ($validated['clear_webhook_secret'] ?? false)
        );

        return response()->json([
            'message' => 'Assistant webhook settings saved.',
            'webhook_url' => $settings['webhook_url'] ?? '',
            'secret_configured' => is_string($settings['webhook_token'] ?? null)
                && $settings['webhook_token'] !== '',
        ]);
    }

    public function testWebhook(N8nAssistantService $assistant)
    {
        $assistant->reply([
            [
                'role' => 'user',
                'content' => 'Connection test: reply with a short confirmation only. Do not prepare or perform any action.',
            ],
        ], [], 'platform_admin');

        return response()->json([
            'message' => 'The n8n webhook connection test succeeded.',
        ]);
    }

    public function showPusher(PusherConfiguration $configuration)
    {
        $settings = $configuration->get();

        return response()->json([
            'app_id' => $settings['app_id'] ?? '',
            'app_key' => $settings['app_key'] ?? '',
            'cluster' => $settings['cluster'] ?? '',
            'source' => $settings['source'],
            'enabled' => $configuration->isEnabled($settings),
            'secret_configured' => is_string($settings['app_secret'] ?? null)
                && $settings['app_secret'] !== '',
        ]);
    }

    public function updatePusher(Request $request, PusherConfiguration $configuration)
    {
        $validated = $request->validate([
            'pusher_app_id' => ['nullable', 'string', 'max:100', 'regex:/^[0-9]+$/'],
            'pusher_app_key' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9]+$/'],
            'pusher_app_secret' => ['nullable', 'string', 'max:500'],
            'pusher_app_cluster' => ['nullable', 'string', 'max:50', 'regex:/^[a-z0-9-]+$/'],
            'clear_pusher_app_secret' => ['sometimes', 'boolean'],
            'use_environment_settings' => ['sometimes', 'boolean'],
        ]);

        $useEnvironmentSettings = (bool) ($validated['use_environment_settings'] ?? false);
        $clearAppSecret = (bool) ($validated['clear_pusher_app_secret'] ?? false);
        $appSecret = $validated['pusher_app_secret'] ?? null;

        if ($clearAppSecret && is_string($appSecret) && $appSecret !== '') {
            throw ValidationException::withMessages([
                'pusher_app_secret' => ['Leave the secret blank when choosing to remove it.'],
            ]);
        }

        if ($useEnvironmentSettings) {
            foreach (['pusher_app_id', 'pusher_app_key', 'pusher_app_secret', 'pusher_app_cluster'] as $field) {
                if (isset($validated[$field]) && $validated[$field] !== '') {
                    throw ValidationException::withMessages([
                        'use_environment_settings' => ['Clear the form fields before switching to environment settings.'],
                    ]);
                }
            }
        } else {
            $hasAnyCredential = filled($validated['pusher_app_id'] ?? null)
                || filled($validated['pusher_app_key'] ?? null)
                || filled($validated['pusher_app_cluster'] ?? null)
                || (is_string($appSecret) && $appSecret !== '');
            $currentSecret = $configuration->get()['app_secret'] ?? null;
            $effectiveSecret = $clearAppSecret
                ? null
                : ((is_string($appSecret) && $appSecret !== '') ? $appSecret : $currentSecret);

            if ($hasAnyCredential) {
                $errors = [];
                foreach ([
                    'pusher_app_id' => 'The Pusher app ID is required when configuring Pusher.',
                    'pusher_app_key' => 'The Pusher app key is required when configuring Pusher.',
                    'pusher_app_cluster' => 'The Pusher cluster is required when configuring Pusher.',
                ] as $field => $message) {
                    if (!filled($validated[$field] ?? null)) {
                        $errors[$field] = [$message];
                    }
                }
                if (!$clearAppSecret && (!is_string($effectiveSecret) || $effectiveSecret === '')) {
                    $errors['pusher_app_secret'] = ['The Pusher app secret is required when configuring Pusher.'];
                }
                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }
            }
        }

        $settings = $configuration->save(
            $validated['pusher_app_id'] ?? null,
            $validated['pusher_app_key'] ?? null,
            $appSecret,
            $validated['pusher_app_cluster'] ?? null,
            $clearAppSecret,
            $useEnvironmentSettings
        );

        return response()->json([
            'message' => $useEnvironmentSettings
                ? 'Pusher is now using backend environment settings.'
                : 'Pusher settings saved.',
            'app_id' => $settings['app_id'] ?? '',
            'app_key' => $settings['app_key'] ?? '',
            'cluster' => $settings['cluster'] ?? '',
            'source' => $settings['source'],
            'enabled' => $configuration->isEnabled($settings),
            'secret_configured' => is_string($settings['app_secret'] ?? null)
                && $settings['app_secret'] !== '',
        ]);
    }

    private function isSecureWebhookUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) ||
            isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['query']) || isset($parts['fragment']) ||
            filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        if (strtolower($parts['scheme']) === 'https') {
            return true;
        }

        return app()->environment(['local', 'testing'])
            && strtolower($parts['scheme']) === 'http'
            && in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '::1'], true);
    }
}
