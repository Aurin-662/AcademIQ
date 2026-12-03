<?php

namespace App\Services\Accounts;

use App\Models\StudentReference;
use Illuminate\Support\Str;

class WalletSession
{
    public static function marker(): string
    {
        $user = auth()->user();
        if (! $user || ! $user->hasRole('student') || ! request()->hasSession()) {
            return '';
        }
        $key = 'wallet_session.'.$user->getKey();
        if (! session()->has($key)) {
            session()->put($key, Str::random(40));
        }

        return $user->getKey().':'.session($key).':'.(int) config('session.lifetime');
    }

    public static function config(StudentReference $ref, array $extra = []): array
    {
        return $extra + [
            'owner' => (string) $ref->user_id,
            'serverKey' => $ref->wallet_public_key,
            'keyUrl' => route('student.wallet.key.set'),
            'credentialsUrl' => route('student.wallet.credentials'),
            'deliveriesUrl' => route('student.wallet.deliveries'),
            'ackUrl' => route('student.wallet.ack', '__ID__'),
        ];
    }
}
