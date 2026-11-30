<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Workbench\App\Models\User;

return new class extends Migration
{
    public function up(): void
    {
        $uuid = User::usesUuidKeys();

        // With UUID keys (FILAMENT_ACTIVITY_LOG_PLUS_TEST_USER_KEY=uuid) testbench's integer users table is replaced.
        if ($uuid) {
            Schema::dropIfExists('users');
        }

        // testbench ships its own `users` migration (the workbench build runs it first).
        if (!Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) use ($uuid): void {
                $uuid ? $table->uuid('id')->primary() : $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('password');
                $table->rememberToken();
                $table->timestamps();
            });
        }

        // `order` and `noindex` have DATABASE DEFAULTS, which is what makes the phantom
        // changes of `logOnlyDirty` possible.
        Schema::create('articles', function (Blueprint $table): void {
            $table->id();
            $table->json('title')->nullable();
            $table->string('slug')->nullable();
            $table->text('body')->nullable();
            $table->integer('order')->default(0);
            $table->boolean('noindex')->default(false);
            $table->string('secret')->nullable();
            $table->string('path')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->timestamps();
        });

        Schema::create('translatable_articles', function (Blueprint $table): void {
            $table->id();
            $table->json('title')->nullable();
            $table->string('slug')->nullable();
            $table->integer('order')->default(0);
            $table->timestamps();
        });

        Schema::create('soft_articles', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('article_tag', function (Blueprint $table): void {
            $table->foreignId('article_id');
            $table->foreignId('tag_id');
        });

        // A record with a UUID key, logged next to the integer-keyed ones.
        Schema::create('documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('title')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });

        Schema::create('attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('article_id');
            $table->string('name');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['documents', 'soft_articles', 'attachments', 'article_tag', 'tags', 'translatable_articles', 'articles', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
