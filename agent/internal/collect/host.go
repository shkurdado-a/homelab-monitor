// Package collect samples the host: CPU, memory, disks, load, temperature,
// pending package updates.
package collect

import (
	"bufio"
	"context"
	"os"
	"path/filepath"
	"runtime"
	"sort"
	"strconv"
	"strings"

	"github.com/shirou/gopsutil/v4/cpu"
	"github.com/shirou/gopsutil/v4/disk"
	"github.com/shirou/gopsutil/v4/host"
	"github.com/shirou/gopsutil/v4/load"
	"github.com/shirou/gopsutil/v4/mem"
)

// Host is one sample of host-wide numbers. Pointers are nil when the value is
// unavailable on this machine.
type Host struct {
	OS             string
	UptimeSec      uint64
	Load           [3]float64
	CPUPercent     *float64
	CPUTempC       *float64
	MemUsedPercent *float64
	Disks          []Disk
	RebootRequired bool
}

// Disk is the fill level of one mounted filesystem.
type Disk struct {
	Mount       string
	UsedPercent float64
}

// Prime starts the CPU measurement window. CPU usage is a delta between two
// readings of the kernel counters; without this call the first sample would
// have nothing to compare with.
func Prime() {
	_, _ = cpu.Percent(0, false)
}

// Sample reads the current host state. Individual failures leave the matching
// field empty instead of failing the whole sample.
func Sample(ctx context.Context) Host {
	h := Host{OS: osName()}

	if v, err := host.UptimeWithContext(ctx); err == nil {
		h.UptimeSec = v
	}
	if v, err := load.AvgWithContext(ctx); err == nil {
		h.Load = [3]float64{v.Load1, v.Load5, v.Load15}
	}
	// Interval 0: usage since the previous call, i.e. averaged over one cycle.
	if v, err := cpu.PercentWithContext(ctx, 0, false); err == nil && len(v) == 1 {
		h.CPUPercent = &v[0]
	}
	if v, err := mem.VirtualMemoryWithContext(ctx); err == nil {
		h.MemUsedPercent = &v.UsedPercent
	}
	h.CPUTempC = cpuTemp(hostPath("HOST_SYS", "/sys", "class/thermal/thermal_zone0/temp"))
	h.Disks = disks(ctx)
	h.RebootRequired = fileExists(hostPath("HOST_VAR", "/var", "run/reboot-required"))

	return h
}

// hostPath resolves a path under a host directory that may be mounted
// elsewhere when the agent runs in a container (HOST_SYS=/host/sys and so on,
// the same variables gopsutil honours).
func hostPath(envVar, fallback, rel string) string {
	root := os.Getenv(envVar)
	if root == "" {
		root = fallback
	}
	return filepath.Join(root, rel)
}

func fileExists(path string) bool {
	_, err := os.Stat(path)
	return err == nil
}

// cpuTemp reads a thermal zone file, which holds millidegrees Celsius.
// Virtual machines and many x86 boards do not have one.
func cpuTemp(path string) *float64 {
	raw, err := os.ReadFile(path)
	if err != nil {
		return nil
	}
	milli, err := strconv.ParseFloat(strings.TrimSpace(string(raw)), 64)
	if err != nil {
		return nil
	}
	c := milli / 1000
	return &c
}

func disks(ctx context.Context) []Disk {
	parts, err := disk.PartitionsWithContext(ctx, false)
	if err != nil {
		return nil
	}
	mounts := make([]mount, 0, len(parts))
	for _, p := range parts {
		mounts = append(mounts, mount{device: p.Device, point: p.Mountpoint, fstype: p.Fstype})
	}

	var result []Disk
	for _, m := range realFilesystems(mounts) {
		// In a container the host's root is mounted somewhere else; the
		// reported mount point stays the host's own path.
		usage, err := disk.UsageWithContext(ctx, filepath.Join(os.Getenv("HOST_ROOT"), m.point))
		if err != nil || usage.Total == 0 {
			continue
		}
		result = append(result, Disk{Mount: m.point, UsedPercent: usage.UsedPercent})
	}
	return result
}

type mount struct {
	device, point, fstype string
}

// Filesystems that are not disks filling up: read-only images are always 100%
// full, the rest are memory-backed or views of another filesystem.
var skippedFilesystems = map[string]bool{
	"squashfs": true, "tmpfs": true, "devtmpfs": true, "overlay": true,
	"iso9660": true, "erofs": true, "ramfs": true, "efivarfs": true, "nsfs": true,
}

// realFilesystems keeps one mount point per block device. A device mounted
// several times (btrfs subvolumes, bind mounts into containers) would
// otherwise report the same number under every mount point.
func realFilesystems(mounts []mount) []mount {
	byDevice := map[string]mount{}
	for _, m := range mounts {
		if skippedFilesystems[m.fstype] || strings.HasPrefix(m.device, "/dev/loop") {
			continue
		}
		// The shortest path is the most recognisable one: "/" over "/var/log".
		if cur, ok := byDevice[m.device]; !ok || len(m.point) < len(cur.point) {
			byDevice[m.device] = m
		}
	}
	result := make([]mount, 0, len(byDevice))
	for _, m := range byDevice {
		result = append(result, m)
	}
	sort.Slice(result, func(a, b int) bool { return result[a].point < result[b].point })
	return result
}

// osName builds a label like "Debian GNU/Linux 12 (bookworm) arm64".
func osName() string {
	name := runtime.GOOS
	if f, err := os.Open(hostPath("HOST_ETC", "/etc", "os-release")); err == nil {
		defer f.Close()
		if pretty := prettyName(bufio.NewScanner(f)); pretty != "" {
			name = pretty
		}
	} else if info, err := host.Info(); err == nil && info.Platform != "" {
		name = strings.TrimSpace(info.Platform + " " + info.PlatformVersion)
	}
	return name + " " + runtime.GOARCH
}

func prettyName(lines *bufio.Scanner) string {
	for lines.Scan() {
		if value, ok := strings.CutPrefix(lines.Text(), "PRETTY_NAME="); ok {
			return strings.Trim(value, `"'`)
		}
	}
	return ""
}
