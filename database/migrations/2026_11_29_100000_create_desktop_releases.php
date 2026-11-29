<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('desktop_releases', function (Blueprint $table) {
            $table->id();
            $table->string('version', 32)->unique();
            $table->text('notes')->nullable();
            $table->string('status', 16)->default('draft')->index();
            $table->string('mode', 16)->default('offer');
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
        });

        Schema::create('desktop_release_artifacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('desktop_release_id')->constrained('desktop_releases')->cascadeOnDelete();
            $table->string('platform', 32);
            $table->string('filename', 200);
            $table->char('sha256', 64)->index();
            $table->unsignedBigInteger('size');
            $table->text('signature');
            $table->timestamps();
            $table->unique(['desktop_release_id', 'platform']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desktop_release_artifacts');
        Schema::dropIfExists('desktop_releases');
    }
};
