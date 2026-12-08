<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const MIME = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    public function up(): void
    {
        // An invoice file used to live on the expense itself. It becomes an ordinary library document attached to the
        // expense (category "invoice", staff only); the file stays where it is, only a row points at it.
        $disk = Storage::disk('local');

        DB::table('expenses')->whereNotNull('attachment_path')->orderBy('id')->each(function ($e) use ($disk) {
            $ext = strtolower(pathinfo((string) $e->attachment_name, PATHINFO_EXTENSION));

            DB::table('documents')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $e->tenant_id, 'building_id' => $e->building_id,
                'documentable_type' => 'expense', 'documentable_id' => $e->id,
                'name' => $e->attachment_name ?: basename($e->attachment_path), 'category' => 'invoice', 'visibility' => 'staff',
                'path' => $e->attachment_path, 'original_name' => $e->attachment_name ?: basename($e->attachment_path),
                'mime' => self::MIME[$ext] ?? 'application/octet-stream', 'size' => $disk->exists($e->attachment_path) ? $disk->size($e->attachment_path) : 0,
                'uploaded_by' => $e->created_by, 'created_at' => $e->created_at, 'updated_at' => now(),
            ]);
        });

        Schema::table('expenses', fn (Blueprint $table) => $table->dropColumn(['attachment_path', 'attachment_name']));
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
        });

        // Only the first invoice of an expense fits back into the old single column; the others stay as documents.
        DB::table('documents')->where('documentable_type', 'expense')->where('category', 'invoice')->orderBy('created_at')->each(function ($d) {
            DB::table('expenses')->where('id', $d->documentable_id)->whereNull('attachment_path')
                ->update(['attachment_path' => $d->path, 'attachment_name' => $d->original_name]);
            DB::table('documents')->where('id', $d->id)->delete();
        });
    }
};
