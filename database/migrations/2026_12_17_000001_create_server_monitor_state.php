<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_server_monitor', function (Blueprint $table) {
            $table->unsignedBigInteger('server_id')->primary();
            $table->unsignedBigInteger('last_check_at');
            $table->unsignedBigInteger('alerted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_server_monitor');
    }
};
