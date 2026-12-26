<?php

namespace App\Services;

use App\Models\MaxBotSetting;
use UnexpectedValueException;

class MaxBotToken
{
    /** @return array{string,string} */
    private function current(): array
    {
        $setting = MaxBotSetting::find(MaxBotSetting::CURRENT_ID);
        $stored = $setting?->token;
        if (is_string($stored) && $stored !== '') {
            return ['bot:' . $setting->bot_user_id, $stored];
        }
        $token = (string) config('services.max.token');

        return [$token === '' ? 'missing' : 'env:' . hash_hmac('sha256', $token, (string) config('app.key')), $token];
    }

    public function identity(): string
    {
        // Capture needs the verified account ID, never the decrypted database token.
        $id = MaxBotSetting::whereKey(MaxBotSetting::CURRENT_ID)->value('bot_user_id');
        if ($id !== null) {
            return 'bot:' . $id;
        }

        return $this->current()[0];
    }

    public function get(?string $identity = null, ?string $key = null): string
    {
        [$current,$token] = $this->current();
        if ($identity !== null && $identity !== $current) {
            throw new UnexpectedValueException('bot_changed');
        }
        if ($token === '') {
            throw new UnexpectedValueException('MAX bot token is not configured');
        }
        if ($key !== null && ! hash_equals($key, hash_hmac('sha256', $token, (string) config('app.key')))) {
            throw new UnexpectedValueException('token_rotated');
        }

        return $token;
    }
}
