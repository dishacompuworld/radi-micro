<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('huawei_onts', function (Blueprint $table) {
            $table->unsignedSmallInteger('last_down_cause')->nullable()->after('last_activity');
        });
    }

    public function down(): void
    {
        Schema::table('huawei_onts', function (Blueprint $table) {
            $table->dropColumn('last_down_cause');
        });
    }
};
