<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('order_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('sender_id')->constrained('users')->restrictOnDelete();
            $table->string('sender_side', 16);
            $table->text('body');
            $table->uuid('idempotency_key');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            // Stops a retry saving the message twice; also covers the sender_id foreign key.
            $table->unique(['sender_id', 'idempotency_key']);
            $table->index(['order_id', 'id']);
            // Unread counts and read marks of one side.
            $table->index(['order_id', 'sender_side', 'read_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_messages');
    }
};
