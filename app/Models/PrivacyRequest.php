<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrivacyRequest extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    public const OPEN = 'open';

    public const DONE = 'done';

    public const DECLINED = 'declined';

    protected array $auditMask = ['message', 'response'];

    protected $attributes = ['kind' => 'erasure', 'status' => 'open'];

    protected $fillable = ['person_id', 'user_id', 'kind', 'status', 'message', 'response', 'handled_by', 'handled_at'];

    protected function casts(): array
    {
        return ['handled_at' => 'datetime'];
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }
}
