<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listening_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key', 64)->unique();
            $table->string('spotify_id', 22)->index();
            $table->string('track_key', 64)->index();
            $table->text('title');
            $table->string('artist', 500);
            $table->dateTime('played_at')->index();
            $table->unsignedInteger('ms_played');
            $table->boolean('skipped')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listening_events');
    }
};
