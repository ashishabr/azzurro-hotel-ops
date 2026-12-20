<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('hotel_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event_id')->unique();
            $table->string('event_type', 80)->index();
            $table->dateTime('occurred_at')->nullable()->index();
            $table->json('payload');
            $table->timestamps();
        });
        Schema::create('hotel_states', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });
        Schema::create('hotel_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 80);
            $table->string('entity_type', 80)->nullable();
            $table->string('entity_id', 120)->nullable();
            $table->json('request_payload')->nullable();
            $table->json('response_payload')->nullable();
            $table->string('result', 30)->default('success');
            $table->timestamps();
            $table->index(['entity_type', 'entity_id']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('hotel_audits');
        Schema::dropIfExists('hotel_states');
        Schema::dropIfExists('hotel_events');
    }
};
