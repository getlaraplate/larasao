<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\SAO\Enums\SAOTables;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn(SAOTables::ImportRuns->value, 'failed_at')) {
            return;
        }

        Schema::table(SAOTables::ImportRuns->value, static function (Blueprint $table): void {
            $table->timestamp('failed_at')->nullable()
                ->comment('When the queued import chain stopped on a failure; null while it runs or after a restart');
            $table->string('failure', 500)->nullable()
                ->comment('Why the queued import chain stopped; the run keeps its cursor and a new start resumes it');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn(SAOTables::ImportRuns->value, 'failed_at')) {
            return;
        }

        Schema::table(SAOTables::ImportRuns->value, static function (Blueprint $table): void {
            $table->dropColumn(['failed_at', 'failure']);
        });
    }
};
