<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lunar\Core\Database\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->prefix.'locations', function (Blueprint $table) {
            $table->boolean('taxes_pickup_orders')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table($this->prefix.'locations', function (Blueprint $table) {
            $table->dropColumn('taxes_pickup_orders');
        });
    }
};
