<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BankImportBatch extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['bank_account_id', 'filename', 'format', 'imported_by', 'rows_total', 'rows_new', 'rows_duplicate', 'rows_error'];
}
