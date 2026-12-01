package collect

import (
	"bufio"
	"bytes"
	"context"
	"os/exec"
	"strings"
	"sync"
	"time"
)

// Updates counts pending apt upgrades. Asking apt is slow on a Raspberry Pi,
// so the answer is refreshed at most once per interval and cached in between.
type Updates struct {
	interval time.Duration
	run      func(ctx context.Context) ([]byte, error)

	mu       sync.Mutex
	checked  time.Time
	packages *[]Package
}

// Package is one upgradable package.
type Package struct {
	Name    string
	Current string // empty: the upgrade installs it for the first time
	New     string
}

// NewUpdates returns a counter that refreshes at most once per interval.
func NewUpdates(interval time.Duration) *Updates {
	return &Updates{interval: interval, run: simulateUpgrade}
}

// Pending returns the upgradable packages, or nil when the host has no apt or
// the simulation failed. The agent never runs `apt update` (that needs root);
// it reports what the local package cache knows, which the distribution's own
// timer keeps fresh.
func (u *Updates) Pending(ctx context.Context) *[]Package {
	u.mu.Lock()
	defer u.mu.Unlock()

	if !u.checked.IsZero() && time.Since(u.checked) < u.interval {
		return u.packages
	}
	u.checked = time.Now()
	u.packages = nil

	out, err := u.run(ctx)
	if err != nil {
		return nil
	}
	list := parseUpgrades(out)
	u.packages = &list
	return u.packages
}

func simulateUpgrade(ctx context.Context) ([]byte, error) {
	path, err := exec.LookPath("apt-get")
	if err != nil {
		return nil, err
	}
	ctx, cancel := context.WithTimeout(ctx, time.Minute)
	defer cancel()
	// --simulate changes nothing and works without root.
	cmd := exec.CommandContext(ctx, path, "--simulate", "--quiet", "upgrade")
	cmd.Env = []string{"LC_ALL=C", "PATH=/usr/sbin:/usr/bin:/sbin:/bin"}
	return cmd.Output()
}

// parseUpgrades reads the "Inst" lines of an apt-get simulation:
//
//	Inst docker-ce [5:29.1.0-1] (5:29.1.1-1 Docker:13/trixie [arm64])
//	Inst libfoo2 (1.4-2 Debian:13/stable [arm64])
func parseUpgrades(output []byte) []Package {
	packages := []Package{}
	lines := bufio.NewScanner(bytes.NewReader(output))
	for lines.Scan() {
		rest, ok := strings.CutPrefix(lines.Text(), "Inst ")
		if !ok {
			continue
		}
		name, rest, _ := strings.Cut(rest, " ")
		pkg := Package{Name: name}
		if cur, after, ok := strings.Cut(rest, "] "); ok && strings.HasPrefix(cur, "[") {
			pkg.Current = cur[1:]
			rest = after
		}
		if strings.HasPrefix(rest, "(") {
			pkg.New, _, _ = strings.Cut(rest[1:], " ")
			pkg.New = strings.TrimSuffix(pkg.New, ")")
		}
		packages = append(packages, pkg)
	}
	return packages
}
