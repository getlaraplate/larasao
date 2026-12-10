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
        foreach ($this->indexes() as $name => $definition) {
            if (Schema::hasIndex($definition['table'], $name)) {
                continue;
            }

            Schema::table($definition['table'], static function (Blueprint $table) use ($definition, $name): void {
                $table->index($definition['columns'], $name);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->indexes() as $name => $definition) {
            if (! Schema::hasIndex($definition['table'], $name)) {
                continue;
            }

            Schema::table($definition['table'], static function (Blueprint $table) use ($name): void {
                $table->dropIndex($name);
            });
        }
    }

    /**
     * @return array<string, array{table: string, columns: list<string>}> index name => definition
     */
    private function indexes(): array
    {
        return [
            'sao_signal_occurrences_occurred_at_idx' => [
                'table' => SAOTables::SignalOccurrences->value,
                'columns' => ['occurred_at'],
            ],
            'sao_signals_state_ticket_idx' => [
                'table' => SAOTables::Signals->value,
                'columns' => ['state', 'ticket_id'],
            ],
        ];
    }
};
