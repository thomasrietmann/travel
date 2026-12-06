<?php

namespace App\Services;

use App\Exceptions\AiBudgetExceeded;
use Illuminate\Support\Facades\RateLimiter;

class AiBudget
{
    public function consume(int $userId, int $needed = 1): void
    {
        $key = 'ai:'.$userId.':'.now()->format('Y-m-d');
        // attempt uses the shared cache; an additional process lock makes check+increment atomic.
        app(ProcessLock::class)->run('ai-budget-'.$userId, function () use ($key, $needed): void {
            if (RateLimiter::remaining($key, config('ai.daily_limit', 60)) < $needed) {
                throw new AiBudgetExceeded('Das tägliche AI-Limit wurde erreicht.');
            }
            RateLimiter::hit($key, 86400);
        });
    }
}
