<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_security_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('reset_limit')->default(3);
        });
    }

    public function down(): void
    {
        Schema::table('exam_security_settings', function (Blueprint $table): void {
            $table->dropColumn('reset_limit');
        });
    }
};
