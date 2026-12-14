<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\RefreshToken;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use RobThree\Auth\TwoFactorAuth;

class AuthController extends Controller
{
    // Access token expiry: 2 hours
    private const ACCESS_TOKEN_TTL_HOURS = 2;
    // Refresh token expiry: 30 days
    private const REFRESH_TOKEN_TTL_DAYS = 30;
    // MFA temporary token expiry: 5 minutes
    private const MFA_TEMP_TOKEN_TTL_MINUTES = 5;

    public function login(LoginRequest $request, AuditService $audit)
    {
        $user = User::where('email', $request->string('email')->lower()->toString())->first();
        if (! $user || ! Hash::check($request->input('password'), $user->password) || ! $user->active) {
            throw ValidationException::withMessages(['email' => 'The credentials are invalid.']);
        }

        // Check if user has MFA enabled
        if ($user->two_factor_confirmed_at) {
            return $this->initiateMfaChallenge($user, $request, $audit);
        }

        return $this->issueTokens($user, $request, $audit);
    }

    public function verifyMfa(Request $request, AuditService $audit)
    {
        $request->validate([
            'mfa_token' => 'required|string',
            'code' => 'required|string|size:6',
            'recovery_code' => 'sometimes|string',
            'device_name' => 'nullable|string',
        ]);

        $mfaToken = $request->input('mfa_token');
        $code = $request->input('code');
        $recoveryCode = $request->input('recovery_code');
        $deviceName = $request->input('device_name') ?? 'Unknown Device';

        // Find the temporary MFA token
        $token = PersonalAccessToken::findToken($mfaToken);

        if (! $token || ! $token->can('mfa_verify')) {
            throw ValidationException::withMessages(['mfa_token' => 'Invalid or expired MFA token.']);
        }

        if ($token->expires_at->isPast()) {
            $token->delete();
            throw ValidationException::withMessages(['mfa_token' => 'MFA token has expired. Please login again.']);
        }

        $user = $token->tokenable;

        // Verify the code
        $valid = false;
        if ($recoveryCode) {
            $codes = json_decode($user->two_factor_recovery_codes ?? '[]', true);
            if (in_array(strtoupper($recoveryCode), $codes)) {
                $valid = true;
                // Remove used recovery code
                $codes = array_diff($codes, [strtoupper($recoveryCode)]);
                $user->update(['two_factor_recovery_codes' => json_encode(array_values($codes))]);
            }
        } else {
            $tfa = new TwoFactorAuth('Installment365 ERP');
            $valid = $tfa->verifyCode($user->two_factor_secret, $code);
        }

        if (! $valid) {
            throw ValidationException::withMessages(['code' => 'Invalid authentication code or recovery code.']);
        }

        // Delete the temporary MFA token
        $token->delete();

        // Issue full access tokens
        return $this->issueTokens($user, $request, $audit, $deviceName);
    }

    public function refresh(Request $request, AuditService $audit)
    {
        $request->validate([
            'refresh_token' => 'required|string',
            'device_name' => 'nullable|string',
        ]);

        $plainRefreshToken = $request->input('refresh_token');
        $deviceName = $request->input('device_name') ?? 'Unknown Device';

        $refreshToken = RefreshToken::findValidByPlainToken($plainRefreshToken);

        if (! $refreshToken) {
            throw ValidationException::withMessages(['refresh_token' => 'Invalid or expired refresh token.']);
        }

        return DB::transaction(function () use ($refreshToken, $deviceName, $audit) {
            $user = $refreshToken->user;

            // Create new short-lived access token
            $newAccessToken = $user->createToken($deviceName, ['*'], now()->addHours(self::ACCESS_TOKEN_TTL_HOURS));

            // Rotate refresh token (revoke old, create new)
            [$newRefreshToken, $plainNewRefreshToken] = $refreshToken->rotate(
                $newAccessToken->accessToken->id,
                $deviceName,
                self::REFRESH_TOKEN_TTL_DAYS
            );

            $audit->record($user->id, null, 'auth.refresh', 'user', $user->id);

            return response()->json([
                'token' => $newAccessToken->plainTextToken,
                'access_token' => $newAccessToken->plainTextToken,
                'access_token_type' => 'Bearer',
                'access_token_expires_at' => $newAccessToken->accessToken->expires_at,
                'refresh_token' => $plainNewRefreshToken,
                'refresh_token_expires_at' => $newRefreshToken->expires_at,
                'user' => $user,
            ]);
        });
    }

    public function me(Request $request)
    {
        $user = $request->user();
        $activeBranches = null;
        if ($user && $user->hasRole('Super Administrator')) {
            $activeBranches = \App\Models\Branch::where('active', true)->orderBy('id')->get();
        }
        if ($user && $user->hasRole('Super Administrator') && $activeBranches && $activeBranches->isNotEmpty()) {
            $allBranchIds = $activeBranches->pluck('id')->all();
            $existingIds = $user->branches()->pluck('branches.id')->all();
            if (count(array_diff($allBranchIds, $existingIds)) > 0) {
                $user->branches()->syncWithoutDetaching($allBranchIds);
            }
        }
        return response()->json([
            'user' => $user->load('branches', 'roles'),
            'permissions' => $user->getAllPermissions()->pluck('name'),
            'all_branches' => $activeBranches ?? [],
        ]);
    }

    public function logout(Request $request)
    {
        // Revoke current access token
        $request->user()->currentAccessToken()?->delete();

        // Optionally revoke all refresh tokens for this device
        // (if we want to log out from all devices, we'd revoke all)

        return response()->noContent();
    }

    public function logoutAll(Request $request)
    {
        // Revoke all access tokens
        $request->user()->tokens()->delete();

        // Revoke all refresh tokens
        RefreshToken::where('user_id', $request->user()->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        return response()->noContent();
    }

    private function initiateMfaChallenge(User $user, LoginRequest $request, AuditService $audit)
    {
        $deviceName = $request->input('device_name') ?? 'Unknown Device';

        // Create a temporary token with mfa_verify ability that expires in 5 minutes
        $tempToken = $user->createToken($deviceName, ['mfa_verify'], now()->addMinutes(self::MFA_TEMP_TOKEN_TTL_MINUTES));

        $audit->record($user->id, null, 'auth.mfa.challenge', 'user', $user->id);

        return response()->json([
            'mfa_required' => true,
            'mfa_token' => $tempToken->plainTextToken,
            'mfa_token_expires_at' => $tempToken->accessToken->expires_at,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
        ]);
    }

    private function issueTokens(User $user, $request, AuditService $audit, string $deviceName = null)
    {
        $deviceName = $deviceName ?? $request->input('device_name') ?? 'Unknown Device';

        return DB::transaction(function () use ($user, $deviceName, $audit) {
            // Create short-lived access token (2 hours)
            $accessToken = $user->createToken($deviceName, ['*'], now()->addHours(self::ACCESS_TOKEN_TTL_HOURS));

            // Create long-lived refresh token (30 days)
            [$refreshToken, $plainRefreshToken] = RefreshToken::createForUser(
                $user,
                $accessToken->accessToken->id,
                $deviceName,
                self::REFRESH_TOKEN_TTL_DAYS
            );

            $audit->record($user->id, null, 'auth.login', 'user', $user->id);

            return response()->json([
                'token' => $accessToken->plainTextToken,
                'access_token' => $accessToken->plainTextToken,
                'access_token_type' => 'Bearer',
                'access_token_expires_at' => $accessToken->accessToken->expires_at,
                'refresh_token' => $plainRefreshToken,
                'refresh_token_expires_at' => $refreshToken->expires_at,
                'user' => $user,
            ]);
        });
    }
}
