<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files people attach to chat messages and SOPs. A file is uploaded first
 * (uploads row + the file in private storage), then the message or SOP
 * keeps a copy of its details in `attachments` (JSON list).
 */
return new class extends Migration
{
    private const TABLES = ['direct_messages', 'general_channel_messages', 'project_messages', 'sops'];

    public function up(): void
    {
        if (!Schema::hasTable('uploads')) {
            Schema::create('uploads', function (Blueprint $table) {
                $table->id();
                $table->string('uuid', 36)->unique();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('name');
                $table->string('mime', 150)->nullable();
                $table->unsignedBigInteger('size');
                $table->string('path');
                $table->timestamps();
            });
        }

        foreach (self::TABLES as $name) {
            if (!Schema::hasColumn($name, 'attachments')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->json('attachments')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('attachments'));
        }
        Schema::dropIfExists('uploads');
    }
};
