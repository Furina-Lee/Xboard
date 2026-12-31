<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use App\Jobs\SendEmailJob;
use Illuminate\Support\Facades\Cache;

final class VerificationMail
{
    /** Enqueue only after the code can be used. Never dispatch twice to test a write. */
    public static function queue(string $key, int|string $value, string $cooldownKey, array $message): void
    {
        if (!Cache::add($cooldownKey, time(), 60)) {
            if (Cache::has($cooldownKey)) {
                throw new ApiException(__('Sending frequently, please try again later'), 429);
            }
            throw new ApiException(__('Save failed'), 503);
        }

        try {
            if (!Cache::put($key, $value, 300)) {
                throw new ApiException(__('Save failed'), 503);
            }
            SendEmailJob::dispatch($message);
        } catch (\Throwable $error) {
            Cache::forget($cooldownKey);
            throw $error;
        }
    }
}
