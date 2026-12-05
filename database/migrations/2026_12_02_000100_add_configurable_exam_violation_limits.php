<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_security_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedTinyInteger('violation_limit')->default(3);
        });
        DB::table('exam_security_settings')->insert(['id' => 1, 'violation_limit' => 3]);

        foreach (['exam_attempts', 'trial_attempts'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->unsignedTinyInteger('violation_limit')->default(3);
            });
        }
    }

    public function down(): void
    {
        foreach (['exam_attempts', 'trial_attempts'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('violation_limit');
            });
        }

        Schema::dropIfExists('exam_security_settings');
    }
};
