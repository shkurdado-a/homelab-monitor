-- Raw samples, exactly as agents report them.
--
-- ORDER BY is the one decision that is expensive to change later, so it
-- follows the main query: "one metric of one host (and one mount point or
-- container) over a period". Rows of a series sit next to each other on disk
-- and compress well; a chart reads one contiguous range.
CREATE TABLE IF NOT EXISTS metrics
(
    ts     DateTime64(3, 'UTC'),
    host   LowCardinality(String),
    metric LowCardinality(String),
    -- Mount point or container name; empty for host-wide metrics. A real
    -- column because the aggregate below groups by it: averaging "/" (72 %)
    -- with "/boot" (15 %) would produce a number that means nothing.
    target String,
    value  Float64,
    labels Map(LowCardinality(String), String)
)
ENGINE = MergeTree
PARTITION BY toYYYYMM(ts)
ORDER BY (host, metric, target, ts)
TTL toDateTime(ts) + INTERVAL 90 DAY
-- Re-inserting a byte-identical block is ignored. The flush job retries a
-- batch unchanged after a crash, which makes that retry idempotent.
SETTINGS non_replicated_deduplication_window = 1000;

-- One row per series per minute, kept for a year. Aggregate function states,
-- not finished numbers: an average of averages is wrong, a merged avg state
-- is exact.
CREATE TABLE IF NOT EXISTS metrics_1m
(
    minute    DateTime('UTC'),
    host      LowCardinality(String),
    metric    LowCardinality(String),
    target    String,
    avg_state AggregateFunction(avg, Float64),
    max_state AggregateFunction(max, Float64)
)
ENGINE = AggregatingMergeTree
PARTITION BY toYYYYMM(minute)
ORDER BY (host, metric, target, minute)
TTL minute + INTERVAL 1 YEAR;

-- Fills metrics_1m on every insert into metrics. It sees only the inserted
-- block, so one minute may be spread over several rows until a background
-- merge combines them. Readers must therefore always GROUP BY and use the
-- -Merge functions.
CREATE MATERIALIZED VIEW IF NOT EXISTS metrics_1m_mv TO metrics_1m AS
SELECT
    toDateTime(toStartOfMinute(ts), 'UTC') AS minute,
    host,
    metric,
    target,
    avgState(value) AS avg_state,
    maxState(value) AS max_state
FROM metrics
GROUP BY minute, host, metric, target;
