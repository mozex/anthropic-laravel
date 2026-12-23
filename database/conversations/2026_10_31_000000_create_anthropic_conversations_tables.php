<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The long names are given, with the connection's prefix in them: the ones Laravel makes leave a prefix little or
        // no room in MySQL's 64 characters.
        $prefix = Schema::getConnection()->getTablePrefix();

        Schema::create('anthropic_conversations', function (Blueprint $table) use ($prefix) {
            $table->id();
            // Owners with UUID or ULID keys: nullableUuidMorphs() or nullableUlidMorphs() instead, with the same arguments.
            $table->nullableMorphs('owner', $prefix.'anthropic_conversations_owner_index');
            $table->string('anthropic_connection')->nullable();
            $table->string('mode', 16)->default('replay');
            // The thread's fields and how its next turn is sent, as JSON text: never a json column, whose database can
            // reorder the keys, and a request whose bytes change misses the prompt cache.
            $table->longText('state');
            $table->unsignedInteger('turn')->default(0);
            // No foreign key: SQL Server refuses one that sets itself null; pruning clears it instead.
            $table->unsignedBigInteger('forked_from_id')->nullable()->index();
            $table->unsignedInteger('forked_at')->nullable();
            $table->timestamps();
            $table->index('updated_at');
        });

        Schema::create('anthropic_conversation_messages', function (Blueprint $table) use ($prefix) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('anthropic_conversations', indexName: $prefix.'anthropic_messages_conversation_foreign')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('role', 16);
            // The message's content and a reply's response around it, as the exact JSON text the API takes back.
            $table->longText('content');
            // The message's other keys, such as a system message's clear_at.
            $table->longText('extra')->nullable();
            $table->longText('response')->nullable();
            $table->boolean('partial')->default(false);
            $table->string('response_id')->nullable();
            $table->string('model')->nullable();
            $table->string('stop_reason')->nullable();
            $table->unsignedInteger('turn');
            $table->timestamp('created_at')->nullable();
            $table->unique(['conversation_id', 'position'], $prefix.'anthropic_messages_position_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('anthropic_conversation_messages');
        Schema::dropIfExists('anthropic_conversations');
    }
};
