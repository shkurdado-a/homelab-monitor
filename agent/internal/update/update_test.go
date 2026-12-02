package update

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/shkurdado-a/homelab-monitor/agent/internal/docker"
)

// fakeDocker answers Inspect from a map and records nothing else.
type fakeDocker map[string]*docker.Container

func (f fakeDocker) Inspect(_ context.Context, id string) (*docker.Container, error) {
	if ct, ok := f[id]; ok {
		return ct, nil
	}
	return nil, errors.New("no such container")
}

// harness builds an executor whose commands are recorded instead of run.
type harness struct {
	exec    *Executor
	stacks  string
	docker  fakeDocker
	calls   []string
	failOn  string // a command containing this fails
	current time.Time
}

func newHarness(t *testing.T) *harness {
	t.Helper()
	root := t.TempDir()
	h := &harness{stacks: filepath.Join(root, "stacks"), docker: fakeDocker{}, current: time.Unix(1_800_000_000, 0)}
	if err := os.MkdirAll(filepath.Join(h.stacks, "app"), 0o755); err != nil {
		t.Fatal(err)
	}
	h.exec = &Executor{
		Docker:      h.docker,
		AllowedDirs: []string{h.stacks},
		StateDir:    filepath.Join(root, "state"),
		now:         func() time.Time { return h.current },
		sleep:       func(context.Context, time.Duration) { h.current = h.current.Add(30 * time.Second) },
	}
	h.exec.run = func(_ context.Context, dir, name string, args ...string) ([]byte, error) {
		line := name + " " + strings.Join(args, " ")
		h.calls = append(h.calls, line)
		if h.failOn != "" && strings.Contains(line, h.failOn) {
			return []byte("boom"), errors.New("exit status 1")
		}
		switch {
		case strings.HasSuffix(line, " ps -q web"):
			return []byte("new\n"), nil
		case name == "tar" && args[0] == "-czf":
			return nil, os.WriteFile(args[1], []byte("archive"), 0o600)
		case name == "tar" && args[0] == "-xzf":
			// Recreate the archived directory the way tar would.
			return nil, os.MkdirAll(filepath.Join(args[3], "data"), 0o755)
		}
		return nil, nil
	}
	return h
}

func (h *harness) container(labels map[string]string) *docker.Container {
	dir := filepath.Join(h.stacks, "app")
	ct := &docker.Container{
		ID: "old", Name: "web", Project: "app", Service: "web",
		Image: "example/web:latest", ImageID: "sha256:0123456789abcdef",
		Status: "running", WorkingDir: dir, ConfigFiles: []string{filepath.Join(dir, "compose.yaml")},
		Labels: labels,
	}
	h.docker["old"] = ct
	healthy := true
	h.docker["new"] = &docker.Container{ID: "new", Name: "web", Status: "running", Healthy: &healthy, ImageVersion: "2.0"}
	return ct
}

// commands returns the recorded commands with the compose addressing removed.
func (h *harness) commands() []string {
	dir := filepath.Join(h.stacks, "app")
	prefix := "docker compose -p app --project-directory " + dir + " -f " + filepath.Join(dir, "compose.yaml") + " "
	out := make([]string, len(h.calls))
	for i, c := range h.calls {
		c = strings.Replace(c, prefix, "compose ", 1)
		c = strings.ReplaceAll(c, h.exec.StateDir, "STATE")
		out[i] = strings.ReplaceAll(c, dir, "DIR")
	}
	return out
}

func equal(t *testing.T, got, want []string) {
	t.Helper()
	if strings.Join(got, "\n") != strings.Join(want, "\n") {
		t.Fatalf("commands:\n%s\n\nwant:\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
}

func TestUpdatePullsThenRecreates(t *testing.T) {
	h := newHarness(t)
	ct := h.container(nil)

	out, err := h.exec.Update(context.Background(), "old", nil)
	if err != nil {
		t.Fatalf("update failed: %v\n%s", err, out)
	}
	equal(t, h.commands(), []string{
		"docker tag sha256:0123456789abcdef homelab-monitor-rollback/app-web:previous",
		"compose pull --quiet web",
		"compose up -d web",
		"compose ps -q web",
	})
	if !strings.Contains(out, "web is running and healthy (image 2.0)") {
		t.Fatalf("the log does not say how it ended:\n%s", out)
	}
	if !h.exec.RollbackAvailable(ct) {
		t.Fatal("the previous image must be remembered for a rollback")
	}
}

func TestUpdateArchivesLabelledDirectoriesWhileStopped(t *testing.T) {
	h := newHarness(t)
	h.container(map[string]string{
		docker.LabelBackup:        "data",
		docker.LabelBackupExclude: "data/backups",
	})

	if out, err := h.exec.Update(context.Background(), "old", nil); err != nil {
		t.Fatalf("update failed: %v\n%s", err, out)
	}
	equal(t, h.commands(), []string{
		"docker tag sha256:0123456789abcdef homelab-monitor-rollback/app-web:previous",
		"compose pull --quiet web",
		"compose stop web",
		"tar -czf STATE/backups/app__web-1800000000.tar.gz -C DIR --exclude=data/backups data",
		"compose up -d web",
		"compose ps -q web",
	})
}

func TestUpdateStopsAtAFailedPull(t *testing.T) {
	h := newHarness(t)
	ct := h.container(nil)
	h.failOn = " pull "

	out, err := h.exec.Update(context.Background(), "old", nil)
	if err == nil {
		t.Fatal("a failed pull must fail the update")
	}
	if got := h.commands(); len(got) != 2 {
		t.Fatalf("nothing may run after a failed pull, got %v", got)
	}
	if !strings.Contains(out, "boom") {
		t.Fatalf("the command output must be in the log:\n%s", out)
	}
	if h.exec.RollbackAvailable(ct) {
		t.Fatal("nothing was replaced, so there is nothing to roll back to")
	}
}

func TestUpdateRestartsTheServiceWhenTheArchiveFails(t *testing.T) {
	h := newHarness(t)
	h.container(map[string]string{docker.LabelBackup: "data"})
	h.failOn = "tar -czf"

	if _, err := h.exec.Update(context.Background(), "old", nil); err == nil {
		t.Fatal("a failed archive must fail the update")
	}
	got := h.commands()
	if last := got[len(got)-1]; last != "compose up -d web" {
		t.Fatalf("the service was stopped for the archive and must be started again, last command: %s", last)
	}
}

func TestUpdateFailsWhenTheServiceDoesNotComeUp(t *testing.T) {
	h := newHarness(t)
	h.container(nil)
	h.docker["new"].Status = "restarting"

	if _, err := h.exec.Update(context.Background(), "old", nil); err == nil || !strings.Contains(err.Error(), "did not come up") {
		t.Fatalf("got %v", err)
	}
}

func TestRollbackRestoresImageAndData(t *testing.T) {
	h := newHarness(t)
	ct := h.container(map[string]string{
		docker.LabelBackup:        "data",
		docker.LabelBackupExclude: "data/backups",
	})
	data := filepath.Join(ct.WorkingDir, "data")
	must(t, os.MkdirAll(filepath.Join(data, "backups"), 0o755))
	must(t, os.WriteFile(filepath.Join(data, "backups", "keep.tar"), []byte("x"), 0o600))
	must(t, os.WriteFile(filepath.Join(data, "db-wal"), []byte("written by the new version"), 0o600))

	if out, err := h.exec.Update(context.Background(), "old", nil); err != nil {
		t.Fatalf("update failed: %v\n%s", err, out)
	}
	h.calls = nil
	h.docker["new"].Project, h.docker["new"].Service = "app", "web"
	h.docker["new"].WorkingDir, h.docker["new"].ConfigFiles, h.docker["new"].Labels = ct.WorkingDir, ct.ConfigFiles, ct.Labels

	out, err := h.exec.Rollback(context.Background(), "new", nil)
	if err != nil {
		t.Fatalf("rollback failed: %v\n%s", err, out)
	}
	equal(t, h.commands(), []string{
		"docker tag sha256:0123456789abcdef example/web:latest",
		"compose stop web",
		"tar -xzf STATE/backups/app__web-1800000000.tar.gz -C DIR",
		"compose up -d --force-recreate web",
		"compose ps -q web",
	})
	if _, err := os.Stat(filepath.Join(data, "db-wal")); !os.IsNotExist(err) {
		t.Fatal("files created by the new version must not survive next to the restored data")
	}
	if _, err := os.Stat(filepath.Join(data, "backups", "keep.tar")); err != nil {
		t.Fatal("an excluded path was not archived, so it must be carried over")
	}
	if h.exec.RollbackAvailable(h.docker["new"]) {
		t.Fatal("a rollback goes one step back only")
	}
}

func TestRollbackWithoutRecord(t *testing.T) {
	h := newHarness(t)
	h.container(nil)
	if _, err := h.exec.Rollback(context.Background(), "old", nil); err == nil {
		t.Fatal("there is nothing to roll back to")
	}
	if len(h.calls) != 0 {
		t.Fatalf("nothing may run, got %v", h.calls)
	}
}

func TestUpdatableRefusesWhatTheOperatorDidNotAllow(t *testing.T) {
	h := newHarness(t)
	outside := t.TempDir()
	link := filepath.Join(h.stacks, "link")
	must(t, os.Symlink(outside, link))

	cases := map[string]func(ct *docker.Container){
		"not a compose container":        func(ct *docker.Container) { ct.Project, ct.Service, ct.WorkingDir = "", "", "" },
		"project outside":                func(ct *docker.Container) { ct.WorkingDir = outside },
		"project behind a symlink":       func(ct *docker.Container) { ct.WorkingDir = link },
		"sibling with a common prefix":   func(ct *docker.Container) { ct.WorkingDir = h.stacks + "-other" },
		"compose file outside":           func(ct *docker.Container) { ct.ConfigFiles = []string{filepath.Join(outside, "compose.yaml")} },
		"relative project directory":     func(ct *docker.Container) { ct.WorkingDir = "stacks/app" },
		"backup path leaves the project": func(ct *docker.Container) { ct.Labels = map[string]string{docker.LabelBackup: "../other"} },
		"absolute backup path":           func(ct *docker.Container) { ct.Labels = map[string]string{docker.LabelBackup: "/etc"} },
	}
	for name, change := range cases {
		ct := *h.container(nil)
		change(&ct)
		if err := h.exec.Updatable(&ct); err == nil {
			t.Errorf("%s: must be refused", name)
		}
	}
	if err := h.exec.Updatable(h.container(nil)); err != nil {
		t.Fatalf("a project inside an allowed directory must be accepted: %v", err)
	}
}

func TestPollerExecutesAndReports(t *testing.T) {
	h := newHarness(t)
	h.container(nil)

	var mu sync.Mutex
	var result, progress map[string]string
	claimed := false
	done := make(chan struct{})
	api := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		if r.Header.Get("Authorization") != "Bearer secret" {
			t.Errorf("missing token on %s", r.URL.Path)
		}
		switch r.URL.Path {
		case "/api/v1/agent/commands/claim":
			if claimed {
				io.WriteString(w, `{"data":[]}`)
				return
			}
			claimed = true
			io.WriteString(w, `{"data":[{"id":"c1","type":"update","container_id":"old"},{"id":"c2","type":"reboot","container_id":"old"}]}`)
		case "/api/v1/agent/commands/c1/progress":
			if result != nil {
				t.Errorf("progress arrived after the result")
			}
			json.NewDecoder(r.Body).Decode(&progress)
		case "/api/v1/agent/commands/c1/result":
			// Steps in between may be skipped, the latest one never is.
			if progress["step"] != "Waiting for the service to come up" {
				t.Errorf("the last step was not reported before the result: %v", progress)
			}
			json.NewDecoder(r.Body).Decode(&result)
		case "/api/v1/agent/commands/c2/result":
			var unknown map[string]string
			json.NewDecoder(r.Body).Decode(&unknown)
			if unknown["status"] != "failed" {
				t.Errorf("an unknown command must be reported as failed, got %v", unknown)
			}
			close(done)
		default:
			t.Errorf("unexpected request %s", r.URL.Path)
		}
	}))
	defer api.Close()

	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	p := &Poller{
		URL: api.URL + "/api/v1/agent/commands", Token: "secret", Client: api.Client(),
		Executor: h.exec, Interval: time.Hour, Log: slog.New(slog.NewTextHandler(io.Discard, nil)),
	}
	go p.Run(ctx)

	select {
	case <-done:
	case <-time.After(5 * time.Second):
		t.Fatal("the poller did not report both commands")
	}
	mu.Lock()
	defer mu.Unlock()
	if result["status"] != "succeeded" || !strings.Contains(result["output"], "compose") {
		t.Fatalf("got %v", result)
	}
}

func must(t *testing.T, err error) {
	t.Helper()
	if err != nil {
		t.Fatal(err)
	}
}

func TestUpdateNamesEachStepBeforeItStarts(t *testing.T) {
	h := newHarness(t)
	h.container(map[string]string{docker.LabelBackup: "data"})
	if err := os.MkdirAll(filepath.Join(h.stacks, "app", "data"), 0o755); err != nil {
		t.Fatal(err)
	}

	var steps []string
	var last Progress
	if _, err := h.exec.Update(context.Background(), "old", func(p Progress) {
		steps = append(steps, p.Step)
		last = p
	}); err != nil {
		t.Fatal(err)
	}

	equal(t, steps, []string{
		"Downloading the new image", "Stopping the service", "Copying its data",
		"Starting the new version", "Waiting for the service to come up",
	})
	// Each report carries the log so far, so the dashboard shows it live.
	if !strings.Contains(last.Output, "up -d web") {
		t.Fatalf("the last progress has no log of earlier steps:\n%s", last.Output)
	}
}

func TestFinishedOneOffJobIsNotUpdatable(t *testing.T) {
	h := newHarness(t)
	ct := h.container(nil)
	zero := 0
	ct.OneOff, ct.Status, ct.ExitCode = true, "exited", &zero
	if err := h.exec.Updatable(ct); err == nil || !strings.Contains(err.Error(), "one-off job") {
		t.Fatalf("a finished job must not be updatable, got %v", err)
	}

	// A service without a restart policy that is running, or one that
	// crashed, is still something to update.
	ct.Status, ct.ExitCode = "running", nil
	if err := h.exec.Updatable(ct); err != nil {
		t.Fatal(err)
	}
}
