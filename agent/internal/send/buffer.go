// Package send delivers reports to the API and keeps them in memory while the
// API is unreachable.
package send

import "sync"

// Buffer is a bounded FIFO of encoded reports. When it is full the oldest
// report is dropped: fresh data matters more than a complete history, and the
// agent must not grow without limit during a long outage.
type Buffer struct {
	mu      sync.Mutex
	items   []item
	max     int
	nextID  uint64
	dropped uint64
	notify  chan struct{}
}

type item struct {
	id   uint64
	body []byte
}

// NewBuffer returns a buffer holding at most max reports.
func NewBuffer(max int) *Buffer {
	return &Buffer{max: max, notify: make(chan struct{}, 1)}
}

// Push appends a report, evicting the oldest one when the buffer is full.
func (b *Buffer) Push(body []byte) {
	b.mu.Lock()
	if len(b.items) >= b.max {
		b.items = b.items[1:]
		b.dropped++
	}
	b.nextID++
	b.items = append(b.items, item{id: b.nextID, body: body})
	b.mu.Unlock()

	select {
	case b.notify <- struct{}{}:
	default: // a wake-up is already pending
	}
}

// Ready is signalled after every Push.
func (b *Buffer) Ready() <-chan struct{} {
	return b.notify
}

// peek returns the oldest report without removing it.
func (b *Buffer) peek() (item, bool) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if len(b.items) == 0 {
		return item{}, false
	}
	return b.items[0], true
}

// remove deletes the report with the given id if it is still the oldest one.
// It may already be gone: Push evicts the head while a send is in flight.
func (b *Buffer) remove(id uint64) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if len(b.items) > 0 && b.items[0].id == id {
		b.items = b.items[1:]
	}
}

// Len is the number of reports waiting to be sent.
func (b *Buffer) Len() int {
	b.mu.Lock()
	defer b.mu.Unlock()
	return len(b.items)
}

// Dropped is the number of reports evicted since start.
func (b *Buffer) Dropped() uint64 {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.dropped
}
