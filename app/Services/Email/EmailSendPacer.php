<?php

namespace App\Services\Email;

/**
 * Keeps one worker at or below the configured messages-per-second rate: each wave of
 * up to `max_send_rate` concurrent requests must take at least one second.
 * Bound in the container so tests can replace the sleeping.
 */
class EmailSendPacer
{
    public function waveSize(): int
    {
        return max(1, (int) config('email_marketing.max_send_rate', 14));
    }

    public function finishWave(float $startedAt): void
    {
        $remaining = 1.0 - (microtime(true) - $startedAt);
        if ($remaining > 0) {
            usleep((int) ($remaining * 1_000_000));
        }
    }
}
