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
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('project_id')->constrained();
            $table->foreignId('subscriber_id')->constrained();
            $table->foreignId('alert_rule_id')->constrained();
            $table->json('payload');
            $table->enum('status', ['pending', 'sent', 'failed']);
            $table->timestamps();

            $table->index('project_id');
            $table->index('subscriber_id');
            $table->index('alert_rule_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
