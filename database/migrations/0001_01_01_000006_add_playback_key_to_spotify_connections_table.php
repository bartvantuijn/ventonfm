<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spotify_connections', function (Blueprint $table): void {
            $table->string('playback_key', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('spotify_connections', function (Blueprint $table): void {
            $table->dropColumn('playback_key');
        });
    }
};
