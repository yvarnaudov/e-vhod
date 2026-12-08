<?php

namespace App\Models;

use App\Enums\ProxyCertification;
use App\Enums\ProxyForm;
use App\Enums\ProxyKind;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssemblyAttendance extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['assembly_id', 'unit_id', 'ideal_parts_snapshot', 'attendee_person_id', 'proxy_name', 'proxy_kind', 'proxy_form', 'proxy_certification', 'proxy_document', 'arrived_at', 'recorded_by', 'recorded_via', 'identity_verified_at', 'identity_verified_by', 'identity_note'];

    protected function casts(): array
    {
        return [
            'ideal_parts_snapshot' => 'decimal:6', 'arrived_at' => 'datetime', 'identity_verified_at' => 'datetime',
            'proxy_kind' => ProxyKind::class, 'proxy_form' => ProxyForm::class, 'proxy_certification' => ProxyCertification::class,
        ];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'identity_verified_by');
    }

    /** Joined by video conference (the owner from the portal, or marked online by the manager). */
    public function isOnline(): bool
    {
        return $this->recorded_via === 'online';
    }

    public function attendee(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'attendee_person_id');
    }
}
