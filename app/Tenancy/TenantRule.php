<?php

namespace App\Tenancy;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/** Validation rules that are always limited to the current tenant (and, for restricted members or while a building is active, to those buildings). */
class TenantRule
{
    public static function exists(string $table, bool $softDeletes = false): Exists
    {
        $rule = Rule::exists($table, 'id')->where('tenant_id', app(CurrentTenant::class)->id());

        // A member limited to some buildings may only refer to records they can see (the model's scopes decide).
        if (app(BuildingAccess::class)->narrows() && ($model = BuildingAccess::modelForTable($table))) {
            $rule->using(fn ($query) => $query->whereIn('id', $model::query()->select('id')));
        }

        return $softDeletes ? $rule->whereNull('deleted_at') : $rule;
    }

    public static function unique(string $table, string $column): Unique
    {
        return Rule::unique($table, $column)->where('tenant_id', app(CurrentTenant::class)->id());
    }
}
