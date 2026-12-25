<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if (Schema::hasTable('delivery_agents')) {
            if (!Schema::hasColumn('delivery_agents', 'deleted_at')) {
                Schema::table('delivery_agents', function (Blueprint $table) {
                    $table->softDeletes();
                });
            }

            // Normalize empty or whitespace-only nid_number values to NULL before deduplicating.
            if ($driver === 'pgsql') {
                DB::statement('UPDATE delivery_agents SET nid_number = NULLIF(BTRIM(nid_number), \'\') WHERE nid_number IS NOT NULL');
            } else {
                $agentsWithNid = DB::table('delivery_agents')
                    ->whereNotNull('nid_number')
                    ->get(['id', 'nid_number']);

                foreach ($agentsWithNid as $row) {
                    $trimmed = trim((string) $row->nid_number);
                    $normalized = $trimmed === '' ? null : $trimmed;
                    if ($normalized !== $row->nid_number) {
                        DB::table('delivery_agents')
                            ->where('id', $row->id)
                            ->update(['nid_number' => $normalized]);
                    }
                }
            }

            // Safely deduplicate any pre-existing duplicate non-null NIDs while preserving
            // the highest-priority active/approved rider record.
            $duplicateNids = DB::table('delivery_agents')
                ->select('nid_number')
                ->whereNotNull('nid_number')
                ->where('nid_number', '<>', '')
                ->groupBy('nid_number')
                ->havingRaw('COUNT(*) > 1')
                ->pluck('nid_number');

            foreach ($duplicateNids as $dupNid) {
                $rows = DB::table('delivery_agents')
                    ->where('nid_number', $dupNid)
                    ->get(['id', 'deleted_at', 'registration_status', 'is_active'])
                    ->sortBy(function ($row) {
                        $notDeleted = $row->deleted_at === null;
                        $regStatus = strtoupper((string) ($row->registration_status ?? ''));
                        $isActive = (bool) ($row->is_active ?? false);

                        $rank = match (true) {
                            $notDeleted && $regStatus === 'APPROVED' && $isActive => 1,
                            $notDeleted && $regStatus === 'APPROVED' => 2,
                            $notDeleted && $regStatus === 'PENDING' => 3,
                            $notDeleted && $isActive => 4,
                            $notDeleted => 5,
                            default => 6,
                        };

                        return sprintf('%d-%012d', $rank, (int) $row->id);
                    })
                    ->values();

                $loserIds = $rows->slice(1)->pluck('id')->all();
                if (!empty($loserIds)) {
                    DB::table('delivery_agents')
                        ->whereIn('id', $loserIds)
                        ->update(['nid_number' => null]);
                }
            }

            if (in_array($driver, ['pgsql', 'sqlite'], true)) {
                DB::statement(
                    "CREATE UNIQUE INDEX IF NOT EXISTS delivery_agents_nid_number_unique ON delivery_agents (nid_number) WHERE nid_number IS NOT NULL AND nid_number <> ''"
                );
            } else {
                Schema::table('delivery_agents', function (Blueprint $table) {
                    $table->unique('nid_number', 'delivery_agents_nid_number_unique');
                });
            }
        }

        if (Schema::hasTable('rider_earnings') && Schema::hasColumn('rider_earnings', 'delivery_agent_id')) {
            if ($driver === 'pgsql') {
                $constraints = DB::select("
                    SELECT c.conname
                    FROM pg_constraint c
                    JOIN pg_class t ON c.conrelid = t.oid
                    JOIN pg_namespace n ON n.oid = t.relnamespace
                    JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = ANY(c.conkey)
                    WHERE n.nspname = current_schema()
                      AND t.relname = 'rider_earnings'
                      AND c.contype = 'f'
                      AND a.attname = 'delivery_agent_id'
                ");

                foreach ($constraints as $constraint) {
                    $name = str_replace('"', '""', (string) $constraint->conname);
                    DB::statement("ALTER TABLE rider_earnings DROP CONSTRAINT IF EXISTS \"{$name}\"");
                }

                DB::statement('
                    ALTER TABLE rider_earnings
                    ADD CONSTRAINT rider_earnings_delivery_agent_id_foreign
                    FOREIGN KEY (delivery_agent_id)
                    REFERENCES delivery_agents(id)
                    ON DELETE RESTRICT
                ');
            } else {
                try {
                    Schema::table('rider_earnings', function (Blueprint $table) {
                        $table->dropForeign(['delivery_agent_id']);
                    });
                } catch (\Throwable) {
                    // Ignore when constraint name differs on non-PostgreSQL test drivers.
                }

                Schema::table('rider_earnings', function (Blueprint $table) {
                    $table->foreign('delivery_agent_id')
                        ->references('id')
                        ->on('delivery_agents')
                        ->restrictOnDelete();
                });
            }
        }

        if (!Schema::hasTable('sessions')) {
            Schema::create('sessions', function (Blueprint $table) {
                $table->string('id')->primary();
                $table->foreignId('user_id')->nullable()->index();
                $table->string('ip_address', 45)->nullable();
                $table->text('user_agent')->nullable();
                $table->longText('payload');
                $table->integer('last_activity')->index();
            });
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        Schema::dropIfExists('sessions');

        if (Schema::hasTable('rider_earnings') && Schema::hasColumn('rider_earnings', 'delivery_agent_id')) {
            if ($driver === 'pgsql') {
                $constraints = DB::select("
                    SELECT c.conname
                    FROM pg_constraint c
                    JOIN pg_class t ON c.conrelid = t.oid
                    JOIN pg_namespace n ON n.oid = t.relnamespace
                    JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = ANY(c.conkey)
                    WHERE n.nspname = current_schema()
                      AND t.relname = 'rider_earnings'
                      AND c.contype = 'f'
                      AND a.attname = 'delivery_agent_id'
                ");

                foreach ($constraints as $constraint) {
                    $name = str_replace('"', '""', (string) $constraint->conname);
                    DB::statement("ALTER TABLE rider_earnings DROP CONSTRAINT IF EXISTS \"{$name}\"");
                }

                DB::statement('
                    ALTER TABLE rider_earnings
                    ADD CONSTRAINT rider_earnings_delivery_agent_id_foreign
                    FOREIGN KEY (delivery_agent_id)
                    REFERENCES delivery_agents(id)
                    ON DELETE CASCADE
                ');
            } else {
                try {
                    Schema::table('rider_earnings', function (Blueprint $table) {
                        $table->dropForeign(['delivery_agent_id']);
                    });
                } catch (\Throwable) {
                    // Ignore when constraint name differs.
                }

                Schema::table('rider_earnings', function (Blueprint $table) {
                    $table->foreign('delivery_agent_id')
                        ->references('id')
                        ->on('delivery_agents')
                        ->cascadeOnDelete();
                });
            }
        }

        if (Schema::hasTable('delivery_agents')) {
            if (in_array($driver, ['pgsql', 'sqlite'], true)) {
                DB::statement('DROP INDEX IF EXISTS delivery_agents_nid_number_unique');
            } else {
                try {
                    Schema::table('delivery_agents', function (Blueprint $table) {
                        $table->dropUnique('delivery_agents_nid_number_unique');
                    });
                } catch (\Throwable) {
                    // Ignore if index does not exist.
                }
            }

            if (Schema::hasColumn('delivery_agents', 'deleted_at')) {
                Schema::table('delivery_agents', function (Blueprint $table) {
                    $table->dropSoftDeletes();
                });
            }
        }
    }
};
