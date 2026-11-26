<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Hash;
use Illuminate\Translation\PotentiallyTranslatedString;
use Illuminate\Validation\Rules\Password;

class AccountPassword implements ValidationRule
{
    public const MAX_BYTES = 72;

    public const ERROR = 'Use a valid text password of at most 72 bytes, without null characters.';

    public static function accepts(#[\SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= self::MAX_BYTES
            && ! str_contains($value, "\0") && mb_check_encoding($value, 'UTF-8');
    }

    public static function matches(#[\SensitiveParameter] mixed $value, string $hash): bool
    {
        return self::accepts($value) && Hash::check($value, $hash);
    }

    public static function creation(int $minimum = 10, bool $confirmed = true): array
    {
        return ['bail', 'required', 'string', new self, Password::min($minimum), ...($confirmed ? ['confirmed'] : [])];
    }

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::accepts($value)) {
            $fail(self::ERROR);
        }
    }
}
