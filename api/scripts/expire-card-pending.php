<?php

/** Compatibility cron entry point: card-only, same --minutes argument/output. */
declare(strict_types=1);

define('LB_EXPIRY_CARD_ONLY', true);
require __DIR__ . '/expire-unconfirmed-orders.php';
