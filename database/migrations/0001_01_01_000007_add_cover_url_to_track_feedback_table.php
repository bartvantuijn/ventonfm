<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('track_feedback', function (Blueprint $table): void {
            $table->text('cover_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('track_feedback', function (Blueprint $table): void {
            $table->dropColumn('cover_url');
        });
    }
};
