<?php

declare(strict_types=1);

namespace Fluko\Rewards\Domain;

defined('ABSPATH') || exit;

/**
 * The code of a gift card. Whoever has it can spend the card, so it is long
 * enough that guessing makes no sense: 32 signs in 16 places are 80 bits.
 */
final class CardCode
{
    /** Without I, O, 0 and 1, which look alike on paper. */
    private const SIGNS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const LENGTH = 16;

    public static function create(): string
    {
        $code = '';

        for ($i = 0; $i < self::LENGTH; ++$i) {
            $code .= self::SIGNS[random_int(0, strlen(self::SIGNS) - 1)];
        }

        return $code;
    }

    /**
     * What a person has typed or pasted: any case, with spaces or dashes.
     */
    public static function read(string $typed): string
    {
        return substr((string) preg_replace('/[^A-Z0-9]/', '', strtoupper($typed)), 0, 32);
    }

    public static function show(string $code): string
    {
        return implode('-', str_split($code, 4));
    }

    /**
     * Enough to tell cards apart, useless for spending them.
     */
    public static function mask(string $code): string
    {
        return '****' . substr($code, -4);
    }
}
