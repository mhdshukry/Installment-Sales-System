<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;
use Illuminate\Translation\PotentiallyTranslatedString;
use Illuminate\Support\Facades\Config;

class PasswordComplexity implements Rule
{
    public function __construct(
        private ?bool $requireUppercase = null,
        private ?bool $requireLowercase = null,
        private ?bool $requireNumber = null,
        private ?bool $requireSpecialChar = null,
        private ?int $minLength = null
    ) {}

    public function passes($attribute, $value): bool
    {
        if (!is_string($value)) {
            return false;
        }

        $config = Config::get('password_policy', []);

        $minLength = $this->minLength ?? $config['min_length'] ?? 8;
        $maxLength = $config['max_length'] ?? 255;
        $requireUppercase = $this->requireUppercase ?? $config['require_uppercase'] ?? true;
        $requireLowercase = $this->requireLowercase ?? $config['require_lowercase'] ?? true;
        $requireNumber = $this->requireNumber ?? $config['require_number'] ?? true;
        $requireSpecialChar = $this->requireSpecialChar ?? $config['require_special_char'] ?? true;
        $preventCommonPatterns = $config['prevent_common_patterns'] ?? true;

        if (strlen($value) < $minLength) {
            return false;
        }

        if (strlen($value) > $maxLength) {
            return false;
        }

        if ($requireUppercase && !preg_match('/[A-Z]/', $value)) {
            return false;
        }

        if ($requireLowercase && !preg_match('/[a-z]/', $value)) {
            return false;
        }

        if ($requireNumber && !preg_match('/\d/', $value)) {
            return false;
        }

        if ($requireSpecialChar && !preg_match('/[^A-Za-z0-9]/', $value)) {
            return false;
        }

        if ($preventCommonPatterns && $this->isCommonPattern($value)) {
            return false;
        }

        return true;
    }

    private function isCommonPattern(string $password): bool
    {
        // Sequential characters (abc, 123, qwerty)
        if (preg_match('/(?:abc|bcd|cde|def|efg|fgh|ghi|hij|ijk|jkl|klm|lmn|mno|nop|opq|pqr|qrs|rst|stu|tuv|uvw|vwx|wxy|xyz|012|123|234|345|456|567|678|789|qwerty|asdfgh|zxcvbn)/i', $password)) {
            return true;
        }

        // Repeated characters (aaa, 111)
        if (preg_match('/(.)\1{2,}/', $password)) {
            return true;
        }

        // Common passwords (basic check)
        $common = [
            'password', 'password123', 'admin123', 'welcome', 'letmein',
            'monkey', 'dragon', 'master', 'hello', 'freedom', 'whatever',
            'qazwsx', 'zaq1zaq1', 'trustno1', 'jordan23', 'harley',
            'iloveyou', 'sunshine', 'princess', 'football', 'baseball',
            'superman', 'batman', 'starwars', 'whatever', 'shadow',
        ];

        return in_array(strtolower($password), $common);
    }

    public function message(): PotentiallyTranslatedString
    {
        $config = Config::get('password_policy', []);
        $requirements = [];

        $minLength = $this->minLength ?? $config['min_length'] ?? 8;

        if ($minLength > 0) {
            $requirements[] = "at least {$minLength} characters";
        }
        if ($this->requireUppercase ?? $config['require_uppercase'] ?? true) {
            $requirements[] = 'one uppercase letter';
        }
        if ($this->requireLowercase ?? $config['require_lowercase'] ?? true) {
            $requirements[] = 'one lowercase letter';
        }
        if ($this->requireNumber ?? $config['require_number'] ?? true) {
            $requirements[] = 'one number';
        }
        if ($this->requireSpecialChar ?? $config['require_special_char'] ?? true) {
            $requirements[] = 'one special character (!@#$%^&*)';
        }

        return 'The :attribute must contain ' . implode(', ', $requirements) . ' and cannot be a common pattern.';
    }
}