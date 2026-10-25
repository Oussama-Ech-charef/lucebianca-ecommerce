<?php

namespace App\Core;

/** The reviewed checkout quote differs from the locked current quote. */
final class QuoteChangedException extends \RuntimeException
{
    /** @param array<string, mixed> $quote Public authoritative replacement. */
    public function __construct(public readonly array $quote)
    {
        parent::__construct('Prices or checkout totals changed. Review the updated quote before placing your order.', 409);
    }
}
