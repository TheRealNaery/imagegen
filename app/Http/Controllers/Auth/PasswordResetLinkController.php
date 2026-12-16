<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\SendPasswordResetLink;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;

/**
 * Forgot password, answered without saying whether the address has an account.
 *
 * Fortify's own action looks the account up while the visitor waits and then says "We
 * can't find a user with that email address", or "Please wait before retrying", so anyone
 * could test which addresses are registered here. This one queues the lookup and gives
 * every valid address the same answer. FortifyServiceProvider points Fortify's
 * password.email route here; its rate limits still apply first.
 */
final class PasswordResetLinkController extends Controller
{
    public const string ANSWER = 'If an account uses that address, we have emailed it a password reset link. It can take a minute to arrive; check your spam folder too.';

    public function store(SendPasswordResetLinkRequest $request): Responsable
    {
        $email = $request->string(Fortify::email())->value();

        SendPasswordResetLink::dispatch(config('fortify.lowercase_usernames') ? Str::lower($email) : $email);

        // Fortify's response translates the status it is given, so the answer can be
        // translated like any other sentence.
        return app(SuccessfulPasswordResetLinkRequestResponse::class, ['status' => self::ANSWER]);
    }
}
