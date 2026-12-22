<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class PeopleFilter
{
    public static function from(Request $request): array
    {
        $roles = array_values(array_unique(array_filter(
            array_map('trim', explode(',', (string) $request->query('roles', ''))),
            fn (string $role): bool => preg_match('/^[a-z_]+$/', $role) === 1,
        )));
        $id = fn (string $key): ?int => ctype_digit((string) $request->query($key, '')) && (int) $request->query($key) > 0 ? (int) $request->query($key) : null;

        return ['roles' => $roles, 'unit_id' => $id('unit_id'), 'department_id' => $id('department_id')];
    }

    public static function apply(Builder $query, array $filters): Builder
    {
        $table = $query->getModel()->getTable();

        return $query
            ->when(!empty($filters['roles']), fn (Builder $q) => $q->whereHas('roles', fn ($roles) => $roles->whereIn('name', $filters['roles'])))
            ->when(!empty($filters['unit_id']), fn (Builder $q) => $q->where("{$table}.unit_id", $filters['unit_id']))
            ->when(!empty($filters['department_id']), fn (Builder $q) => $q->where("{$table}.department_id", $filters['department_id']));
    }
}
