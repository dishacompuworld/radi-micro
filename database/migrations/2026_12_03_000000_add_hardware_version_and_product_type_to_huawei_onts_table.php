<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('huawei_onts', function (Blueprint $table) {
            $table->string('hardware_version')->nullable()->after('firmware_version');
            $table->string('product_type')->nullable()->after('hardware_version');
        });
    }

    public function down(): void
    {
        Schema::table('huawei_onts', function (Blueprint $table) {
            $table->dropColumn(['hardware_version', 'product_type']);
        });
    }
};
