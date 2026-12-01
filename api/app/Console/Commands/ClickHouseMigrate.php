<?php

namespace App\Console\Commands;

use App\ClickHouse\Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ClickHouseMigrate extends Command
{
    protected $signature = 'clickhouse:migrate';

    protected $description = 'Create the ClickHouse database and tables (safe to run repeatedly)';

    public function handle(Client $clickhouse): int
    {
        $database = config()->string('clickhouse.database');
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $database) !== 1) {
            $this->error("\"{$database}\" is not a valid database name.");

            return self::FAILURE;
        }

        $clickhouse->statement("CREATE DATABASE IF NOT EXISTS {$database}", withoutDatabase: true);

        // Plain SQL files, applied in name order. Every statement is
        // CREATE ... IF NOT EXISTS, so there is no migrations table to keep:
        // the same files serve a fresh dev stack, CI and the Raspberry Pi.
        foreach (File::glob(database_path('clickhouse/*.sql')) as $file) {
            foreach ($this->statements(File::get($file)) as $statement) {
                $clickhouse->statement($statement);
            }
            $this->components->info(basename($file));
        }

        return self::SUCCESS;
    }

    /**
     * Splits a file into statements. ClickHouse's HTTP interface runs one
     * statement per request.
     *
     * @return list<string>
     */
    private function statements(string $sql): array
    {
        $withoutComments = (string) preg_replace('/^\s*--.*$/m', '', $sql);

        return array_values(array_filter(array_map(trim(...), explode(';', $withoutComments))));
    }
}
