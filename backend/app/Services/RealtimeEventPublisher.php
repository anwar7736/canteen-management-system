<?php

namespace App\Services;

use Throwable;

class RealtimeEventPublisher
{
    public function publish(object ...$events): void
    {
        try {
            $configuration = app(PusherConfiguration::class);
            if (!$configuration->apply()) return;

            foreach ($events as $event) {
                event($event);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
