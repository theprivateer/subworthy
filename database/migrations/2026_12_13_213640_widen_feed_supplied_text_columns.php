<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Text a feed supplies can be any length (a gift link's access token made
 * one post's url about 410 characters), so these are text, not varchar(255).
 * Columns for what a reader types, such as feeds.url, are left as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->text('source_id')->change();
            $table->text('url')->change();
            $table->text('title')->nullable()->change();
        });

        Schema::table('archived_posts', function (Blueprint $table) {
            $table->text('source_id')->change();
        });

        Schema::table('feeds', function (Blueprint $table) {
            $table->text('title')->nullable()->change();
            $table->text('link')->nullable()->change();
        });
    }

    /**
     * Fails on PostgreSQL if any row now holds a value over 255 characters.
     */
    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->string('source_id')->change();
            $table->string('url')->change();
            $table->string('title')->nullable()->change();
        });

        Schema::table('archived_posts', function (Blueprint $table) {
            $table->string('source_id')->change();
        });

        Schema::table('feeds', function (Blueprint $table) {
            $table->string('title')->nullable()->change();
            $table->string('link')->nullable()->change();
        });
    }
};
