// Package update changes containers on request of the API: pull a newer
// image and recreate the service, or go back to the image it replaced.
//
// It drives the docker CLI with the compose plugin instead of the Engine API.
// Compose owns the definition of a service (ports, volumes, environment), so
// recreating a container any other way would mean re-implementing compose,
// and the result would drift from what `docker compose up` produces.
//
// The API never names a path or a command. It names a container; everything
// else is read from that container's own labels and checked against the
// directories the operator allowed.
package update

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/shkurdado-a/homelab-monitor/agent/internal/docker"
)

const (
	pullTimeout = 20 * time.Minute
	stepTimeout = 5 * time.Minute
	// settleTime is how long a container without a health check must stay
	// up before the update counts as successful.
	settleTime    = 20 * time.Second
	healthTimeout = 5 * time.Minute
	// maxOutput bounds the log returned to the API; the tail is kept, since
	// that is where a failure shows.
	maxOutput = 16 * 1024
)

// Inspector is the part of the Docker client the executor needs.
type Inspector interface {
	Inspect(ctx context.Context, id string) (*docker.Container, error)
}

// Executor performs updates and rollbacks.
type Executor struct {
	Docker Inspector
	// AllowedDirs: a service is touched only when its compose project lives
	// under one of these directories.
	AllowedDirs []string
	// StateDir keeps what a rollback needs: one record per service and the
	// archives made before updates.
	StateDir string

	// Replaced in tests.
	run   func(ctx context.Context, dir string, name string, args ...string) ([]byte, error)
	sleep func(ctx context.Context, d time.Duration)
	now   func() time.Time
}

// previous is the record a rollback restores.
type previous struct {
	Image     string    `json:"image"`    // reference from the compose file
	ImageID   string    `json:"image_id"` // what that reference pointed to
	Archive   string    `json:"archive,omitempty"`
	Paths     []string  `json:"paths,omitempty"`
	Excludes  []string  `json:"excludes,omitempty"`
	UpdatedAt time.Time `json:"updated_at"`
}

// Available reports whether the docker CLI with the compose plugin exists.
// Without it the agent can still monitor, but not update.
func Available() bool {
	path, err := exec.LookPath("docker")
	if err != nil {
		return false
	}
	return exec.Command(path, "compose", "version").Run() == nil
}

// Updatable reports whether an update of this container would be accepted,
// and if not, why.
func (e *Executor) Updatable(ct *docker.Container) error {
	if ct.Project == "" || ct.Service == "" || ct.WorkingDir == "" {
		return errors.New("the container is not managed by docker compose")
	}
	if !e.allowed(ct.WorkingDir) {
		return fmt.Errorf("the compose project in %s is outside the allowed directories", ct.WorkingDir)
	}
	for _, f := range ct.ConfigFiles {
		if !e.allowed(f) {
			return fmt.Errorf("the compose file %s is outside the allowed directories", f)
		}
	}
	if _, _, err := backupPaths(ct); err != nil {
		return err
	}
	// A migration or an init job: "updating" it would run it again. It gets
	// its new image the next time its stack is deployed.
	if ct.OneOff && ct.Status == "exited" && ct.ExitCode != nil && *ct.ExitCode == 0 {
		return errors.New("the container is a one-off job that has finished")
	}
	return nil
}

// RollbackAvailable reports whether a previous image is kept for the service.
func (e *Executor) RollbackAvailable(ct *docker.Container) bool {
	if ct.Project == "" || ct.Service == "" {
		return false
	}
	_, err := os.Stat(e.recordPath(ct))
	return err == nil
}

// Update pulls the image of the container's service and recreates it. The
// returned log is meant for a human; it is returned on failure as well.
func (e *Executor) Update(ctx context.Context, containerID string, watch func(Progress)) (string, error) {
	log := &transcript{watch: watch}
	err := e.update(ctx, containerID, log)
	return log.String(), err
}

func (e *Executor) update(ctx context.Context, containerID string, log *transcript) error {
	ct, err := e.Docker.Inspect(ctx, containerID)
	if err != nil {
		return fmt.Errorf("the container no longer exists: %w", err)
	}
	if err := e.Updatable(ct); err != nil {
		return err
	}
	paths, excludes, _ := backupPaths(ct)
	compose := composeArgs(ct)

	// Keep the current image under a tag of our own: the pull below takes
	// the public tag away from it, and an untagged image is fair game for
	// `docker image prune`.
	if err := e.step(ctx, log, ct.WorkingDir, stepTimeout, "docker", "tag", ct.ImageID, rollbackTag(ct)); err != nil {
		return err
	}
	log.stage("Downloading the new image")
	// Download first, while the old version keeps running. Quiet: layer
	// progress would fill the log that is sent back.
	if err := e.step(ctx, log, ct.WorkingDir, pullTimeout, "docker", append(compose, "pull", "--quiet", ct.Service)...); err != nil {
		return err
	}

	record := previous{Image: ct.Image, ImageID: ct.ImageID, UpdatedAt: e.clock()}
	if len(paths) > 0 {
		// A cold copy: the new version may migrate its data in a way the old
		// one cannot read, so the data is archived with the service stopped.
		log.stage("Stopping the service")
		if err := e.step(ctx, log, ct.WorkingDir, stepTimeout, "docker", append(compose, "stop", ct.Service)...); err != nil {
			return err
		}
		archive := filepath.Join(e.StateDir, "backups", fmt.Sprintf("%s-%d.tar.gz", serviceKey(ct), e.clock().Unix()))
		if err := os.MkdirAll(filepath.Dir(archive), 0o700); err != nil {
			return err
		}
		log.stage("Copying its data")
		args := []string{"-czf", archive, "-C", ct.WorkingDir}
		for _, x := range excludes {
			args = append(args, "--exclude="+x)
		}
		if err := e.step(ctx, log, ct.WorkingDir, pullTimeout, "tar", append(args, paths...)...); err != nil {
			// Do not leave the service down because the copy failed.
			_ = e.step(ctx, log, ct.WorkingDir, stepTimeout, "docker", append(compose, "up", "-d", ct.Service)...)
			return err
		}
		record.Archive, record.Paths, record.Excludes = archive, paths, excludes
	}

	if err := e.saveRecord(ct, record); err != nil {
		return err
	}
	log.stage("Starting the new version")
	if err := e.step(ctx, log, ct.WorkingDir, stepTimeout, "docker", append(compose, "up", "-d", ct.Service)...); err != nil {
		return err
	}
	return e.waitHealthy(ctx, log, ct, compose)
}

// Rollback puts the previous image back, restores the archive made before
// the update when there is one, and recreates the service.
func (e *Executor) Rollback(ctx context.Context, containerID string, watch func(Progress)) (string, error) {
	log := &transcript{watch: watch}
	err := e.rollback(ctx, containerID, log)
	return log.String(), err
}

func (e *Executor) rollback(ctx context.Context, containerID string, log *transcript) error {
	ct, err := e.Docker.Inspect(ctx, containerID)
	if err != nil {
		return fmt.Errorf("the container no longer exists: %w", err)
	}
	if err := e.Updatable(ct); err != nil {
		return err
	}
	raw, err := os.ReadFile(e.recordPath(ct))
	if err != nil {
		return errors.New("no previous version is kept for this service")
	}
	var record previous
	if err := json.Unmarshal(raw, &record); err != nil {
		return fmt.Errorf("the rollback record is damaged: %w", err)
	}
	compose := composeArgs(ct)

	log.stage("Putting the previous image back")
	// Point the reference from the compose file back at the old image. No
	// file is edited; the next pull moves it forward again.
	if err := e.step(ctx, log, ct.WorkingDir, stepTimeout, "docker", "tag", record.ImageID, record.Image); err != nil {
		return err
	}

	if record.Archive != "" {
		log.stage("Stopping the service")
		if err := e.step(ctx, log, ct.WorkingDir, stepTimeout, "docker", append(compose, "stop", ct.Service)...); err != nil {
			return err
		}
		log.stage("Restoring its data")
		if err := e.restore(ctx, log, ct.WorkingDir, record); err != nil {
			return err
		}
	}

	log.stage("Starting the previous version")
	if err := e.step(ctx, log, ct.WorkingDir, stepTimeout, "docker", append(compose, "up", "-d", "--force-recreate", ct.Service)...); err != nil {
		return err
	}
	if err := e.waitHealthy(ctx, log, ct, compose); err != nil {
		return err
	}

	// One step back only: the record describes a state that is now current.
	_ = os.Remove(e.recordPath(ct))
	if record.Archive != "" {
		_ = os.Remove(record.Archive)
	}
	for _, p := range record.Paths {
		_ = os.RemoveAll(filepath.Join(ct.WorkingDir, p) + asideSuffix)
	}
	return nil
}

const asideSuffix = ".before-rollback"

// restore replaces each archived directory with its archived content. The
// current directory is moved aside first, not overwritten: files the new
// version created (a write-ahead log, for one) must not survive next to the
// old data. Excluded paths were not archived, so they are carried over.
func (e *Executor) restore(ctx context.Context, log *transcript, dir string, record previous) error {
	for _, p := range record.Paths {
		target := filepath.Join(dir, p)
		aside := target + asideSuffix
		if err := os.RemoveAll(aside); err != nil {
			return err
		}
		if err := os.Rename(target, aside); err != nil && !os.IsNotExist(err) {
			return err
		}
	}
	if err := e.step(ctx, log, dir, pullTimeout, "tar", "-xzf", record.Archive, "-C", dir); err != nil {
		return err
	}
	for _, x := range record.Excludes {
		for _, p := range record.Paths {
			if x != p && !strings.HasPrefix(x, p+"/") {
				continue
			}
			from := filepath.Join(dir, p) + asideSuffix + strings.TrimPrefix(x, p)
			if _, err := os.Stat(from); err != nil {
				continue
			}
			to := filepath.Join(dir, x)
			if err := os.MkdirAll(filepath.Dir(to), 0o755); err != nil {
				return err
			}
			if err := os.Rename(from, to); err != nil {
				return err
			}
		}
	}
	return nil
}

// waitHealthy succeeds when the recreated service is up: healthy if it has a
// health check, otherwise still running after settleTime.
func (e *Executor) waitHealthy(ctx context.Context, log *transcript, old *docker.Container, compose []string) error {
	log.stage("Waiting for the service to come up")
	deadline := e.clock().Add(healthTimeout)
	var runningSince time.Time
	for {
		out, err := e.exec(ctx, old.WorkingDir, stepTimeout, "docker", append(compose, "ps", "-q", old.Service)...)
		id := strings.TrimSpace(string(out))
		if err == nil && id != "" {
			id, _, _ = strings.Cut(id, "\n")
			ct, err := e.Docker.Inspect(ctx, id)
			switch {
			case err != nil || ct.Status != "running":
				runningSince = time.Time{}
			case ct.Healthy != nil && *ct.Healthy:
				log.note("%s is running and healthy (image %s)", ct.Name, describe(ct))
				return nil
			case ct.Healthy == nil:
				if runningSince.IsZero() {
					runningSince = e.clock()
				}
				if e.clock().Sub(runningSince) >= settleTime {
					log.note("%s is running (image %s)", ct.Name, describe(ct))
					return nil
				}
			}
		}
		if e.clock().After(deadline) {
			return fmt.Errorf("%s did not come up within %s", old.Service, healthTimeout)
		}
		if ctx.Err() != nil {
			return ctx.Err()
		}
		e.pause(ctx, 3*time.Second)
	}
}

func describe(ct *docker.Container) string {
	if ct.ImageVersion != "" {
		return ct.ImageVersion
	}
	return strings.TrimPrefix(ct.ImageID, "sha256:")[:min(12, len(strings.TrimPrefix(ct.ImageID, "sha256:")))]
}

func (e *Executor) step(ctx context.Context, log *transcript, dir string, timeout time.Duration, name string, args ...string) error {
	log.command(name, args)
	out, err := e.exec(ctx, dir, timeout, name, args...)
	log.output(out)
	if err != nil {
		return fmt.Errorf("%s %s: %w", name, firstWords(args), err)
	}
	return nil
}

func (e *Executor) exec(ctx context.Context, dir string, timeout time.Duration, name string, args ...string) ([]byte, error) {
	ctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	if e.run != nil {
		return e.run(ctx, dir, name, args...)
	}
	cmd := exec.CommandContext(ctx, name, args...)
	cmd.Dir = dir
	return cmd.CombinedOutput()
}

func (e *Executor) allowed(path string) bool {
	path = filepath.Clean(path)
	if !filepath.IsAbs(path) {
		return false
	}
	// Labels are plain strings: resolve links so that a project directory
	// cannot point out of the allowed tree.
	if resolved, err := filepath.EvalSymlinks(path); err == nil {
		path = resolved
	}
	for _, dir := range e.AllowedDirs {
		dir = filepath.Clean(dir)
		if resolved, err := filepath.EvalSymlinks(dir); err == nil {
			dir = resolved
		}
		if path == dir || strings.HasPrefix(path, dir+string(filepath.Separator)) {
			return true
		}
	}
	return false
}

func (e *Executor) recordPath(ct *docker.Container) string {
	return filepath.Join(e.StateDir, "rollback", serviceKey(ct)+".json")
}

func (e *Executor) saveRecord(ct *docker.Container, record previous) error {
	path := e.recordPath(ct)
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	// The archive of the update before this one is of no use any more.
	if raw, err := os.ReadFile(path); err == nil {
		var old previous
		if json.Unmarshal(raw, &old) == nil && old.Archive != "" && old.Archive != record.Archive {
			_ = os.Remove(old.Archive)
		}
	}
	raw, err := json.MarshalIndent(record, "", "  ")
	if err != nil {
		return err
	}
	return os.WriteFile(path, raw, 0o600)
}

func (e *Executor) clock() time.Time {
	if e.now != nil {
		return e.now()
	}
	return time.Now()
}

func (e *Executor) pause(ctx context.Context, d time.Duration) {
	if e.sleep != nil {
		e.sleep(ctx, d)
		return
	}
	select {
	case <-ctx.Done():
	case <-time.After(d):
	}
}

// composeArgs addresses the project exactly as it was started: same name,
// same directory, same files.
func composeArgs(ct *docker.Container) []string {
	args := []string{"compose", "-p", ct.Project, "--project-directory", ct.WorkingDir}
	for _, f := range ct.ConfigFiles {
		args = append(args, "-f", f)
	}
	return args
}

func serviceKey(ct *docker.Container) string {
	return sanitize(ct.Project) + "__" + sanitize(ct.Service)
}

func rollbackTag(ct *docker.Container) string {
	return "homelab-monitor-rollback/" + strings.ToLower(sanitize(ct.Project)+"-"+sanitize(ct.Service)) + ":previous"
}

func sanitize(s string) string {
	return strings.Map(func(r rune) rune {
		switch {
		case r >= 'a' && r <= 'z', r >= 'A' && r <= 'Z', r >= '0' && r <= '9', r == '-', r == '_', r == '.':
			return r
		}
		return '_'
	}, s)
}

// backupPaths reads the backup labels. Paths are relative to the project
// directory and must stay inside it.
func backupPaths(ct *docker.Container) (paths, excludes []string, err error) {
	paths, err = relativeList(ct.Labels[docker.LabelBackup])
	if err != nil {
		return nil, nil, fmt.Errorf("label %s: %w", docker.LabelBackup, err)
	}
	excludes, err = relativeList(ct.Labels[docker.LabelBackupExclude])
	if err != nil {
		return nil, nil, fmt.Errorf("label %s: %w", docker.LabelBackupExclude, err)
	}
	return paths, excludes, nil
}

func relativeList(value string) ([]string, error) {
	var list []string
	for _, item := range strings.Split(value, ",") {
		item = strings.TrimSpace(item)
		if item == "" {
			continue
		}
		clean := filepath.Clean(item)
		if filepath.IsAbs(clean) || clean == "." || clean == ".." || strings.HasPrefix(clean, "../") {
			return nil, fmt.Errorf("%q must be a path inside the project directory", item)
		}
		list = append(list, clean)
	}
	sort.Strings(list)
	return list, nil
}

func firstWords(args []string) string {
	// "compose -p x --project-directory y -f z pull svc" -> "compose pull svc"
	var words []string
	skip := false
	for _, a := range args {
		switch {
		case skip:
			skip = false
		case a == "-p" || a == "--project-directory" || a == "-f":
			skip = true
		case strings.HasPrefix(a, "-"):
		default:
			words = append(words, a)
		}
		if len(words) == 3 {
			break
		}
	}
	return strings.Join(words, " ")
}

// Progress is what a command is doing right now and its log so far.
type Progress struct {
	Step   string
	Output string
}

// transcript is the human-readable log of one command. It is read while the
// command runs, by whoever reports progress, hence the lock.
type transcript struct {
	mu    sync.Mutex
	b     strings.Builder
	watch func(Progress)
}

// stage names the part of the work that starts now. A pull or a copy can
// take minutes, and "running" alone does not tell them from a hang.
func (t *transcript) stage(name string) {
	if t.watch != nil {
		t.watch(Progress{Step: name, Output: t.String()})
	}
}

func (t *transcript) command(name string, args []string) {
	t.mu.Lock()
	defer t.mu.Unlock()
	fmt.Fprintf(&t.b, "$ %s %s\n", name, strings.Join(args, " "))
}

func (t *transcript) output(out []byte) {
	t.mu.Lock()
	defer t.mu.Unlock()
	if s := strings.TrimRight(string(out), "\n"); s != "" {
		t.b.WriteString(s + "\n")
	}
}

func (t *transcript) note(format string, args ...any) {
	t.mu.Lock()
	defer t.mu.Unlock()
	fmt.Fprintf(&t.b, format+"\n", args...)
}

func (t *transcript) String() string {
	t.mu.Lock()
	defer t.mu.Unlock()
	s := t.b.String()
	if len(s) > maxOutput {
		s = "[...]\n" + s[len(s)-maxOutput:]
	}
	return s
}
