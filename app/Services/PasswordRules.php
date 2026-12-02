<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class PasswordRules
{
    public static function input(): array
    {
        return ['bail', 'required', 'string', 'max:200', self::safeInput()];
    }

    public static function replacement(): array
    {
        return [...self::input(), 'confirmed', Password::min(8)];
    }

    private static function maximumBytes(): ?int
    {
        if (Hash::getDefaultDriver() !== 'bcrypt') {
            return null;
        }
        $configured = (int) config('hashing.bcrypt.limit');

        return $configured > 0 ? min(72, $configured) : 72;
    }

    private static function safeInput(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }
            if (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8')) {
                $fail('رمز واردشده معتبر نیست.');

                return;
            }
            $limit = self::maximumBytes();
            if ($limit !== null && strlen($value) > $limit) {
                $fail('رمز واردشده بیش از حد طولانی است.');
            }
        };
    }
}
