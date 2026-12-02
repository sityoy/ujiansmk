<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_report_controls', function (Blueprint $table): void {
            $table->string('assessment_type', 16)->primary();
            $table->boolean('grade_entry_enabled')->default(true);
        });
        DB::table('exam_report_controls')->insert(array_map(
            fn (string $type) => ['assessment_type' => $type, 'grade_entry_enabled' => true],
            ['ats', 'aas', 'aat', 'uub', 'other'],
        ));

        Schema::table('assessment_subjects', function (Blueprint $table): void {
            $table->string('report_group', 100)->nullable();
        });

        Schema::create('exam_report_grades', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->decimal('score', 5, 2);
            $table->text('description')->nullable();
            $table->timestamps();
            $table->unique(['assessment_subject_id', 'student_id']);
        });

        Schema::create('exam_report_grade_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_name');
            $table->decimal('previous_score', 5, 2)->nullable();
            $table->decimal('new_score', 5, 2)->nullable();
            $table->decimal('exam_score', 5, 2)->nullable();
            $table->text('previous_description')->nullable();
            $table->text('new_description')->nullable();
            $table->string('reason', 500);
            $table->timestamp('created_at');
            $table->index(['assessment_subject_id', 'student_id', 'id'], 'report_changes_subject_student_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_report_grade_changes');
        Schema::dropIfExists('exam_report_grades');
        Schema::table('assessment_subjects', fn (Blueprint $table) => $table->dropColumn('report_group'));
        Schema::dropIfExists('exam_report_controls');
    }
};
