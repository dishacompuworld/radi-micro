<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('huawei_onts', function (Blueprint $table) {
            $table->string('vendor')->nullable()->after('serial');
            $table->string('model')->nullable()->after('vendor');
            $table->string('firmware_version')->nullable()->after('model');
        });
    }

    public function down(): void
    {
        Schema::table('huawei_onts', function (Blueprint $table) {
            $table->dropColumn(['vendor', 'model', 'firmware_version']);
        });
    }
};
