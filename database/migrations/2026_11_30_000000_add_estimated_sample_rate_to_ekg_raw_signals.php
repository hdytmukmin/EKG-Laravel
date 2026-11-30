<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ekg_raw_signals', function (Blueprint $table) {
            $table->decimal('estimated_sample_rate', 10, 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ekg_raw_signals', function (Blueprint $table) {
            $table->dropColumn('estimated_sample_rate');
        });
    }
};
