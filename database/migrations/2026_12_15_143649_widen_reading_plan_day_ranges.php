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
        Schema::table('reading_plans', function (Blueprint $table) {
            $table->unsignedSmallInteger('duration_days')->change();
        });

        Schema::table('reading_plan_days', function (Blueprint $table) {
            $table->unsignedSmallInteger('day_number')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reading_plan_days', function (Blueprint $table) {
            $table->unsignedTinyInteger('day_number')->change();
        });

        Schema::table('reading_plans', function (Blueprint $table) {
            $table->unsignedTinyInteger('duration_days')->change();
        });
    }
};
