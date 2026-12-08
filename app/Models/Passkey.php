<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A passkey of one user (user-level, not tenant-owned). The public key lives in `credential`; the private key never leaves the device. */
class Passkey extends Model
{
    use HasUuids;

    protected $fillable = ['name'];

    protected $hidden = ['credential', 'credential_hash'];

    protected function casts(): array
    {
        return [
            'credential' => 'array',
            'backed_up' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The credential id as the browser knows it (unpadded base64url). */
    public function credentialId(): string
    {
        return (string) ($this->credential['publicKeyCredentialId'] ?? '');
    }

    /** @return list<string> */
    public function transports(): array
    {
        return array_values($this->credential['transports'] ?? []);
    }
}
