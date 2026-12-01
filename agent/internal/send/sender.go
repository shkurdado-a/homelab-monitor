package send

import (
	"bytes"
	"context"
	"fmt"
	"io"
	"log/slog"
	"math/rand/v2"
	"net/http"
	"strconv"
	"time"
)

const (
	minBackoff = time.Second
	maxBackoff = 5 * time.Minute
)

// Sender drains a Buffer into the API, oldest report first.
type Sender struct {
	URL    string
	Token  string
	Client *http.Client
	Log    *slog.Logger

	// sleep is replaced in tests.
	sleep func(ctx context.Context, d time.Duration)
}

type outcome int

const (
	delivered    outcome = iota // 2xx: done
	rejected                    // the API will never accept this report: drop it
	retry                       // transient failure: keep the report, try later
	unauthorized                // wrong token: retrying fast is pointless
)

// Run sends reports until the context is cancelled. Collecting and sending
// are independent loops, so a hanging API never delays a sample.
func (s *Sender) Run(ctx context.Context, buf *Buffer) {
	for {
		select {
		case <-ctx.Done():
			return
		case <-buf.Ready():
		}
		s.drain(ctx, buf)
	}
}

func (s *Sender) drain(ctx context.Context, buf *Buffer) {
	failures := 0
	for ctx.Err() == nil {
		it, ok := buf.peek()
		if !ok {
			return
		}

		result, retryAfter, err := s.Post(ctx, it.body)
		switch result {
		case delivered:
			buf.remove(it.id)
			failures = 0
			continue
		case rejected:
			// Keeping it would block every report queued behind it forever.
			s.Log.Error("report rejected, dropping it", "error", err)
			buf.remove(it.id)
			failures = 0
			continue
		}

		failures++
		wait := backoff(failures)
		if result == unauthorized {
			wait = maxBackoff
		}
		if retryAfter > wait {
			wait = min(retryAfter, maxBackoff)
		}
		s.Log.Warn("send failed, will retry", "error", err, "retry_in", wait.Round(time.Second), "buffered", buf.Len())
		s.wait(ctx, wait)
	}
}

// Post sends one report and classifies the answer.
func (s *Sender) Post(ctx context.Context, body []byte) (outcome, time.Duration, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, s.URL, bytes.NewReader(body))
	if err != nil {
		return rejected, 0, err
	}
	req.Header.Set("Authorization", "Bearer "+s.Token)
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")

	resp, err := s.Client.Do(req)
	if err != nil {
		return retry, 0, err
	}
	defer resp.Body.Close()
	detail, _ := io.ReadAll(io.LimitReader(resp.Body, 512))

	err = fmt.Errorf("api answered %s: %s", resp.Status, bytes.TrimSpace(detail))
	switch {
	case resp.StatusCode >= 200 && resp.StatusCode < 300:
		return delivered, 0, nil
	case resp.StatusCode == http.StatusUnauthorized || resp.StatusCode == http.StatusForbidden:
		return unauthorized, 0, err
	case resp.StatusCode == http.StatusTooManyRequests:
		// After an outage the buffer is replayed faster than the per-host
		// rate limit allows; the API says when to come back.
		return retry, parseRetryAfter(resp.Header.Get("Retry-After")), err
	case resp.StatusCode >= 500:
		return retry, parseRetryAfter(resp.Header.Get("Retry-After")), err
	case resp.StatusCode == http.StatusRequestTimeout:
		return retry, 0, err
	default:
		// 422 and other 4xx: the payload itself is wrong.
		return rejected, 0, err
	}
}

func (s *Sender) wait(ctx context.Context, d time.Duration) {
	if s.sleep != nil {
		s.sleep(ctx, d)
		return
	}
	timer := time.NewTimer(d)
	defer timer.Stop()
	select {
	case <-ctx.Done():
	case <-timer.C:
	}
}

// backoff doubles from one second up to five minutes, with up to 20% jitter
// so that several agents do not hit a recovering API in the same instant.
func backoff(failures int) time.Duration {
	d := minBackoff
	for i := 1; i < failures && d < maxBackoff; i++ {
		d *= 2
	}
	d = min(d, maxBackoff)
	return d + time.Duration(rand.Int64N(int64(d)/5+1))
}

func parseRetryAfter(value string) time.Duration {
	seconds, err := strconv.Atoi(value)
	if err != nil || seconds < 0 {
		return 0
	}
	return time.Duration(seconds) * time.Second
}
