<?php

declare(strict_types=1);

namespace Fluko\Rewards\Domain;

defined('ABSPATH') || exit;

/**
 * Reads a table with an email and a number of bonuses in each line, saved
 * from any spreadsheet: with commas, semicolons or tabs, with or without a
 * line of column names.
 */
final class BalanceFile
{
    private const EMAIL = ['email', 'e-mail', 'e-mail address', 'email address', 'customer email', 'billing email', 'user_email', 'user email', 'customer_email', 'billing_email'];
    private const AMOUNT = ['balance', 'amount', 'bonus', 'bonuses', 'points', 'sum'];

    /**
     * @return list<array{line: int, email: string, units: int|null}>|null Null units are not a number. Null instead of the list when this is not such a table.
     */
    public static function read(string $content): ?array
    {
        $content = self::text($content);

        if ($content === null) {
            return null;
        }

        $lines = preg_split('/\r\n|\n|\r/', $content);
        $rows = [];
        $columns = null;
        $delimiter = ',';

        foreach ($lines === false ? [] : $lines as $index => $line) {
            if (trim($line, " \t,;") === '') {
                continue;
            }

            if ($columns === null) {
                $delimiter = self::delimiter($line);
                $cells = self::cells($line, $delimiter);
                $columns = self::columns($cells);

                if ($columns !== null) {
                    continue;
                }

                // No names: the email comes first, the number after it.
                if (! str_contains($cells[0] ?? '', '@') || count($cells) < 2) {
                    return null;
                }

                $columns = [0, 1];
            }

            $cells = self::cells($line, $delimiter);
            $rows[] = [
                'line' => $index + 1,
                'email' => strtolower(ltrim($cells[$columns[0]] ?? '', "'")),
                'units' => self::units($cells[$columns[1]] ?? ''),
            ];
        }

        return $columns === null ? null : $rows;
    }

    /**
     * A value for a cell. A spreadsheet would run a name like "=1+1" as a
     * formula.
     */
    public static function cell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value;
    }

    private static function text(string $content): ?string
    {
        if (str_starts_with($content, "\xFF\xFE")) {
            $content = mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE');
        }

        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        // An Excel workbook or a picture under the name of a table.
        return str_contains($content, "\0") ? null : $content;
    }

    private static function delimiter(string $line): string
    {
        $best = ',';

        foreach ([';', "\t"] as $candidate) {
            if (substr_count($line, $candidate) > substr_count($line, $best)) {
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * @return list<string>
     */
    private static function cells(string $line, string $delimiter): array
    {
        return array_map(static fn(?string $cell): string => trim((string) $cell), str_getcsv($line, $delimiter, '"', ''));
    }

    /**
     * @param list<string> $cells
     *
     * @return array{0: int, 1: int}|null
     */
    private static function columns(array $cells): ?array
    {
        $names = array_map(strtolower(...), $cells);
        $email = array_key_first(array_intersect($names, self::EMAIL));
        $amount = array_key_first(array_intersect($names, self::AMOUNT));

        return $email === null || $amount === null ? null : [$email, $amount];
    }

    private static function units(string $cell): ?int
    {
        $cell = ltrim($cell, "'");
        $minus = str_starts_with($cell, '-');
        $cell = $minus ? substr($cell, 1) : $cell;

        // "1,000" is a thousand in one country and one in another. Money is
        // no place for a guess.
        if (preg_match('/^\d{1,3},\d{3}$/', $cell) === 1) {
            return null;
        }

        $units = Amount::fromInput($cell);

        return $units === null || ! $minus ? $units : -$units;
    }
}
