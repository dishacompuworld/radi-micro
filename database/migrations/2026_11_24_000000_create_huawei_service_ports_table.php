<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('huawei_service_ports', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('service_port_id')->unique();
            $table->string('pon', 32);
            $table->string('pon_index', 32)->nullable();
            $table->unsignedSmallInteger('ont_id');
            $table->string('flow_type', 32);
            $table->integer('vlan');
            $table->string('user_vlan', 32);
            $table->string('tag_transform', 64);
            $table->text('description')->nullable();
            $table->string('admin_status', 32);
            $table->integer('admin_status_code')->nullable();
            $table->string('oper_status', 32);
            $table->string('status', 32);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('huawei_service_ports');
    }
};
