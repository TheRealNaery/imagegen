<?php

namespace App\Models;

use App\Notifications\ResetPasswordQueued;
use App\Notifications\VerifyEmailQueued;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property bool $is_admin
 * @property int $balance_nanos
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The same defaults as the columns, so a user created in this request already has them.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_admin' => false,
        'balance_nanos' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'is_admin' => 'boolean',
            'balance_nanos' => 'integer',
        ];
    }

    /** The "confirm your email" message, sent from the worker. */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailQueued);
    }

    /** The password reset message, sent from the worker. */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPasswordQueued($token));
    }

    /** @return HasMany<Generation, $this> */
    public function generations(): HasMany
    {
        return $this->hasMany(Generation::class);
    }

    /** @return HasMany<CreditTransaction, $this> */
    public function creditTransactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class);
    }

    /** @return HasMany<ReferenceUpload, $this> */
    public function referenceUploads(): HasMany
    {
        return $this->hasMany(ReferenceUpload::class);
    }

    /**
     * Close the account. Someone who never generated or bought anything is deleted.
     * Anyone else keeps their generations and ledger, because Pixelforge billed (or may
     * still bill) for them and the admin report must keep matching its usage; only who
     * they were is removed, and the account can no longer sign in.
     */
    public function closeAccount(): void
    {
        if (! $this->generations()->exists() && ! $this->creditTransactions()->exists()) {
            $this->delete();

            return;
        }

        DB::transaction(function () {
            $this->passkeys()->delete();
            // Kept rows do not cascade, so remove their uploads here: the links stop working now.
            $this->referenceUploads()->delete();
            $this->forceFill([
                'name' => 'Deleted user',
                'email' => "deleted-{$this->id}-".Str::random(12).'@deleted.invalid',
                'password' => Str::random(64),
                'remember_token' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'email_verified_at' => null,
                'is_admin' => false,
            ])->save();
        });
    }
}
