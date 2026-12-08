<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_report_profiles', function (Blueprint $table): void {
            $table->foreignId('student_id')->primary()->constrained()->cascadeOnDelete();
            $table->text('details');
            $table->timestamps();
        });

        Schema::table('midterm_attendance_summaries', function (Blueprint $table): void {
            $table->text('co_curricular')->nullable();
            $table->string('promotion_note')->nullable();
            $table->text('parent_feedback')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('midterm_attendance_summaries', function (Blueprint $table): void {
            $table->dropColumn(['co_curricular', 'promotion_note', 'parent_feedback']);
        });

        Schema::dropIfExists('student_report_profiles');
    }
};
