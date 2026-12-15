<?php

namespace App\Console\Commands;

use App\Credits\CreditLedger;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

use function Laravel\Prompts\password;

/**
 * Creates (or resets) the reviewer's account: an admin, email verified, with starting
 * credits. The password comes from stdin or a hidden prompt, never from the command line,
 * so it does not end up in shell history or the process list.
 *
 *   cat reviewer-password | php artisan imagegen:reviewer reviewer@example.com --password-stdin
 */
#[Signature('imagegen:reviewer {email} {--name=Reviewer} {--credits=10 : Starting credits in whole US dollars, given once} {--password-stdin : Read the password from standard input}')]
#[Description('Create or reset the reviewer account (admin, with starting credits)')]
final class CreateReviewer extends Command
{
    public function handle(CreditLedger $ledger): int
    {
        $password = $this->option('password-stdin')
            ? trim((string) stream_get_contents(STDIN))
            : password('Password for the reviewer account', required: true);

        $input = [
            'email' => $this->argument('email'),
            'password' => $password,
            'credits' => $this->option('credits'),
        ];

        $validator = Validator::make($input, [
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:12'],
            'credits' => ['required', 'integer', 'min:0', 'max:1000'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        [$user, $created] = DB::transaction(function () use ($input) {
            $user = User::query()->where('email', $input['email'])->first();
            $created = $user === null;

            $user ??= new User(['email' => $input['email']]);
            $user->forceFill([
                'name' => $this->option('name'),
                'password' => $input['password'],
                'is_admin' => true,
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();

            return [$user, $created];
        });

        $credits = (int) $input['credits'];

        if ($created && $credits > 0) {
            $ledger->purchase($user, $credits * 1_000_000_000, "Starting credits for the reviewer (\${$credits}.00)");
        }

        $this->info(($created ? 'Created' : 'Updated').' the reviewer account '.$user->email.' (admin).');

        return self::SUCCESS;
    }
}
