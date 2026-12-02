<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_report_objective_catalogs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_period_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('grade_level');
            $table->text('objectives');
            $table->timestamps();
            $table->unique(['assessment_period_id', 'subject_id', 'grade_level'], 'exam_report_objective_scope_unique');
        });

        Schema::table('exam_report_grades', function (Blueprint $table): void {
            $table->json('optimal_objectives')->nullable();
            $table->json('support_objectives')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('exam_report_grades', fn (Blueprint $table) => $table->dropColumn(['optimal_objectives', 'support_objectives']));
        Schema::dropIfExists('exam_report_objective_catalogs');
    }
};
