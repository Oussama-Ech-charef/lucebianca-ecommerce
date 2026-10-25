<?php

namespace App\Services;

final class WhatsAppRecipient
{
    public static function normalize(?string $value): ?string
    {
        if ($value === null || preg_match('/^[+0-9()\s-]+$/D', trim($value)) !== 1) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $value);
        return preg_match('/^[1-9]\d{7,14}$/D', $digits) === 1 && $digits !== '212612345678' ? $digits : null;
    }

    public static function isConfiguredNumber(?string $value): bool
    {
        return self::normalize($value) !== null;
    }
}
