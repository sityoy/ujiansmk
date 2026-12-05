<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table): void {
            $table->boolean('exam_period_restricted')->default(false);
        });

        Schema::create('exam_period_students', function (Blueprint $table): void {
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assessment_period_id')->constrained()->cascadeOnDelete();
            $table->primary(['student_id', 'assessment_period_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_period_students');
        Schema::table('students', function (Blueprint $table): void {
            $table->dropColumn('exam_period_restricted');
        });
    }
};
