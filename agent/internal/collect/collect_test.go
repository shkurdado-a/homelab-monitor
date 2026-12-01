package collect

import (
	"bufio"
	"context"
	"errors"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"strings"
	"testing"
	"time"
)

func TestCPUTemp(t *testing.T) {
	path := filepath.Join(t.TempDir(), "temp")
	if err := os.WriteFile(path, []byte("61234\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	got := cpuTemp(path)
	if got == nil || *got != 61.234 {
		t.Fatalf("got %v, want 61.234", got)
	}
	if cpuTemp(filepath.Join(t.TempDir(), "missing")) != nil {
		t.Error("a missing thermal zone must be skipped")
	}
}

func TestRealFilesystems(t *testing.T) {
	got := realFilesystems([]mount{
		{"/dev/mmcblk0p2", "/", "ext4"},
		{"/dev/mmcblk0p1", "/boot/firmware", "vfat"},
		{"/dev/loop3", "/snap/core/1", "squashfs"},
		{"tmpfs", "/run", "tmpfs"},
		{"overlay", "/var/lib/docker/overlay2/x/merged", "overlay"},
		// One btrfs device mounted three times.
		{"/dev/nvme0n1p2", "/var/log", "btrfs"},
		{"/dev/nvme0n1p2", "/data", "btrfs"},
		{"/dev/nvme0n1p2", "/data/media", "btrfs"},
	})
	want := []mount{
		{"/dev/mmcblk0p2", "/", "ext4"},
		{"/dev/mmcblk0p1", "/boot/firmware", "vfat"},
		{"/dev/nvme0n1p2", "/data", "btrfs"},
	}
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("got %v\nwant %v", got, want)
	}
}

func TestPrettyName(t *testing.T) {
	osRelease := "NAME=\"Debian GNU/Linux\"\nPRETTY_NAME=\"Debian GNU/Linux 12 (bookworm)\"\nID=debian\n"
	if got := prettyName(bufio.NewScanner(strings.NewReader(osRelease))); got != "Debian GNU/Linux 12 (bookworm)" {
		t.Fatalf("got %q", got)
	}
}

func TestParseUpgrades(t *testing.T) {
	out := `Reading package lists...
Building dependency tree...
The following packages will be upgraded:
  curl libcurl4
Inst libcurl4 [7.88.1-10+deb12u7] (7.88.1-10+deb12u8 Debian-Security:12/stable-security [arm64])
Inst curl [7.88.1-10+deb12u7] (7.88.1-10+deb12u8 Debian-Security:12/stable-security [arm64])
Inst libnew1 (1.4-2 Debian:12/stable [arm64])
Conf libcurl4 (7.88.1-10+deb12u8 Debian-Security:12/stable-security [arm64])
Conf curl (7.88.1-10+deb12u8 Debian-Security:12/stable-security [arm64])
`
	want := []Package{
		{Name: "libcurl4", Current: "7.88.1-10+deb12u7", New: "7.88.1-10+deb12u8"},
		{Name: "curl", Current: "7.88.1-10+deb12u7", New: "7.88.1-10+deb12u8"},
		{Name: "libnew1", New: "1.4-2"},
	}
	if got := parseUpgrades([]byte(out)); !slices.Equal(got, want) {
		t.Fatalf("got %+v\nwant %+v", got, want)
	}
}

func TestUpdatesCachesBetweenIntervals(t *testing.T) {
	calls := 0
	u := NewUpdates(time.Hour)
	u.run = func(context.Context) ([]byte, error) {
		calls++
		return []byte("Inst a\nInst b\nInst c\n"), nil
	}
	for range 3 {
		if got := u.Pending(context.Background()); got == nil || len(*got) != 3 {
			t.Fatalf("got %v, want 3", got)
		}
	}
	if calls != 1 {
		t.Fatalf("apt was asked %d times within one interval", calls)
	}
}

func TestUpdatesUnknownWithoutApt(t *testing.T) {
	u := NewUpdates(time.Hour)
	u.run = func(context.Context) ([]byte, error) { return nil, errors.New("apt-get: not found") }
	if got := u.Pending(context.Background()); got != nil {
		t.Fatalf("no apt must mean unknown, got %v", *got)
	}
}
