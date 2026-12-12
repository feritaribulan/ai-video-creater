<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('music_track_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type')->default('reel'); // reel | carousel
            $table->string('topic');
            $table->text('brief')->nullable();
            $table->json('options')->nullable();
            $table->string('status')->default('pending');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->text('error')->nullable();
            $table->string('title')->nullable();
            $table->json('script')->nullable();
            $table->text('caption')->nullable();
            $table->json('hashtags')->nullable();
            $table->string('video_path')->nullable();
            $table->string('cover_path')->nullable();
            $table->json('slides')->nullable();
            $table->float('duration')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contents');
    }
};
