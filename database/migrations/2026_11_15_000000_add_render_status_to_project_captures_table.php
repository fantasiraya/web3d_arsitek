<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_captures', function (Blueprint $table) {
            $table->string('render_status', 20)->nullable()->after('ai_rendered_path');
            $table->unsignedTinyInteger('render_progress')->default(0)->after('render_status');
            $table->text('render_error')->nullable()->after('render_progress');
            $table->unsignedTinyInteger('render_attempts')->default(0)->after('render_error');
            $table->timestamp('render_started_at')->nullable()->after('render_attempts');
            $table->timestamp('render_finished_at')->nullable()->after('render_started_at');
            $table->string('render_inputs_path')->nullable()->after('render_finished_at');

            $table->index(['project_id', 'render_status']);
        });
    }

    public function down(): void
    {
        Schema::table('project_captures', function (Blueprint $table) {
            $table->dropIndex(['project_id', 'render_status']);
            $table->dropColumn([
                'render_status',
                'render_progress',
                'render_error',
                'render_attempts',
                'render_started_at',
                'render_finished_at',
                'render_inputs_path',
            ]);
        });
    }
};
