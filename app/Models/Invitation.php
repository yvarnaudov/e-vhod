<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Invitation extends Model
{
    use BelongsToTenant, HasUuids;

    public const VALID_DAYS = 7;

    protected $fillable = ['email', 'role_id', 'token_hash', 'invited_by', 'expires_at', 'accepted_at', 'restricted', 'building_ids'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'accepted_at' => 'datetime', 'restricted' => 'boolean', 'building_ids' => 'array'];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class)->withoutGlobalScopes();
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Creates (or refreshes) a pending invitation and returns it with the plain token on `plain_token`.
     *
     * @param  list<string>|null  $buildingIds  null = the member may work in every building
     */
    public static function issue(string $email, Role $role, ?User $inviter, ?array $buildingIds = null): self
    {
        $token = Str::random(48);

        $invitation = static::firstOrNew(['email' => $email, 'accepted_at' => null]);
        $invitation->fill([
            'role_id' => $role->getKey(),
            'token_hash' => static::hash($token),
            'invited_by' => $inviter?->getKey(),
            'expires_at' => now()->addDays(self::VALID_DAYS),
            'restricted' => $buildingIds !== null,
            'building_ids' => $buildingIds,
        ])->save();

        $invitation->plain_token = $token;

        return $invitation;
    }

    public function isPending(): bool
    {
        return $this->accepted_at === null && $this->expires_at->isFuture();
    }

    public function url(): string
    {
        return route('invitations.show', ['token' => $this->plain_token]);
    }
}
