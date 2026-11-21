<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('huawei_onts', function (Blueprint $table) {
            $table->id();
            $table->string('pon_index', 32);
            $table->unsignedSmallInteger('ont_id');
            $table->string('pon', 32);
            $table->string('description')->nullable();
            $table->string('serial', 32)->nullable();
            $table->string('status', 20);
            $table->string('rx_power', 32)->nullable();
            $table->string('last_activity', 64)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['pon_index', 'ont_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('huawei_onts');
    }
};
