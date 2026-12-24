<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Helpers\MigrateUtils;
use Laraplate\SAO\Enums\ImportRunStatus;
use Laraplate\SAO\Enums\ImportScope;
use Laraplate\SAO\Enums\SAOTables;

return new class extends Migration
{
    public function up(): void
    {
        $table_name = SAOTables::ImportRuns->value;

        Schema::create($table_name, static function (Blueprint $table) use ($table_name): void {
            $table->id();
            $table->foreignId('binding_id')
                ->constrained(SAOTables::ProjectBindings->value, 'id', "{$table_name}_binding_FK")
                ->cascadeOnDelete();
            $table->enum('scope', ImportScope::values());
            $table->enum('status', ImportRunStatus::values())->default(ImportRunStatus::Running->value);
            $table->string('cursor')->nullable()->comment('The driver next-page cursor to resume from; null means start/exhausted');
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('filtered_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('comment_count')->default(0)->comment('Comments imported for this run history');
            $table->unsignedInteger('attachment_count')->default(0)->comment('Attachments imported for this run history');
            $table->unsignedInteger('pages')->default(0)->comment('Total pages walked across every resume of this run');
            $table->boolean('truncated')->default(false)->comment('The last invocation hit the per-run page cap and stopped short');

            $table->timestamp('failed_at')->nullable()
                ->comment('When the queued import chain stopped on a failure; null while it runs or after a restart');
            $table->string('failure', 500)->nullable()
                ->comment('Why the queued import chain stopped; the run keeps its cursor and a new start resumes it');

            MigrateUtils::timestamps($table, hasCreateUpdate: true, hasSoftDelete: true);

            $table->index(['binding_id', 'scope', 'status'], "{$table_name}_binding_scope_status_IDX");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(SAOTables::ImportRuns->value);
    }
};
