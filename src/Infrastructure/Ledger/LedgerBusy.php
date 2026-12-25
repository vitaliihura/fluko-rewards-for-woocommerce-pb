<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Ledger;

defined('ABSPATH') || exit;

/**
 * The database gave the lock on the account to someone else.
 */
final class LedgerBusy extends \RuntimeException {}
