<?php

namespace App\ClickHouse;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A thin client for ClickHouse's HTTP interface.
 */
class Client
{
    /**
     * Runs a SELECT and returns its rows.
     *
     * Values are passed as query parameters and referenced in SQL as
     * {name:Type}; ClickHouse parses them as data, never as SQL.
     *
     * @param  array<string, scalar>  $params
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $params = []): array
    {
        $response = $this->send($sql.' FORMAT JSON', $params);

        /** @var list<array<string, mixed>> */
        return $response->json('data') ?? [];
    }

    /**
     * Runs a statement that returns nothing (DDL, TRUNCATE).
     *
     * @param  bool  $withoutDatabase  for CREATE DATABASE, which cannot run "inside" the database it creates
     */
    public function statement(string $sql, bool $withoutDatabase = false): void
    {
        $this->send($sql, [], withoutDatabase: $withoutDatabase);
    }

    /**
     * Inserts rows that are already encoded, one JSON object per element.
     *
     * @param  list<string>  $jsonRows
     */
    public function insertJsonRows(string $table, array $jsonRows): void
    {
        if ($jsonRows === []) {
            return;
        }

        // The statement goes into the URL and the data into the body, so the
        // rows are sent to the server as they are, without re-encoding.
        try {
            $response = $this->request()
                ->withQueryParameters([
                    'database' => config()->string('clickhouse.database'),
                    'query' => "INSERT INTO {$table} FORMAT JSONEachRow",
                ])
                ->withBody(implode("\n", $jsonRows), 'application/x-ndjson')
                ->post('/');
        } catch (ConnectionException $e) {
            throw new ClickHouseException('ClickHouse is unreachable: '.$e->getMessage(), previous: $e);
        }

        if ($response->failed()) {
            throw $this->error($response);
        }
    }

    /** @param  array<string, scalar>  $params */
    private function send(string $sql, array $params, bool $withoutDatabase = false): Response
    {
        $query = [];
        if (! $withoutDatabase) {
            $query['database'] = config()->string('clickhouse.database');
        }
        foreach ($params as $name => $value) {
            $query["param_{$name}"] = is_bool($value) ? (int) $value : $value;
        }

        try {
            $response = $this->request()->withQueryParameters($query)->withBody($sql, 'text/plain')->post('/');
        } catch (ConnectionException $e) {
            throw new ClickHouseException('ClickHouse is unreachable: '.$e->getMessage(), previous: $e);
        }

        if ($response->failed()) {
            throw $this->error($response);
        }

        return $response;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(config()->string('clickhouse.url'))
            ->timeout(config()->integer('clickhouse.timeout_sec'))
            ->withHeaders([
                'X-ClickHouse-User' => config()->string('clickhouse.username'),
                'X-ClickHouse-Key' => config()->string('clickhouse.password'),
            ]);
    }

    private function error(Response $response): ClickHouseException
    {
        return new ClickHouseException(sprintf(
            'ClickHouse answered %d: %s',
            $response->status(),
            mb_substr(trim($response->body()), 0, 500),
        ));
    }
}
