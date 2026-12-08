<?php

namespace App\Tenancy;

use RuntimeException;

class TenantNotSetException extends RuntimeException
{
    public static function forModel(string $model): self
    {
        return new self("No current tenant is set while querying or creating [{$model}]. Use CurrentTenant::run() or withoutTenancy().");
    }
}
