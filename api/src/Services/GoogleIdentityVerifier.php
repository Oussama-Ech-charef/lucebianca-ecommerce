<?php

namespace App\Services;

/** Verifies provider identity before any local account lookup or mutation. */
interface GoogleIdentityVerifier
{
    /** @return array{sub: string, email: string, name: string|null, email_verified: bool} */
    public function verifyIdToken(string $idToken): array;
}
