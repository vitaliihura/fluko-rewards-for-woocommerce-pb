<?php

declare(strict_types=1);

namespace Fluko\Rewards\Domain;

defined('ABSPATH') || exit;

/**
 * The account holds less than the order wants to spend, usually because
 * another order took the bonuses a moment earlier.
 */
final class NotEnoughBonuses extends \RuntimeException {}
