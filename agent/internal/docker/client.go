// Package docker is a minimal Docker Engine API client.
//
// The agent needs four read-only calls, so it talks HTTP over the unix socket
// with the standard library instead of pulling in the official SDK and its
// dependency tree.
package docker

import (
	"context"
	"encoding/json"
	"fmt"
	"net"
	"net/http"
	"net/url"
	"sort"
	"strings"
	"sync"
	"time"
)

const (
	labelProject = "com.docker.compose.project"
	labelService = "com.docker.compose.service"

	// statsConcurrency bounds parallel stats calls: each one makes the daemon
	// read cgroup files, and a Raspberry Pi has few cores to spare.
	statsConcurrency = 4
)

// Container is everything the agent reports about one container.
type Container struct {
	ID          string
	Name        string
	Project     string // empty: not part of a compose project
	Service     string
	Image       string
	ImageDigest string // empty: built locally or pinned by digest
	Status      string
	Restarts    int
	StartedAt   *time.Time
	FinishedAt  *time.Time
	// ExitCode is set only for a container that has stopped: zero tells a
	// finished one-shot job from a crash.
	ExitCode *int

	// Usage is nil for containers that are not running and for the first
	// sample of a container (CPU needs two samples).
	Usage *Usage
}

// Usage is resource consumption averaged since the previous sample.
type Usage struct {
	CPUPercent float64
	MemoryMB   float64
}

// Client talks to one Docker daemon and remembers the previous CPU counters
// of every container between calls.
type Client struct {
	http    *http.Client
	baseURL string

	mu      sync.Mutex
	prevCPU map[string]cpuSample // by container ID
	digests map[string]string    // by image ID
}

// New returns a client for the daemon listening on the given unix socket.
func New(socketPath string) *Client {
	transport := &http.Transport{
		DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
			var d net.Dialer
			return d.DialContext(ctx, "unix", socketPath)
		},
		MaxIdleConns: statsConcurrency,
	}
	// The host part is ignored by the dialer; Docker only requires a valid URL.
	return NewWithHTTP(&http.Client{Transport: transport, Timeout: 10 * time.Second}, "http://docker")
}

// NewWithHTTP builds a client on top of an existing HTTP client. Tests use it
// to point the client at a fake daemon.
func NewWithHTTP(c *http.Client, baseURL string) *Client {
	return &Client{
		http:    c,
		baseURL: strings.TrimRight(baseURL, "/"),
		prevCPU: map[string]cpuSample{},
		digests: map[string]string{},
	}
}

// Containers lists all containers, running or not. An error means the daemon
// itself is unreachable; a failure on a single container is tolerated, because
// containers legitimately disappear between the list call and the inspect.
func (c *Client) Containers(ctx context.Context) ([]Container, error) {
	var list []apiListItem
	if err := c.get(ctx, "/containers/json?all=1", &list); err != nil {
		return nil, err
	}

	result := make([]*Container, len(list))
	var wg sync.WaitGroup
	slots := make(chan struct{}, statsConcurrency)
	for i, item := range list {
		wg.Add(1)
		go func() {
			defer wg.Done()
			slots <- struct{}{}
			defer func() { <-slots }()
			result[i] = c.describe(ctx, item)
		}()
	}
	wg.Wait()

	containers := make([]Container, 0, len(result))
	seen := make(map[string]struct{}, len(result))
	for _, ct := range result {
		if ct != nil {
			containers = append(containers, *ct)
			seen[ct.ID] = struct{}{}
		}
	}
	sort.Slice(containers, func(a, b int) bool { return containers[a].Name < containers[b].Name })

	// Forget counters of containers that no longer exist.
	c.mu.Lock()
	for id := range c.prevCPU {
		if _, ok := seen[id]; !ok {
			delete(c.prevCPU, id)
		}
	}
	c.mu.Unlock()

	return containers, nil
}

func (c *Client) describe(ctx context.Context, item apiListItem) *Container {
	var inspect apiInspect
	if err := c.get(ctx, "/containers/"+item.ID+"/json", &inspect); err != nil {
		return nil
	}

	ct := &Container{
		ID:         item.ID,
		Name:       strings.TrimPrefix(inspect.Name, "/"),
		Project:    inspect.Config.Labels[labelProject],
		Service:    inspect.Config.Labels[labelService],
		Image:      inspect.Config.Image,
		Status:     inspect.State.Status,
		Restarts:   inspect.RestartCount,
		StartedAt:  parseTime(inspect.State.StartedAt),
		FinishedAt: parseTime(inspect.State.FinishedAt),
	}
	if inspect.State.Running {
		// A running container's FinishedAt is the end of its previous run.
		ct.FinishedAt = nil
	} else if ct.FinishedAt != nil {
		// A container that was created but never started has no exit code
		// worth reporting; Docker says 0 for it.
		code := inspect.State.ExitCode
		ct.ExitCode = &code
	}
	ct.ImageDigest = c.imageDigest(ctx, inspect.Image, inspect.Config.Image)

	if inspect.State.Running {
		ct.Usage = c.usage(ctx, item.ID)
	} else {
		c.mu.Lock()
		delete(c.prevCPU, item.ID)
		c.mu.Unlock()
	}
	return ct
}

func (c *Client) usage(ctx context.Context, id string) *Usage {
	var stats apiStats
	// one-shot: return the current counters immediately instead of waiting a
	// second to compute a delta. The delta is taken between agent cycles.
	if err := c.get(ctx, "/containers/"+id+"/stats?stream=false&one-shot=true", &stats); err != nil {
		return nil
	}
	cur := cpuSample{
		total:  stats.CPUStats.CPUUsage.TotalUsage,
		system: stats.CPUStats.SystemCPUUsage,
		cpus:   stats.CPUStats.OnlineCPUs,
	}

	c.mu.Lock()
	prev, hadPrev := c.prevCPU[id]
	c.prevCPU[id] = cur
	c.mu.Unlock()

	if !hadPrev {
		return nil
	}
	pct, ok := cpuPercent(prev, cur)
	if !ok {
		return nil
	}
	return &Usage{CPUPercent: pct, MemoryMB: memoryMB(stats.MemoryStats)}
}

// imageDigest returns the registry digest of an image, or "" when it has none.
// Image IDs are content-addressed, so the answer never changes and is cached.
func (c *Client) imageDigest(ctx context.Context, imageID, reference string) string {
	if imageID == "" {
		return ""
	}
	c.mu.Lock()
	digest, ok := c.digests[imageID]
	c.mu.Unlock()
	if ok {
		return digest
	}

	var image apiImage
	if err := c.get(ctx, "/images/"+url.PathEscape(imageID)+"/json", &image); err != nil {
		return ""
	}
	digest = pickDigest(image.RepoDigests, reference)

	c.mu.Lock()
	c.digests[imageID] = digest
	c.mu.Unlock()
	return digest
}

func (c *Client) get(ctx context.Context, path string, out any) error {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, c.baseURL+path, nil)
	if err != nil {
		return err
	}
	resp, err := c.http.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("docker: GET %s: %s", path, resp.Status)
	}
	return json.NewDecoder(resp.Body).Decode(out)
}

// pickDigest chooses the RepoDigests entry ("repo@sha256:...") that belongs to
// the repository the container was started from. An image pulled under two
// names has two entries, and the digests may differ between registries.
func pickDigest(repoDigests []string, reference string) string {
	if len(repoDigests) == 0 {
		return ""
	}
	repo := repository(reference)
	for _, entry := range repoDigests {
		name, digest, ok := strings.Cut(entry, "@")
		if ok && (name == repo || strings.HasSuffix(name, "/"+repo)) {
			return digest
		}
	}
	_, digest, _ := strings.Cut(repoDigests[0], "@")
	return digest
}

// repository strips the tag and digest from an image reference:
// "ghcr.io/owner/app:1.2" -> "ghcr.io/owner/app".
func repository(reference string) string {
	if name, _, ok := strings.Cut(reference, "@"); ok {
		reference = name
	}
	// A colon after the last slash is a tag; before it, a registry port.
	if i := strings.LastIndex(reference, ":"); i > strings.LastIndex(reference, "/") {
		reference = reference[:i]
	}
	return reference
}

// parseTime converts Docker's timestamps; the zero time means "never".
func parseTime(value string) *time.Time {
	t, err := time.Parse(time.RFC3339Nano, value)
	if err != nil || t.Year() <= 1 {
		return nil
	}
	t = t.UTC().Truncate(time.Second)
	return &t
}

type cpuSample struct {
	total  uint64 // nanoseconds of CPU time used by the container
	system uint64 // nanoseconds of CPU time used by the whole host
	cpus   uint32
}

// cpuPercent is the container's share of CPU between two samples, where 100
// means one full core, the same convention as `docker stats`.
func cpuPercent(prev, cur cpuSample) (float64, bool) {
	// Counters go backwards when a container is restarted.
	if cur.total < prev.total || cur.system <= prev.system || cur.cpus == 0 {
		return 0, false
	}
	share := float64(cur.total-prev.total) / float64(cur.system-prev.system)
	return share * float64(cur.cpus) * 100, true
}

// memoryMB reports memory the way `docker stats` does: usage without the page
// cache, which the kernel gives back under pressure.
func memoryMB(m apiMemoryStats) float64 {
	cache := m.Stats["inactive_file"] // cgroup v2
	if v, ok := m.Stats["total_inactive_file"]; ok {
		cache = v // cgroup v1
	}
	used := m.Usage
	if cache < used {
		used -= cache
	}
	return float64(used) / (1024 * 1024)
}

type apiListItem struct {
	ID string `json:"Id"`
}

type apiInspect struct {
	Name         string `json:"Name"`
	Image        string `json:"Image"` // image ID
	RestartCount int    `json:"RestartCount"`
	State        struct {
		Status     string `json:"Status"`
		Running    bool   `json:"Running"`
		StartedAt  string `json:"StartedAt"`
		FinishedAt string `json:"FinishedAt"`
		ExitCode   int    `json:"ExitCode"`
	} `json:"State"`
	Config struct {
		Image  string            `json:"Image"` // reference the container was created from
		Labels map[string]string `json:"Labels"`
	} `json:"Config"`
}

type apiImage struct {
	RepoDigests []string `json:"RepoDigests"`
}

type apiStats struct {
	CPUStats struct {
		CPUUsage struct {
			TotalUsage uint64 `json:"total_usage"`
		} `json:"cpu_usage"`
		SystemCPUUsage uint64 `json:"system_cpu_usage"`
		OnlineCPUs     uint32 `json:"online_cpus"`
	} `json:"cpu_stats"`
	MemoryStats apiMemoryStats `json:"memory_stats"`
}

type apiMemoryStats struct {
	Usage uint64            `json:"usage"`
	Stats map[string]uint64 `json:"stats"`
}
