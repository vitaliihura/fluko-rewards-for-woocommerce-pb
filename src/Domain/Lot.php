<?php

declare(strict_types=1);

namespace Fluko\Rewards\Domain;

defined('ABSPATH') || exit;

/**
 * What is left of one credit and until when it can be used.
 */
final class Lot
{
    /**
     * @param int      $id      The journal row of the credit.
     * @param int|null $expires The first moment it cannot be used any more, null for never.
     */
    public function __construct(
        public readonly int $id,
        public readonly string $kind,
        public readonly int $order,
        public readonly int $product,
        public readonly string $note,
        public readonly ?int $expires,
        public int $left = 0,
    ) {}

    public function until(int $expires): self
    {
        return new self($this->id, $this->kind, $this->order, $this->product, $this->note, $expires);
    }
}
