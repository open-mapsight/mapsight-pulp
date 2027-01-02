<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function getConnection(): ?string
    {
        return config('pulp-jobs.database.connection');
    }

    public function up(): void
    {
        Schema::create('pulp_job_runs', static function (Blueprint $table): void {
            $table->id();
            $table->string('run_id', 40)->unique();
            $table->string('job', 100);
            $table->string('trigger', 16);
            $table->string('status', 16);
            $table->dateTime('started_at', 3)->comment('UTC');
            $table->dateTime('finished_at', 3)->nullable()->comment('UTC');
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->json('counts')->nullable();
            $table->text('message')->nullable();
            $table->mediumText('output')->nullable();
            $table->index(['job', 'id']);
            $table->index(['status', 'started_at']);
        });

        Schema::create('pulp_job_states', static function (Blueprint $table): void {
            $table->string('job', 100)->primary();
            $table->dateTime('paused_at')->nullable()->comment('UTC');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pulp_job_states');
        Schema::dropIfExists('pulp_job_runs');
    }
};
