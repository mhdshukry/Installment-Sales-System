<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use RobThree\Auth\TwoFactorAuth;

class MfaController extends Controller
{
    private const MFA_ISSUER = 'Installment365 ERP';
    private const RECOVERY_CODES_COUNT = 8;

    public function setup(Request $request)
    {
        $user = $request->user();

        if ($user->two_factor_confirmed_at) {
            throw ValidationException::withMessages(['mfa' => 'Two-factor authentication is already enabled.']);
        }

        $tfa = new TwoFactorAuth(self::MFA_ISSUER);
        $secret = $tfa->createSecret();

        // Store secret temporarily (not confirmed yet)
        $user->update(['two_factor_secret' => $secret]);

        $qrCodeDataUri = $tfa->getQRCodeImageAsDataUri(
            $user->email,
            $secret,
            200,
            200
        );

        return response()->json([
            'secret' => $secret,
            'qr_code' => $qrCodeDataUri,
            'recovery_codes' => $this->generateRecoveryCodes(),
        ]);
    }

    public function confirm(Request $request, AuditService $audit)
    {
        $request->validate([
            'code' => 'required|string|size:6',
            'recovery_codes' => 'sometimes|array',
        ]);

        $user = $request->user();

        if ($user->two_factor_confirmed_at) {
            throw ValidationException::withMessages(['mfa' => 'Two-factor authentication is already enabled.']);
        }

        if (! $user->two_factor_secret) {
            throw ValidationException::withMessages(['mfa' => 'MFA setup not initiated.']);
        }

        $tfa = new TwoFactorAuth(self::MFA_ISSUER);
        $valid = $tfa->verifyCode($user->two_factor_secret, $request->input('code'));

        if (! $valid) {
            throw ValidationException::withMessages(['code' => 'Invalid authentication code.']);
        }

        $recoveryCodes = $this->generateRecoveryCodes();

        DB::transaction(function () use ($user, $recoveryCodes, $audit) {
            $user->update([
                'two_factor_confirmed_at' => now(),
                'two_factor_recovery_codes' => json_encode($recoveryCodes),
            ]);

            $audit->record($user->id, null, 'auth.mfa.enable', 'user', $user->id);
        });

        return response()->json([
            'message' => 'Two-factor authentication enabled successfully.',
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    public function disable(Request $request, AuditService $audit)
    {
        $request->validate([
            'password' => 'required|string',
            'code' => 'required_unless:recovery_code,true|string|size:6',
            'recovery_code' => 'sometimes|string',
        ]);

        $user = $request->user();

        if (! $user->two_factor_confirmed_at) {
            throw ValidationException::withMessages(['mfa' => 'Two-factor authentication is not enabled.']);
        }

        // Verify password
        if (! Hash::check($request->input('password'), $user->password)) {
            throw ValidationException::withMessages(['password' => 'Invalid password.']);
        }

        $useRecoveryCode = $request->boolean('recovery_code');
        $valid = false;

        if ($useRecoveryCode) {
            $recoveryCode = $request->input('recovery_code');
            $codes = json_decode($user->two_factor_recovery_codes ?? '[]', true);

            if (in_array($recoveryCode, $codes)) {
                $valid = true;
                // Remove used recovery code
                $codes = array_diff($codes, [$recoveryCode]);
                $user->update(['two_factor_recovery_codes' => json_encode(array_values($codes))]);
            }
        } else {
            $tfa = new TwoFactorAuth(self::MFA_ISSUER);
            $valid = $tfa->verifyCode($user->two_factor_secret, $request->input('code'));
        }

        if (! $valid) {
            throw ValidationException::withMessages(['code' => 'Invalid authentication code or recovery code.']);
        }

        DB::transaction(function () use ($user, $audit) {
            $user->update([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ]);

            // Revoke all tokens to force re-login
            $user->tokens()->delete();

            $audit->record($user->id, null, 'auth.mfa.disable', 'user', $user->id);
        });

        return response()->json(['message' => 'Two-factor authentication disabled.']);
    }

    public function regenerateRecoveryCodes(Request $request, AuditService $audit)
    {
        $request->validate([
            'password' => 'required|string',
            'code' => 'required|string|size:6',
        ]);

        $user = $request->user();

        if (! $user->two_factor_confirmed_at) {
            throw ValidationException::withMessages(['mfa' => 'Two-factor authentication is not enabled.']);
        }

        if (! Hash::check($request->input('password'), $user->password)) {
            throw ValidationException::withMessages(['password' => 'Invalid password.']);
        }

        $tfa = new TwoFactorAuth(self::MFA_ISSUER);
        $valid = $tfa->verifyCode($user->two_factor_secret, $request->input('code'));

        if (! $valid) {
            throw ValidationException::withMessages(['code' => 'Invalid authentication code.']);
        }

        $recoveryCodes = $this->generateRecoveryCodes();

        $user->update(['two_factor_recovery_codes' => json_encode($recoveryCodes)]);

        $audit->record($user->id, null, 'auth.mfa.recovery-regenerate', 'user', $user->id);

        return response()->json(['recovery_codes' => $recoveryCodes]);
    }

    public function status(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'enabled' => (bool) $user->two_factor_confirmed_at,
            'confirmed_at' => $user->two_factor_confirmed_at,
            'recovery_codes_remaining' => $user->two_factor_recovery_codes
                ? count(json_decode($user->two_factor_recovery_codes, true))
                : 0,
        ]);
    }

    private function generateRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES_COUNT; $i++) {
            $codes[] = strtoupper(substr(md5(random_bytes(16)), 0, 10));
        }
        return $codes;
    }
}