package update

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"time"
)

// Command is one request from the API.
type Command struct {
	ID          string `json:"id"`
	Type        string `json:"type"` // "update" or "rollback"
	ContainerID string `json:"container_id"`
}

// Poller asks the API for commands and executes them one at a time: two
// updates running at once would compete for the same daemon and disk.
type Poller struct {
	URL      string // .../api/v1/agent/commands
	Token    string
	Client   *http.Client
	Executor *Executor
	Interval time.Duration
	Log      *slog.Logger
}

// Run polls until the context is cancelled.
func (p *Poller) Run(ctx context.Context) {
	ticker := time.NewTicker(p.Interval)
	defer ticker.Stop()
	failing := false
	for {
		commands, err := p.fetch(ctx)
		switch {
		case err != nil && !failing && ctx.Err() == nil:
			// The report sender already logs an unreachable API in detail.
			p.Log.Warn("cannot fetch commands", "error", err)
			failing = true
		case err == nil:
			failing = false
		}
		for _, cmd := range commands {
			p.execute(ctx, cmd)
		}

		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}

func (p *Poller) execute(ctx context.Context, cmd Command) {
	p.Log.Info("command received", "id", cmd.ID, "type", cmd.Type, "container", cmd.ContainerID)

	var output string
	var err error
	switch cmd.Type {
	case "update":
		output, err = p.Executor.Update(ctx, cmd.ContainerID)
	case "rollback":
		output, err = p.Executor.Rollback(ctx, cmd.ContainerID)
	default:
		err = fmt.Errorf("this agent does not know the command %q", cmd.Type)
	}

	result := map[string]string{"status": "succeeded", "output": output}
	if err != nil {
		result["status"] = "failed"
		result["output"] = output + "error: " + err.Error() + "\n"
		p.Log.Error("command failed", "id", cmd.ID, "error", err)
	} else {
		p.Log.Info("command succeeded", "id", cmd.ID)
	}

	// The API may be the very thing that was just updated: keep trying for
	// a while before giving up on reporting the outcome.
	body, _ := json.Marshal(result)
	for attempt := 0; attempt < 30; attempt++ {
		if p.post(ctx, cmd.ID, body) == nil {
			return
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(10 * time.Second):
		}
	}
	p.Log.Error("could not report the command result", "id", cmd.ID)
}

func (p *Poller) fetch(ctx context.Context) ([]Command, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, p.URL+"/claim", nil)
	if err != nil {
		return nil, err
	}
	resp, err := p.do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	var payload struct {
		Data []Command `json:"data"`
	}
	if err := json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&payload); err != nil {
		return nil, err
	}
	return payload.Data, nil
}

func (p *Poller) post(ctx context.Context, id string, body []byte) error {
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, p.URL+"/"+id+"/result", bytes.NewReader(body))
	if err != nil {
		return err
	}
	req.Header.Set("Content-Type", "application/json")
	resp, err := p.do(req)
	if err != nil {
		return err
	}
	return resp.Body.Close()
}

func (p *Poller) do(req *http.Request) (*http.Response, error) {
	req.Header.Set("Authorization", "Bearer "+p.Token)
	req.Header.Set("Accept", "application/json")
	resp, err := p.Client.Do(req)
	if err != nil {
		return nil, err
	}
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		detail, _ := io.ReadAll(io.LimitReader(resp.Body, 256))
		resp.Body.Close()
		return nil, fmt.Errorf("api answered %s: %s", resp.Status, bytes.TrimSpace(detail))
	}
	return resp, nil
}
