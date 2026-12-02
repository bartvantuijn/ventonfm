<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('track_feedback', function (Blueprint $table): void {
            $table->id();
            $table->string('track_key', 64)->unique();
            $table->string('spotify_id', 22)->nullable();
            $table->uuid('recording_mbid')->nullable();
            $table->uuid('artist_mbid')->nullable();
            $table->text('title');
            $table->text('artist');
            $table->string('feedback');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('track_feedback');
    }
};
