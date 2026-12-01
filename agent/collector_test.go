package main

import (
	"encoding/json"
	"strings"
	"testing"
	"time"

	"github.com/shkurdado-a/homelab-monitor/agent/internal/collect"
	"github.com/shkurdado-a/homelab-monitor/agent/internal/docker"
)

func ptr[T any](v T) *T { return &v }

func TestBuildMatchesTheWireFormat(t *testing.T) {
	now := time.Date(2026, 11, 21, 10, 0, 0, 0, time.UTC)
	started := time.Date(2026, 11, 12, 8, 0, 0, 0, time.UTC)
	host := collect.Host{
		OS:             "Debian GNU/Linux 12 (bookworm) arm64",
		UptimeSec:      777600,
		Load:           [3]float64{1.239, 0.98, 0.87},
		CPUPercent:     ptr(31.004),
		CPUTempC:       ptr(61.0),
		MemUsedPercent: ptr(64.0),
		Disks:          []collect.Disk{{Mount: "/", UsedPercent: 72}},
		RebootRequired: true,
	}
	containers := []docker.Container{
		{
			ID: "3f9c2a", Name: "homeassistant", Project: "smarthome", Service: "homeassistant",
			Image: "ghcr.io/home-assistant/home-assistant:stable", ImageDigest: "sha256:abc",
			Status: "running", StartedAt: &started,
			ImageVersion: "2026.11.3", ImageSource: "https://github.com/home-assistant/core",
			Usage: &docker.Usage{CPUPercent: 6.8, MemoryMB: 820},
		},
		{ID: "77aa", Name: "backup", Image: "backup:local", Status: "exited", Restarts: 3},
	}

	pending := []collect.Package{{Name: "curl", Current: "7.88.1-10", New: "7.88.1-11"}, {Name: "libnew1", New: "1.4-2"}}
	got, err := json.MarshalIndent(build(now, host, &pending, containers, true), "", "  ")
	if err != nil {
		t.Fatal(err)
	}

	want := `{
  "collected_at": "2026-11-21T10:00:00Z",
  "metrics": [
    {"name": "cpu.usage_pct", "value": 31},
    {"name": "cpu.temp_c", "value": 61},
    {"name": "mem.used_pct", "value": 64},
    {"name": "disk.used_pct", "value": 72, "labels": {"mount": "/"}},
    {"name": "container.cpu_pct", "value": 6.8, "labels": {"container": "homeassistant", "project": "smarthome"}},
    {"name": "container.mem_mb", "value": 820, "labels": {"container": "homeassistant", "project": "smarthome"}}
  ],
  "state": {
    "os": "Debian GNU/Linux 12 (bookworm) arm64",
    "uptime_sec": 777600,
    "load": [1.24, 0.98, 0.87],
    "pending_updates": 2,
    "packages": [
      {"name": "curl", "current": "7.88.1-10", "new": "7.88.1-11"},
      {"name": "libnew1", "current": "", "new": "1.4-2"}
    ],
    "reboot_required": true,
    "updates_enabled": false,
    "containers": [
      {"id": "3f9c2a", "name": "homeassistant", "project": "smarthome", "service": "homeassistant",
       "image": "ghcr.io/home-assistant/home-assistant:stable", "image_digest": "sha256:abc",
       "status": "running", "restarts": 0, "started_at": "2026-11-12T08:00:00Z", "finished_at": null, "exit_code": null,
       "image_version": "2026.11.3", "image_source": "https://github.com/home-assistant/core",
       "updatable": false, "rollback_available": false},
      {"id": "77aa", "name": "backup", "project": null, "service": null,
       "image": "backup:local", "image_digest": null,
       "status": "exited", "restarts": 3, "started_at": null, "finished_at": null, "exit_code": null,
       "image_version": null, "image_source": null, "updatable": false, "rollback_available": false}
    ]
  }
}`
	assertSameJSON(t, got, []byte(want))
}

func TestBuildWithoutDockerOmitsContainers(t *testing.T) {
	got, _ := json.Marshal(build(time.Now(), collect.Host{}, nil, nil, false))
	if strings.Contains(string(got), `"containers"`) {
		t.Fatalf("an unreachable Docker must not look like zero containers: %s", got)
	}
	if !strings.Contains(string(got), `"pending_updates":null`) {
		t.Fatalf("unknown update count must be null: %s", got)
	}
	if !strings.Contains(string(got), `"metrics":[]`) {
		t.Fatalf("metrics must be an empty array, never null: %s", got)
	}
}

func TestBuildWithDockerAndNoContainersSendsEmptyList(t *testing.T) {
	got, _ := json.Marshal(build(time.Now(), collect.Host{}, nil, nil, true))
	if !strings.Contains(string(got), `"containers":[]`) {
		t.Fatalf("want an empty list, got %s", got)
	}
}

func assertSameJSON(t *testing.T, got, want []byte) {
	t.Helper()
	var g, w any
	if err := json.Unmarshal(got, &g); err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(want, &w); err != nil {
		t.Fatalf("bad expectation: %v", err)
	}
	gs, _ := json.Marshal(g)
	ws, _ := json.Marshal(w)
	if string(gs) != string(ws) {
		t.Fatalf("got\n%s\nwant\n%s", gs, ws)
	}
}
