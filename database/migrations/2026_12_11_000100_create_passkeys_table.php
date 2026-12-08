<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A user's passkeys: user-level like the password and two-factor sign-in, so there is no tenant_id.
        Schema::create('passkeys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // SHA-256 of the credential id: ids can be long, the hash is what is looked up and kept unique.
            $table->char('credential_hash', 64)->unique();
            // The credential record (public key, signature counter, transports, flags) as webauthn-lib serializes it.
            $table->json('credential');
            // Which password manager or device made it (a hint for the list only, never for security decisions).
            $table->uuid('aaguid')->nullable();
            $table->boolean('backed_up')->default(false);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');
    }
};
