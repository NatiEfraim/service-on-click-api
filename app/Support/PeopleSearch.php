<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

final class PeopleSearch
{
    private const ESCAPE = '!';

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
