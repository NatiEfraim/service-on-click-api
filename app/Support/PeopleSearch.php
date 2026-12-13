<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * The people search of the management screens (2026-12-13): a person is found by ANY part of their name or of their
 * numbers, not only by how they start - "ביטון" finds "יניב ביטון", "חיים מססה" finds "נתן חיים מססה", and "98", "0738"
 * or "107" find personal number 99810738. One rule for all the people (/users), the role holders (get-approvers) and
 * the commanders (get-admins):
 *
 *   - every word typed must appear somewhere in the full name, in any order - or, for a word of digits, inside one of
 *     the number columns (the personal number and the ID number);
 *   - or the whole search, its spaces dropped, appears in the full name with its spaces dropped ("נתןחיים");
 *   - % and _ are taken as themselves, not as wildcards;
 *   - the best matches come first: a number that IS the search, then a number or a name that starts with it, then
 *     the rest - each group in id order, so the pages of a long result stay put.
 */
final class PeopleSearch
{
    /** The LIKE escape character: one that means the same to MySQL and to SQLite (a backslash does not). */
    private const ESCAPE = '!';

    /**
     * Narrows the query to the people the search names, and orders them best match first. A blank search changes nothing.
     *
     * @param array<int, string> $numberColumns columns of the query's table (never user input)
     */
    public static function apply(Builder $query, string $search, array $numberColumns = ['personal_number', 'personal_id']): Builder
    {
        $words = self::words($search);

        if ($words === []) {
            return $query;
        }

        $grammar = $query->getQuery()->getGrammar();
        $column = fn (string $name): string => $grammar->wrap($query->getModel()->qualifyColumn($name));
        $like = fn (string $expression): string => "{$expression} LIKE ? ESCAPE '" . self::ESCAPE . "'";

        $name = $column('full_name');
        $squashedName = "REPLACE({$name}, ' ', '')";
        $numbers = array_map($column, $numberColumns);
        $squashed = implode('', $words);

        $query->where(function (Builder $found) use ($words, $squashed, $name, $squashedName, $numbers, $like): void {
            $found->where(function (Builder $everyWord) use ($words, $name, $numbers, $like): void {
                foreach ($words as $word) {
                    $everyWord->where(function (Builder $one) use ($word, $name, $numbers, $like): void {
                        $one->whereRaw($like($name), [self::contains($word)]);

                        if (ctype_digit($word)) {
                            foreach ($numbers as $number) {
                                $one->orWhereRaw($like($number), [self::contains($word)]);
                            }
                        }
                    });
                }
            })->orWhereRaw($like($squashedName), [self::contains($squashed)]);
        });

        if (ctype_digit($squashed) && $numbers !== []) {
            $exact = implode(' OR ', array_map(fn (string $number): string => "{$number} = ?", $numbers));
            $starts = implode(' OR ', array_map($like, $numbers));

            $query->orderByRaw(
                "CASE WHEN {$exact} THEN 0 WHEN {$starts} THEN 1 ELSE 2 END",
                [...array_fill(0, count($numbers), $squashed), ...array_fill(0, count($numbers), self::startsWith($squashed))],
            );
        } else {
            $query->orderByRaw('CASE WHEN ' . $like($squashedName) . ' THEN 0 ELSE 1 END', [self::startsWith($squashed)]);
        }

        return $query->orderBy($query->getModel()->qualifyColumn('id'));
    }

    /** @return array<int, string> the words of a search, whatever the spaces between them */
    public static function words(string $search): array
    {
        return preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function contains(string $text): string
    {
        return '%' . self::escape($text) . '%';
    }

    private static function startsWith(string $text): string
    {
        return self::escape($text) . '%';
    }

    private static function escape(string $text): string
    {
        return str_replace(
            [self::ESCAPE, '%', '_'],
            [self::ESCAPE . self::ESCAPE, self::ESCAPE . '%', self::ESCAPE . '_'],
            $text,
        );
    }
}
