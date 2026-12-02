package docker

import (
	"context"
	"fmt"
	"math"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
)

func TestCPUPercent(t *testing.T) {
	tests := []struct {
		name      string
		prev, cur cpuSample
		want      float64
		ok        bool
	}{
		{"half of one core on a 4-core host", cpuSample{100, 1000, 4}, cpuSample{225, 2000, 4}, 50, true},
		{"idle", cpuSample{100, 1000, 4}, cpuSample{100, 2000, 4}, 0, true},
		{"counter reset after a restart", cpuSample{500, 1000, 4}, cpuSample{10, 2000, 4}, 0, false},
		{"no host time elapsed", cpuSample{100, 1000, 4}, cpuSample{200, 1000, 4}, 0, false},
		{"cpu count unknown", cpuSample{100, 1000, 0}, cpuSample{200, 2000, 0}, 0, false},
	}
	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			got, ok := cpuPercent(tt.prev, tt.cur)
			if ok != tt.ok || math.Abs(got-tt.want) > 1e-9 {
				t.Fatalf("cpuPercent() = %v, %v; want %v, %v", got, ok, tt.want, tt.ok)
			}
		})
	}
}

func TestMemoryMB(t *testing.T) {
	const mb = 1024 * 1024
	v2 := apiMemoryStats{Usage: 300 * mb, Stats: map[string]uint64{"inactive_file": 100 * mb}}
	if got := memoryMB(v2); got != 200 {
		t.Errorf("cgroup v2: got %v, want 200", got)
	}
	v1 := apiMemoryStats{Usage: 300 * mb, Stats: map[string]uint64{"total_inactive_file": 50 * mb}}
	if got := memoryMB(v1); got != 250 {
		t.Errorf("cgroup v1: got %v, want 250", got)
	}
	if got := memoryMB(apiMemoryStats{Usage: 10 * mb}); got != 10 {
		t.Errorf("no stats: got %v, want 10", got)
	}
}

func TestPickDigest(t *testing.T) {
	digests := []string{
		"mirror.local/home-assistant/home-assistant@sha256:aaa",
		"ghcr.io/home-assistant/home-assistant@sha256:bbb",
	}
	tests := []struct {
		reference string
		digests   []string
		want      string
	}{
		{"ghcr.io/home-assistant/home-assistant:stable", digests, "sha256:bbb"},
		{"unknown/image:1", digests, "sha256:aaa"},
		{"nginx:1.29", []string{"nginx@sha256:ccc"}, "sha256:ccc"},
		{"redis", []string{"docker.io/library/redis@sha256:ddd"}, "sha256:ddd"},
		{"localhost:5000/app:dev", []string{"localhost:5000/app@sha256:eee"}, "sha256:eee"},
		{"built-locally:latest", nil, ""},
	}
	for _, tt := range tests {
		if got := pickDigest(tt.digests, tt.reference); got != tt.want {
			t.Errorf("pickDigest(%q) = %q, want %q", tt.reference, got, tt.want)
		}
	}
}

func TestParseTime(t *testing.T) {
	if parseTime("0001-01-01T00:00:00Z") != nil {
		t.Error("the zero time must become nil")
	}
	if parseTime("") != nil {
		t.Error("an empty string must become nil")
	}
	got := parseTime("2026-11-12T08:00:00.123456789Z")
	if got == nil || got.Format("2006-01-02T15:04:05Z07:00") != "2026-11-12T08:00:00Z" {
		t.Errorf("got %v", got)
	}
}

// fakeDaemon serves two containers: a running compose service and an exited
// standalone one. CPU counters advance on every stats call.
func fakeDaemon(t *testing.T) *httptest.Server {
	t.Helper()
	var statsCalls atomic.Uint64
	var imageCalls atomic.Uint64

	mux := http.NewServeMux()
	mux.HandleFunc("/containers/json", func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Query().Get("all") != "1" {
			t.Errorf("stopped containers must be listed too: %s", r.URL)
		}
		fmt.Fprint(w, `[{"Id":"aaa111"},{"Id":"bbb222"},{"Id":"gone"}]`)
	})
	mux.HandleFunc("/containers/aaa111/json", func(w http.ResponseWriter, _ *http.Request) {
		fmt.Fprint(w, `{
			"Name": "/homeassistant", "Image": "sha256:img1", "RestartCount": 2,
			"State": {"Status": "running", "Running": true,
			          "StartedAt": "2026-11-12T08:00:00.5Z", "FinishedAt": "2026-11-12T07:59:00Z"},
			"Config": {"Image": "ghcr.io/home-assistant/home-assistant:stable",
			           "Labels": {"com.docker.compose.project": "smarthome", "com.docker.compose.service": "ha"}}
		}`)
	})
	mux.HandleFunc("/containers/bbb222/json", func(w http.ResponseWriter, _ *http.Request) {
		fmt.Fprint(w, `{
			"Name": "/backup", "Image": "sha256:img2", "RestartCount": 0,
			"State": {"Status": "exited", "Running": false,
			          "StartedAt": "2026-11-10T03:00:00Z", "FinishedAt": "2026-11-10T03:05:00Z"},
			"Config": {"Image": "backup:local", "Labels": {}}
		}`)
	})
	mux.HandleFunc("/containers/gone/json", func(w http.ResponseWriter, _ *http.Request) {
		http.Error(w, `{"message":"No such container"}`, http.StatusNotFound)
	})
	mux.HandleFunc("/containers/aaa111/stats", func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Query().Get("one-shot") != "true" || r.URL.Query().Get("stream") != "false" {
			t.Errorf("unexpected stats query: %s", r.URL)
		}
		n := statsCalls.Add(1)
		// Each call: +250ms of container CPU per 1s of host time on 4 cores = 100%.
		fmt.Fprintf(w, `{
			"cpu_stats": {"cpu_usage": {"total_usage": %d}, "system_cpu_usage": %d, "online_cpus": 4},
			"memory_stats": {"usage": 943718400, "stats": {"inactive_file": 83886080}}
		}`, n*250_000_000, n*1_000_000_000)
	})
	mux.HandleFunc("/images/", func(w http.ResponseWriter, r *http.Request) {
		imageCalls.Add(1)
		if strings.Contains(r.URL.Path, "img1") {
			fmt.Fprint(w, `{"RepoDigests": ["ghcr.io/home-assistant/home-assistant@sha256:d1g357"]}`)
			return
		}
		fmt.Fprint(w, `{"RepoDigests": []}`)
	})

	srv := httptest.NewServer(mux)
	t.Cleanup(func() {
		srv.Close()
		if n := imageCalls.Load(); n != 2 {
			t.Errorf("image digests must be cached: %d image calls for 2 images", n)
		}
	})
	return srv
}

func TestContainers(t *testing.T) {
	srv := fakeDaemon(t)
	client := NewWithHTTP(srv.Client(), srv.URL)
	ctx := context.Background()

	first, err := client.Containers(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if len(first) != 2 {
		t.Fatalf("a container that vanished mid-collection must be skipped; got %d containers", len(first))
	}

	backup, ha := first[0], first[1] // sorted by name
	if ha.Name != "homeassistant" || ha.Project != "smarthome" || ha.Service != "ha" {
		t.Errorf("unexpected identity: %+v", ha)
	}
	if ha.Image != "ghcr.io/home-assistant/home-assistant:stable" || ha.ImageDigest != "sha256:d1g357" {
		t.Errorf("unexpected image: %q %q", ha.Image, ha.ImageDigest)
	}
	if ha.Status != "running" || ha.Restarts != 2 || ha.StartedAt == nil {
		t.Errorf("unexpected state: %+v", ha)
	}
	if ha.FinishedAt != nil {
		t.Error("a running container must not report finished_at")
	}
	if ha.Usage != nil {
		t.Error("the first sample has nothing to compare CPU counters with")
	}

	if backup.Name != "backup" || backup.Project != "" || backup.ImageDigest != "" {
		t.Errorf("unexpected standalone container: %+v", backup)
	}
	if backup.Status != "exited" || backup.FinishedAt == nil || backup.Usage != nil {
		t.Errorf("unexpected exited container: %+v", backup)
	}

	second, err := client.Containers(ctx)
	if err != nil {
		t.Fatal(err)
	}
	usage := second[1].Usage
	if usage == nil {
		t.Fatal("the second sample must carry usage")
	}
	if math.Abs(usage.CPUPercent-100) > 1e-6 {
		t.Errorf("cpu = %v, want 100", usage.CPUPercent)
	}
	if math.Abs(usage.MemoryMB-820) > 1e-6 {
		t.Errorf("memory = %v MB, want 820", usage.MemoryMB)
	}
}

func TestContainersDaemonDown(t *testing.T) {
	srv := httptest.NewServer(http.NotFoundHandler())
	srv.Close()
	if _, err := NewWithHTTP(http.DefaultClient, srv.URL).Containers(context.Background()); err == nil {
		t.Fatal("an unreachable daemon must be an error, not an empty list")
	}
}

func TestEnvVersion(t *testing.T) {
	env := []string{"PATH=/usr/bin", "GOSU_VERSION=1.17", "RABBITMQ_VERSION=4.4.1", "PG_VERSION=18.1-1", "PG_MAJOR=18"}
	cases := map[string]string{
		"rabbitmq:4-management-alpine":          "4.4.1",
		"docker.io/library/rabbitmq":            "4.4.1",
		"registry.local:5000/mirror/rabbitmq:4": "4.4.1",
		"rabbitmq@sha256:0123":                  "4.4.1",
		"postgres:18-alpine":                    "18.1-1",
		"ghcr.io/acme/app:stable":               "", // APP_VERSION is not set
		"gosu-wrapper:1":                        "", // GOSU_WRAPPER_VERSION, not GOSU_VERSION
	}
	for reference, want := range cases {
		if got := envVersion(reference, env); got != want {
			t.Errorf("envVersion(%q) = %q, want %q", reference, got, want)
		}
	}
}
