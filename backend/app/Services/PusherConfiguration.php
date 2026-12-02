<?php

namespace App\Services;

use App\Models\PlatformIntegrationSetting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Broadcast;

class PusherConfiguration
{
    private array $environmentConfiguration;
    private string $environmentDriver;

    public function __construct()
    {
        $this->environmentConfiguration = config('broadcasting.connections.pusher');
        $this->environmentDriver = config('broadcasting.default');
    }

    public function get(): array
    {
        $settings = PlatformIntegrationSetting::query()->find(1);
        if ($settings === null || !$settings->pusher_settings_configured) {
            return [
                'source' => 'environment',
                'configured' => false,
                'app_id' => $this->environmentConfiguration['app_id'] ?? null,
                'app_key' => $this->environmentConfiguration['key'] ?? null,
                'app_secret' => $this->environmentConfiguration['secret'] ?? null,
                'cluster' => $this->environmentConfiguration['options']['cluster'] ?? null,
            ];
        }

        return [
            'source' => 'platform',
            'configured' => true,
            'app_id' => $settings->pusher_app_id,
            'app_key' => $settings->pusher_app_key,
            'app_secret' => $settings->pusher_app_secret !== null
                ? Crypt::decryptString($settings->pusher_app_secret)
                : null,
            'cluster' => $settings->pusher_app_cluster,
        ];
    }

    public function isEnabled(?array $configuration = null): bool
    {
        $configuration ??= $this->get();
        if (!$configuration['configured'] && $this->environmentDriver !== 'pusher') {
            return false;
        }

        foreach (['app_id', 'app_key', 'app_secret', 'cluster'] as $key) {
            if (!is_string($configuration[$key] ?? null) || trim($configuration[$key]) === '') {
                return false;
            }
        }

        return true;
    }

    public function publicClientConfiguration(): array
    {
        $configuration = $this->get();
        $enabled = $this->isEnabled($configuration);

        return [
            'enabled' => $enabled,
            'key' => $enabled ? $configuration['app_key'] : null,
            'cluster' => $enabled ? $configuration['cluster'] : null,
        ];
    }

    public function save(
        ?string $appId,
        ?string $appKey,
        ?string $appSecret,
        ?string $cluster,
        bool $clearAppSecret,
        bool $useEnvironmentSettings
    ): array {
        if ($useEnvironmentSettings) {
            PlatformIntegrationSetting::query()->updateOrCreate(
                ['id' => 1],
                [
                    'pusher_settings_configured' => false,
                    'pusher_app_id' => null,
                    'pusher_app_key' => null,
                    'pusher_app_secret' => null,
                    'pusher_app_cluster' => null,
                ]
            );

            return $this->get();
        }

        $currentConfiguration = $this->get();
        $secret = $clearAppSecret
            ? null
            : ($appSecret !== null && $appSecret !== '' ? $appSecret : $currentConfiguration['app_secret']);

        PlatformIntegrationSetting::query()->updateOrCreate(
            ['id' => 1],
            [
                'pusher_settings_configured' => true,
                'pusher_app_id' => filled($appId) ? trim($appId) : null,
                'pusher_app_key' => filled($appKey) ? trim($appKey) : null,
                'pusher_app_secret' => is_string($secret) && $secret !== ''
                    ? Crypt::encryptString($secret)
                    : null,
                'pusher_app_cluster' => filled($cluster) ? trim($cluster) : null,
            ]
        );

        return $this->get();
    }

    public function apply(): bool
    {
        $configuration = $this->get();
        $enabled = $this->isEnabled($configuration);
        if (!$configuration['configured']) {
            config([
                'broadcasting.default' => $this->environmentDriver,
                'broadcasting.connections.pusher' => $this->environmentConfiguration,
            ]);
        } elseif ($enabled) {
            config([
                'broadcasting.default' => 'pusher',
                'broadcasting.connections.pusher' => [
                    'driver' => 'pusher',
                    'key' => $configuration['app_key'],
                    'secret' => $configuration['app_secret'],
                    'app_id' => $configuration['app_id'],
                    'options' => [
                        'cluster' => $configuration['cluster'],
                        'useTLS' => true,
                    ],
                ],
            ]);
        } else {
            config(['broadcasting.default' => 'null']);
        }

        Broadcast::forgetDrivers();
        if ($enabled) {
            Broadcast::connection('pusher');
            require base_path('routes/channels.php');
        }

        return $enabled;
    }
}
