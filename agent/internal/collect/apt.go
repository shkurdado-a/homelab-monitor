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

	mu      sync.Mutex
	checked time.Time
	count   *int
}

// NewUpdates returns a counter that refreshes at most once per interval.
func NewUpdates(interval time.Duration) *Updates {
	return &Updates{interval: interval, run: simulateUpgrade}
}

// Pending returns the number of upgradable packages, or nil when the host has
// no apt or the simulation failed. The agent never runs `apt update` (that
// needs root); it reports what the local package cache knows, which the
// distribution's own timer keeps fresh.
func (u *Updates) Pending(ctx context.Context) *int {
	u.mu.Lock()
	defer u.mu.Unlock()

	if !u.checked.IsZero() && time.Since(u.checked) < u.interval {
		return u.count
	}
	u.checked = time.Now()
	u.count = nil

	out, err := u.run(ctx)
	if err != nil {
		return nil
	}
	n := countUpgrades(out)
	u.count = &n
	return u.count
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

// countUpgrades counts "Inst <package> ..." lines of an apt-get simulation.
func countUpgrades(output []byte) int {
	n := 0
	lines := bufio.NewScanner(bytes.NewReader(output))
	for lines.Scan() {
		if strings.HasPrefix(lines.Text(), "Inst ") {
			n++
		}
	}
	return n
}
