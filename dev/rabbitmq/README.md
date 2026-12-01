# RabbitMQ topology

```
                         alert.*  host.*  container.*
 api (outbox relay) ──► monitor.events ─────────────────► notifier.alerts ──► notifier
                         (topic)                             │        ▲
                                              nack, no requeue        │ after 30 s
                                                             ▼        │
                                        notifier.retry ──► notifier.alerts.retry
                                         (fanout)            (TTL 30 s, dead-letters back)

                                        notifier.dead ───► notifier.alerts.dead
                                         (fanout)            (after 5 failed attempts)
```

- `monitor.events`: every domain event, routing key = event type.
- `notifier.alerts`: the notifier's inbox. A rejected message is dead-lettered
  to `notifier.retry`.
- `notifier.alerts.retry`: nobody consumes it. Messages sit for 30 seconds,
  expire and are dead-lettered back to `notifier.alerts`. This is a delayed
  retry without a plugin.
- `notifier.alerts.dead`: where the notifier parks a message after five failed
  attempts, for a human to look at.

Changing `definitions.json` affects a running broker only for objects that do
not exist yet; queue arguments are immutable. Delete the queue (or the
`rabbitmq-data` volume in dev) to apply such a change.
