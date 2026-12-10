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
        if (Schema::hasColumn(SAOTables::ProjectBindings->value, 'issues_synced_until')) {
            return;
        }

        Schema::table(SAOTables::ProjectBindings->value, static function (Blueprint $table): void {
            $table->timestamp('issues_synced_until')->nullable()
                ->comment('Poll watermark: the start of the last inbound issue poll that walked every page; the next poll asks only for issues updated since');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn(SAOTables::ProjectBindings->value, 'issues_synced_until')) {
            return;
        }

        Schema::table(SAOTables::ProjectBindings->value, static function (Blueprint $table): void {
            $table->dropColumn('issues_synced_until');
        });
    }
};
