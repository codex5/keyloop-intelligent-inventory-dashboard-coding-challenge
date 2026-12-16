<?php

namespace App\Services;

use App\Exceptions\ApiProblem;
use App\Models\User;
use App\Support\Clock;
use App\Support\Metrics;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class AuthService
{
    /** Same text for an unknown email and a wrong password: no account probing. */
    public const BAD_CREDENTIALS = 'Email or password is incorrect.';

    /** @return array{0: User, 1: string, 2: \DateTimeInterface} user, plain token, expiry */
    public function login(string $email, string $password): array
    {
        $email = mb_strtolower(trim($email));
        $user = User::where('email', $email)->first();

        if ($user === null || ! $user->is_active) {
            // Check against a dummy hash so both failures take the same time.
            Hash::check($password, $this->dummyHash());
            Log::info('login failed', ['reason' => 'unknown or inactive user']);
            $this->count('unknown_user');
            throw ApiProblem::unauthorized(self::BAD_CREDENTIALS);
        }

        $now = Clock::now();
        if ($user->locked_until !== null && $user->locked_until->greaterThan($now)) {
            Log::warning('login while locked', ['user_id' => $user->id]);
            $this->count('locked');
            throw ApiProblem::locked(
                'Too many failed attempts. Try again after '.$user->locked_until->format('Y-m-d\TH:i').'Z.'
            );
        }

        if (! Hash::check($password, $user->password)) {
            $user->failed_login_count++;
            if ($user->failed_login_count >= config('inventory.auth.max_failed_logins')) {
                $user->locked_until = $now->addMinutes(config('inventory.auth.lockout_minutes'));
                $user->failed_login_count = 0;
                Log::warning('account locked', ['user_id' => $user->id]);
            }
            $user->save();
            Log::info('login failed', ['user_id' => $user->id, 'reason' => 'bad password']);
            $this->count('bad_password');
            throw ApiProblem::unauthorized(self::BAD_CREDENTIALS);
        }

        $user->forceFill(['failed_login_count' => 0, 'locked_until' => null])->save();
        $expiresAt = $now->addMinutes((int) config('sanctum.expiration'));
        // Sanctum stores only the SHA-256 of the token, so a database leak yields no usable tokens.
        $token = $user->createToken('api', ['*'], $expiresAt);
        Log::info('login', ['user_id' => $user->id, 'token_id' => $token->accessToken->id]);
        $this->count('success');

        return [$user, $token->plainTextToken, $expiresAt];
    }

    private function count(string $result): void
    {
        app(Metrics::class)->increment('auth_logins_total', ['result' => $result]);
    }

    private function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make('timing-equaliser');
    }
}
