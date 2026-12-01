# Notifier

A separate Laravel application that turns alert events into Telegram
messages. It has its own database and no HTTP side: its only input is a
RabbitMQ queue.

```
monitor.events ──► notifier.alerts ──► notifier:consume ──► Telegram
                                            │
                                processed_events, deliveries
```

## How a message is handled

1. Decode the body. Not JSON, or no `event_id`: move to the dead-letter queue.
2. In one transaction: insert `event_id` into `processed_events` with
   `ON CONFLICT DO NOTHING`. Zero rows inserted means the event was already
   handled: acknowledge and stop.
3. Still inside the transaction, send the message. A failure rolls the claim
   back and rejects the message; the broker returns it after 30 seconds.
4. Commit, record the delivery, acknowledge.
5. After five failed attempts the message is published to the dead-letter
   queue and acknowledged.

The queues and their arguments are described in
[`deploy/rabbitmq/README.md`](../deploy/rabbitmq/README.md).

## Configuration

| Variable | Default | Meaning |
| --- | --- | --- |
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID` | empty | Bot credentials. Without a token, notifications are written to the log |
| `NOTIFIER_CHANNEL` | `telegram` if a token is set, else `log` | Force a channel |
| `NOTIFIER_MAX_ATTEMPTS` | `5` | Attempts before the dead-letter queue |
| `RABBITMQ_*`, `DB_*` | see `config/` | Broker and database |

## Tests

```sh
make test
```

`EventHandlerTest` covers duplicates, retries and giving up against a real
PostgreSQL; `TelegramChannelTest` fakes the Bot API with `Http::fake`.
