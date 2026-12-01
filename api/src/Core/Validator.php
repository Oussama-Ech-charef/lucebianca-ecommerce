<?php

namespace App\Core;

/**
 * Validator — small server-side input validation helper.
 *
 * Satisfies spec 3.1 ("Input validation enforced strictly on every
 * endpoint, server-side, not just client-side"). Returns a per-field
 * error map that controllers turn into a 422 response; validation
 * rules can be reused across endpoints (DRY, single responsibility).
 */
final class Validator
{
    public const BCRYPT_MAX_PASSWORD_BYTES = 72;
    private function __construct()
    {
    }

    /** Accept integers and canonical integer strings, never fractional or boolean values. */
    public static function nonNegativeIntegerBetween(mixed $value, int $minimum, int $maximum): bool
    {
        if (is_int($value)) {
            return $value >= 0 && $value >= $minimum && $value <= $maximum;
        }
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $value) !== 1) {
            return false;
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        return $integer !== false && $integer >= $minimum && $integer <= $maximum;
    }

    /**
     * Validates $data against $rules.
     *
     * Rules format: field => list of rule names, e.g.
     *   ['email' => ['required', 'email'],
     *    'password' => ['required', ['min', 8]]]
     * Supported rules: 'required', 'string', 'email', 'min', 'max_chars'
     * and 'max_bytes' (the last three accept a numeric parameter).
     *
     * @param array<string, mixed>             $data  Field values to check.
     * @param array<string, list<string|array>> $rules Field => rules.
     *
     * @return array<string, string> Field => first error message (empty when valid).
     */
    public static function validate(array $data, array $rules): array
    {
        $errors = [];

        foreach ($rules as $field => $fieldRules) {
            $value = $data[$field] ?? null;

            foreach ($fieldRules as $rule) {
                $name  = is_array($rule) ? (string) $rule[0] : (string) $rule;
                $param = is_array($rule) ? $rule[1] : null;
                $label = ucfirst(str_replace('_', ' ', $field));

                switch ($name) {
                    case 'string':
                        if ($value !== null && !is_string($value)) {
                            $errors[$field] = "{$label} must be a string.";
                        }
                        break;

                    case 'required':
                        if ($value === null || (is_string($value) && trim($value) === '')) {
                            $errors[$field] = "{$label} is required.";
                        }
                        break;

                    case 'email':
                        if ($value !== null && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                            $errors[$field] = "{$label} must be a valid email address.";
                        }
                        break;

                    case 'min':
                        if ($value !== null && strlen((string) $value) < (int) $param) {
                            $errors[$field] = "{$label} must be at least {$param} characters.";
                        }
                        break;

                    case 'max_bytes':
                        if (is_string($value) && strlen($value) > (int) $param) {
                            $errors[$field] = "{$label} must be at most {$param} bytes.";
                        }
                        break;

                    case 'max_chars':
                        if (is_string($value) && mb_strlen($value, 'UTF-8') > (int) $param) {
                            $errors[$field] = "{$label} must be at most {$param} characters.";
                        }
                        break;
                }

                if (isset($errors[$field])) {
                    break; // keep the first error per field
                }
            }
        }

        return $errors;
    }
}
