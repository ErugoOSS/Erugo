<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;


class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    // Personal API tokens for scripts, see App\Support\ApiTokens.
    use HasApiTokens;

    /**
     * Only identity fields are mass assignable. Privileged account flags
     * (admin, active, guest, etc.) must be set via createAccount() or
     * direct property assignment — never from request::all()/fill().
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * Privileged columns that may be set through createAccount()'s $flags.
     *
     * @var list<string>
     */
    private const ACCOUNT_FLAGS = [
        'admin',
        'active',
        'must_change_password',
        'is_guest',
        'is_restricted',
        'email_verification_code',
        'email_verification_code_expires_at',
        'password_set',
    ];

    /**
     * Set by the password_set mutator so the saving hook can tell an explicit
     * false from a value that was simply left alone.
     */
    private bool $passwordSetAssigned = false;

    protected static function booted(): void
    {
        // Any new password counts as one the user chose, unless the caller
        // says otherwise in the same save (see setRandomPassword).
        static::saving(function (self $user) {
            if ($user->isDirty('password') && !$user->passwordSetAssigned) {
                $user->attributes['password_set'] = true;
            }
            $user->passwordSetAssigned = false;
        });

        // The API token table has no foreign key to users, so a deleted
        // user's tokens have to be removed here.
        static::deleting(function (self $user) {
            $user->tokens()->delete();
        });
    }

    public function setPasswordSetAttribute($value): void
    {
        $this->attributes['password_set'] = (bool) $value;
        $this->passwordSetAssigned = true;
    }

    /**
     * Replace the password with one nobody knows. The user has to reset it
     * before they can sign in with a password again.
     */
    public function setRandomPassword(): void
    {
        $this->password = \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(64));
        $this->password_set = false;
    }

    /**
     * Whether the user can sign in with a password they know.
     */
    public function hasUsablePassword(): bool
    {
        return (bool) $this->password_set;
    }

    /**
     * Create a user with mass-assignable identity fields, then apply privileged
     * flags via direct assignment so they cannot ride in on request input.
     *
     * @param  array{name: string, email: string, password: string}  $identity
     * @param  array<string, mixed>  $flags
     */
    public static function createAccount(array $identity, array $flags = []): self
    {
        foreach (array_keys($flags) as $key) {
            if (!in_array($key, self::ACCOUNT_FLAGS, true)) {
                throw new \InvalidArgumentException("Unsupported account flag: {$key}");
            }
        }

        $user = new static();
        $user->fill([
            'name' => $identity['name'],
            'email' => self::normalizeEmail($identity['email']),
            'password' => $identity['password'],
        ]);

        // Single insert, so a row never briefly exists with the column defaults
        // for flags the caller is overriding (notably active, which defaults true).
        foreach ($flags as $key => $value) {
            $user->{$key} = $value;
        }

        $user->save();

        return $user;
    }

    /**
     * Emails are stored lowercased and trimmed (issue #244). Mail servers
     * treat addresses case-insensitively in practice, and a user who signed
     * up as Bob@Example.com should be able to log in as bob@example.com.
     */
    public static function normalizeEmail(?string $email): ?string
    {
        return $email === null ? null : strtolower(trim($email));
    }

    /**
     * Normalise an email field on the request before validation, so unique
     * rules and lookups compare like with like. Leaves a missing or non-string
     * field alone so optional-field validation still works.
     */
    public static function normalizeRequestEmail(Request $request, string $field = 'email'): void
    {
        $value = $request->input($field);
        if (is_string($value)) {
            $request->merge([$field => self::normalizeEmail($value)]);
        }
    }

    /**
     * Every write through the model is normalised too, as a backstop for any
     * path that forgets to normalise first.
     */
    public function setEmailAttribute($value): void
    {
        $this->attributes['email'] = is_string($value) ? self::normalizeEmail($value) : $value;
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'email_verification_code',
        'email_verification_code_expires_at',
        'token_version',
        'totp_secret',
        'totp_last_timestep',
        'two_factor_recovery_codes',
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
            'email_verification_code_expires_at' => 'datetime',
            'password' => 'hashed',
            'token_version' => 'integer',
            'email_unconfirmed' => 'boolean',
            'password_set' => 'boolean',
            'totp_secret' => 'encrypted',
            'totp_enabled_at' => 'datetime',
            'totp_last_timestep' => 'integer',
            'two_factor_recovery_codes' => 'encrypted',
            'upload_show_my_shares' => 'boolean',
        ];
    }

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [
            'admin' => $this->admin,
            'active' => $this->active,
            'must_change_password' => $this->must_change_password,
            'guest' => $this->is_guest == 1 ? true : false,
            'restricted' => $this->is_restricted ? true : false,
            // Checked by App\Auth\JwtGuard against the current value.
            'tv' => (int) ($this->token_version ?? 0),
        ];
    }

    /**
     * Sign out every session: tokens issued before this call stop working.
     */
    public function revokeTokens(): void
    {
        $this->token_version = (int) ($this->token_version ?? 0) + 1;
        $this->save();
    }

    /**
     * Check if this user is a restricted user (can only participate in liveshares).
     */
    public function isRestricted(): bool
    {
        return (bool) $this->is_restricted;
    }

    public function passkeys()
    {
        return $this->hasMany(UserPasskey::class);
    }

    public function invite()
    {
        return $this->hasOne(ReverseShareInvite::class, 'guest_user_id');
    }

    public function invites()
    {
        return $this->hasMany(ReverseShareInvite::class, 'user_id');
    }

    public function shares()
    {
        return $this->hasMany(Share::class);
    }

    public function getFirstNameAttribute()
    {
        return explode(' ', $this->name)[0];
    }

    /**
     * The authentication providers that this user has linked
     */
    public function authProviders()
    {
        return $this->belongsToMany(AuthProvider::class, 'user_auth_provider')
            ->withPivot(['provider_user_id', 'provider_email', 'access_token', 
                         'refresh_token', 'token_expires_at', 'provider_data'])
            ->withTimestamps();
    }
}
