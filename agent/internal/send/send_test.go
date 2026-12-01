package send

import (
	"context"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"sync"
	"testing"
	"time"
)

func TestBufferDropsOldestWhenFull(t *testing.T) {
	buf := NewBuffer(3)
	for _, body := range []string{"1", "2", "3", "4", "5"} {
		buf.Push([]byte(body))
	}
	if buf.Len() != 3 || buf.Dropped() != 2 {
		t.Fatalf("len=%d dropped=%d, want 3 and 2", buf.Len(), buf.Dropped())
	}
	head, _ := buf.peek()
	if string(head.body) != "3" {
		t.Fatalf("oldest surviving report is %q, want 3", head.body)
	}
}

func TestBufferRemoveIgnoresEvictedItem(t *testing.T) {
	buf := NewBuffer(1)
	buf.Push([]byte("old"))
	inFlight, _ := buf.peek()
	buf.Push([]byte("new")) // evicts "old" while it is being sent

	buf.remove(inFlight.id)

	head, ok := buf.peek()
	if !ok || string(head.body) != "new" {
		t.Fatal("removing an evicted report must not delete its successor")
	}
}

func TestBackoffGrowsAndIsCapped(t *testing.T) {
	previous := time.Duration(0)
	for failures := 1; failures <= 6; failures++ {
		d := backoff(failures)
		base := minBackoff << (failures - 1)
		if d < base || d > base+base/5 {
			t.Fatalf("backoff(%d) = %v, want within [%v, %v]", failures, d, base, base+base/5)
		}
		if d <= previous {
			t.Fatalf("backoff(%d) = %v did not grow past %v", failures, d, previous)
		}
		previous = d
	}
	if d := backoff(50); d < maxBackoff || d > maxBackoff+maxBackoff/5 {
		t.Fatalf("backoff(50) = %v, want capped near %v", d, maxBackoff)
	}
}

// scriptedAPI answers each request with the next status from the script and
// records the bodies it received.
type scriptedAPI struct {
	mu       sync.Mutex
	statuses []int
	headers  map[string]string
	bodies   []string
	auth     string
}

func (a *scriptedAPI) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	a.mu.Lock()
	defer a.mu.Unlock()
	body, _ := io.ReadAll(r.Body)
	a.bodies = append(a.bodies, string(body))
	a.auth = r.Header.Get("Authorization")

	status := http.StatusAccepted
	if len(a.statuses) > 0 {
		status, a.statuses = a.statuses[0], a.statuses[1:]
	}
	if status != http.StatusAccepted {
		for k, v := range a.headers {
			w.Header().Set(k, v)
		}
	}
	w.WriteHeader(status)
}

func newSender(t *testing.T, api *scriptedAPI) (*Sender, *[]time.Duration) {
	t.Helper()
	srv := httptest.NewServer(api)
	t.Cleanup(srv.Close)
	var waits []time.Duration
	return &Sender{
		URL:    srv.URL,
		Token:  "secret",
		Client: srv.Client(),
		Log:    slog.New(slog.NewTextHandler(io.Discard, nil)),
		sleep:  func(_ context.Context, d time.Duration) { waits = append(waits, d) },
	}, &waits
}

func TestDrainDeliversInOrder(t *testing.T) {
	api := &scriptedAPI{}
	sender, waits := newSender(t, api)
	buf := NewBuffer(10)
	buf.Push([]byte("a"))
	buf.Push([]byte("b"))

	sender.drain(context.Background(), buf)

	if buf.Len() != 0 || len(api.bodies) != 2 || api.bodies[0] != "a" || api.bodies[1] != "b" {
		t.Fatalf("bodies=%v left=%d", api.bodies, buf.Len())
	}
	if api.auth != "Bearer secret" {
		t.Fatalf("Authorization = %q", api.auth)
	}
	if len(*waits) != 0 {
		t.Fatalf("no waiting expected, got %v", *waits)
	}
}

func TestDrainRetriesTransientErrorsWithoutLosingTheReport(t *testing.T) {
	api := &scriptedAPI{statuses: []int{500, 503}}
	sender, waits := newSender(t, api)
	buf := NewBuffer(10)
	buf.Push([]byte("a"))

	sender.drain(context.Background(), buf)

	if buf.Len() != 0 || len(api.bodies) != 3 {
		t.Fatalf("want 3 attempts and an empty buffer, got %d attempts, %d left", len(api.bodies), buf.Len())
	}
	if len(*waits) != 2 || (*waits)[1] <= (*waits)[0] {
		t.Fatalf("want two growing pauses, got %v", *waits)
	}
}

func TestDrainHonoursRetryAfterOnRateLimit(t *testing.T) {
	api := &scriptedAPI{statuses: []int{429}, headers: map[string]string{"Retry-After": "42"}}
	sender, waits := newSender(t, api)
	buf := NewBuffer(10)
	buf.Push([]byte("a"))

	sender.drain(context.Background(), buf)

	if len(*waits) != 1 || (*waits)[0] != 42*time.Second {
		t.Fatalf("want one 42s pause, got %v", *waits)
	}
	if buf.Len() != 0 {
		t.Fatal("the report must be delivered after the pause")
	}
}

func TestDrainDropsRejectedReportAndContinues(t *testing.T) {
	api := &scriptedAPI{statuses: []int{422}}
	sender, waits := newSender(t, api)
	buf := NewBuffer(10)
	buf.Push([]byte("broken"))
	buf.Push([]byte("fine"))

	sender.drain(context.Background(), buf)

	if buf.Len() != 0 || len(api.bodies) != 2 || api.bodies[1] != "fine" {
		t.Fatalf("a rejected report must not block the queue: bodies=%v left=%d", api.bodies, buf.Len())
	}
	if len(*waits) != 0 {
		t.Fatalf("a rejected report must not be retried, got pauses %v", *waits)
	}
}

func TestDrainBacksOffFullyOnBadToken(t *testing.T) {
	api := &scriptedAPI{statuses: []int{401}}
	sender, waits := newSender(t, api)
	buf := NewBuffer(10)
	buf.Push([]byte("a"))

	sender.drain(context.Background(), buf)

	if len(*waits) != 1 || (*waits)[0] != maxBackoff {
		t.Fatalf("want one pause of %v, got %v", maxBackoff, *waits)
	}
}

func TestDrainStopsWhenCancelled(t *testing.T) {
	api := &scriptedAPI{statuses: []int{500, 500, 500, 500}}
	sender, _ := newSender(t, api)
	ctx, cancel := context.WithCancel(context.Background())
	sender.sleep = func(context.Context, time.Duration) { cancel() }
	buf := NewBuffer(10)
	buf.Push([]byte("a"))

	sender.drain(ctx, buf)

	if buf.Len() != 1 {
		t.Fatal("an undelivered report must stay in the buffer")
	}
}
