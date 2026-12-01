<?php

namespace App\Services;

use App\Core\ValidationException;
use App\Core\Validator;

/** Opaque pagination position: creation timestamp plus deterministic ID tie-breaker. */
final class ReviewCursor
{
    public static function encode(string $createdAt, int $id): string
    {
        return rtrim(strtr(base64_encode($createdAt . '|' . $id), '+/', '-_'), '=');
    }

    /** @return array{created_at: string, id: int} */
    public static function decode(string $cursor): array
    {
        if (strlen($cursor) > 128 || preg_match('/\A[A-Za-z0-9_-]+\z/D', $cursor) !== 1) {
            throw new ValidationException(['before' => 'Invalid review cursor.']);
        }
        $raw = base64_decode(strtr($cursor, '-_', '+/') . str_repeat('=', (4 - strlen($cursor) % 4) % 4), true);
        $parts = is_string($raw) ? explode('|', $raw) : [];
        $date = count($parts) === 2 ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $parts[0]) : false;
        if ($date === false || $date->format('Y-m-d H:i:s') !== $parts[0]
            || !Validator::nonNegativeIntegerBetween($parts[1], 1, PHP_INT_MAX)) {
            throw new ValidationException(['before' => 'Invalid review cursor.']);
        }
        return ['created_at' => $parts[0], 'id' => (int) $parts[1]];
    }
}
