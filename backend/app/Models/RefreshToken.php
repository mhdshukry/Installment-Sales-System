<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class RefreshToken extends Model
{
    protected $fillable = ['user_id', 'access_token_id', 'token', 'device_name', 'expires_at', 'revoked_at'];

    protected $casts = [
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected $hidden = ['token'];

    public static function generateToken(): string
    {
        return Str::random(64);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function accessToken()
    {
        return $this->belongsTo(\Laravel\Sanctum\PersonalAccessToken::class, 'access_token_id');
    }

    public function isValid(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    public function revoke(): void
    {
        $this->update(['revoked_at' => now()]);
    }

    // Create a new refresh token for a user
    public static function createForUser(User $user, int $accessTokenId, string $deviceName, int $expiryDays = 30): array
    {
        $plainToken = self::generateToken();
        $hashedToken = self::hashToken($plainToken);

        $refreshToken = self::create([
            'user_id' => $user->id,
            'access_token_id' => $accessTokenId,
            'token' => $hashedToken,
            'device_name' => $deviceName,
            'expires_at' => now()->addDays($expiryDays),
        ]);

        return [$refreshToken, $plainToken];
    }

    // Find valid refresh token by plain token
    public static function findValidByPlainToken(string $plainToken): ?self
    {
        $hashed = self::hashToken($plainToken);
        return self::where('token', $hashed)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    // Rotate refresh token: revoke old, create new
    public function rotate(int $newAccessTokenId, string $deviceName, int $expiryDays = 30): array
    {
        $this->revoke();
        return self::createForUser($this->user, $newAccessTokenId, $deviceName, $expiryDays);
    }
}