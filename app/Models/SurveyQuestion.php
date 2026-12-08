<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SurveyQuestion extends Model
{
    use BelongsToTenant, HasUuids;

    public const SINGLE = 'single';

    public const MULTIPLE = 'multiple';

    public const TEXT = 'text';

    protected $fillable = ['survey_id', 'position', 'text', 'type', 'required', 'options'];

    protected function casts(): array
    {
        return ['required' => 'boolean', 'options' => 'array', 'position' => 'integer'];
    }

    public function survey(): BelongsTo
    {
        return $this->belongsTo(Survey::class);
    }

    public function hasOptions(): bool
    {
        return in_array($this->type, [self::SINGLE, self::MULTIPLE], true);
    }

    /** @return list<string> */
    public function optionIds(): array
    {
        return array_column($this->options ?? [], 'id');
    }
}
