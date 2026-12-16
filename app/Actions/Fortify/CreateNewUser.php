<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /*
     * New accounts per network (IP address). Sign-up is open to anyone with an inbox, so
     * without a limit one person could make accounts by the dozen, for example to fill
     * the shared upload storage or send confirmation emails in bulk. Generous enough for
     * an office of reviewers.
     */
    public const int SIGN_UPS_PER_HOUR = 5;

    public const int SIGN_UPS_PER_DAY = 10;

    /**
     * Validate and create a newly registered user.
     *
     * The account starts unconfirmed. Fortify's Registered event then emails a link
     * (VerifyEmailQueued), and the app stays shut until it is opened: see routes/web.php.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        $this->ensureNetworkMayCreateAnother();

        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        $user = User::query()->create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);

        // Only accounts actually made count, not forms that failed validation.
        foreach ($this->limits() as $key => [, $seconds]) {
            RateLimiter::hit($key, $seconds);
        }

        return $user;
    }

    /** @return array<string, array{int, int}> key => [most sign-ups, over this many seconds] */
    private function limits(): array
    {
        $network = (string) request()->ip();

        return [
            "sign-ups:hour:{$network}" => [self::SIGN_UPS_PER_HOUR, 3600],
            "sign-ups:day:{$network}" => [self::SIGN_UPS_PER_DAY, 86400],
        ];
    }

    private function ensureNetworkMayCreateAnother(): void
    {
        $wait = 0;

        foreach ($this->limits() as $key => [$most]) {
            if (RateLimiter::tooManyAttempts($key, $most)) {
                $wait = max($wait, RateLimiter::availableIn($key));
            }
        }

        if ($wait > 0) {
            throw ValidationException::withMessages([
                'email' => "Too many new accounts from your network. Try again in {$this->describe($wait)}.",
            ]);
        }
    }

    private function describe(int $seconds): string
    {
        $minutes = (int) ceil($seconds / 60);

        if ($minutes <= 60) {
            return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
        }

        return 'about '.(int) round($seconds / 3600).' hours';
    }
}
