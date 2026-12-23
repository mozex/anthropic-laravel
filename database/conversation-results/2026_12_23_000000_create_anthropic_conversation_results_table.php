<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // named with the connection's prefix in them, as the conversations' own tables name theirs
        $prefix = Schema::getConnection()->getTablePrefix();

        // What came of a tool call that ran on, kept until a turn of its conversation takes it.
        Schema::create('anthropic_conversation_results', function (Blueprint $table) use ($prefix) {
            $table->id();
            $table->unsignedBigInteger('conversation_id')->index($prefix.'anthropic_results_conversation_index');
            $table->foreign('conversation_id', $prefix.'anthropic_results_conversation_foreign')->references('id')->on('anthropic_conversations')->cascadeOnDelete();
            $table->string('tool_use_id');
            // The tool_result block, as the exact JSON text the API takes.
            $table->longText('result');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('anthropic_conversation_results');
    }
};
