// Command agent samples the host and its Docker containers and posts the
// result to the Homelab Monitor API.
package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"net/http"
	"os"
	"os/signal"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/shkurdado-a/homelab-monitor/agent/internal/collect"
	"github.com/shkurdado-a/homelab-monitor/agent/internal/docker"
	"github.com/shkurdado-a/homelab-monitor/agent/internal/send"
	"github.com/shkurdado-a/homelab-monitor/agent/internal/update"
)

// version is set at build time with -ldflags "-X main.version=...".
var version = "dev"

const bufferSize = 100 // reports kept in memory while the API is unreachable

func main() {
	once := flag.Bool("once", false, "collect a single report and exit")
	stdout := flag.Bool("stdout", false, "print reports instead of sending them (no API needed)")
	showVersion := flag.Bool("version", false, "print the version and exit")
	flag.Parse()

	if *showVersion {
		fmt.Println(version)
		return
	}

	log := slog.New(slog.NewTextHandler(os.Stderr, nil))
	cfg, err := loadConfig(*stdout)
	if err != nil {
		log.Error("invalid configuration", "error", err)
		os.Exit(2)
	}

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	if err := run(ctx, cfg, log, *once, *stdout); err != nil {
		log.Error("agent stopped", "error", err)
		os.Exit(1)
	}
}

func run(ctx context.Context, cfg config, log *slog.Logger, once, stdout bool) error {
	dockerClient := docker.New(cfg.DockerSocket)
	collector := &collector{
		docker:  dockerClient,
		updates: collect.NewUpdates(cfg.UpdatesInterval),
		log:     log,
	}
	if cfg.UpdatesEnabled {
		if update.Available() {
			collector.executor = &update.Executor{
				Docker:      dockerClient,
				AllowedDirs: cfg.UpdateAllowedDirs,
				StateDir:    cfg.StateDir,
			}
		} else {
			log.Warn("UPDATES_ENABLED is set, but the docker CLI with the compose plugin was not found; updates stay off")
		}
	}
	sender := &send.Sender{
		URL:    cfg.APIURL + "/api/v1/ingest",
		Token:  cfg.Token,
		Client: &http.Client{Timeout: 15 * time.Second},
		Log:    log,
	}

	// CPU usage is a difference between two readings, so take the first one
	// now and give it a second before the first report.
	collector.prime(ctx)
	if !sleep(ctx, time.Second) {
		return nil
	}

	if once {
		body, err := json.Marshal(collector.report(ctx))
		if err != nil {
			return err
		}
		if stdout {
			_, err = fmt.Println(string(body))
			return err
		}
		if _, _, err := sender.Post(ctx, body); err != nil {
			return err
		}
		log.Info("report delivered")
		return nil
	}

	log.Info("agent started", "version", version, "interval", cfg.Interval, "api", cfg.APIURL)

	buf := send.NewBuffer(bufferSize)
	if !stdout {
		go sender.Run(ctx, buf)
		if collector.executor != nil {
			log.Info("update commands are enabled", "allowed_dirs", cfg.UpdateAllowedDirs)
			poller := &update.Poller{
				URL:      cfg.APIURL + "/api/v1/agent/commands",
				Token:    cfg.Token,
				Client:   &http.Client{Timeout: 15 * time.Second},
				Executor: collector.executor,
				Interval: cfg.CommandsInterval,
				Log:      log,
			}
			go poller.Run(ctx)
		}
	}

	ticker := time.NewTicker(cfg.Interval)
	defer ticker.Stop()
	for {
		body, err := json.Marshal(collector.report(ctx))
		switch {
		case err != nil:
			log.Error("cannot encode report", "error", err)
		case stdout:
			fmt.Println(string(body))
		default:
			buf.Push(body)
		}

		select {
		case <-ctx.Done():
			log.Info("agent stopping", "undelivered_reports", buf.Len())
			return nil
		case <-ticker.C:
		}
	}
}

func sleep(ctx context.Context, d time.Duration) bool {
	select {
	case <-ctx.Done():
		return false
	case <-time.After(d):
		return true
	}
}

type config struct {
	APIURL          string
	Token           string
	Interval        time.Duration
	UpdatesInterval time.Duration
	DockerSocket    string

	// Update commands: off unless the operator enables them on this host.
	UpdatesEnabled    bool
	UpdateAllowedDirs []string
	StateDir          string
	CommandsInterval  time.Duration
}

func loadConfig(stdoutOnly bool) (config, error) {
	cfg := config{
		APIURL:       strings.TrimRight(os.Getenv("API_URL"), "/"),
		Token:        os.Getenv("HOST_TOKEN"),
		DockerSocket: envOr("DOCKER_SOCKET", "/var/run/docker.sock"),
	}

	var err error
	if cfg.Interval, err = envDuration("INTERVAL", 30*time.Second); err != nil {
		return cfg, err
	}
	if cfg.UpdatesInterval, err = envDuration("UPDATES_INTERVAL", 15*time.Minute); err != nil {
		return cfg, err
	}
	if cfg.CommandsInterval, err = envDuration("COMMANDS_INTERVAL", 10*time.Second); err != nil {
		return cfg, err
	}
	cfg.StateDir = envOr("STATE_DIR", "/var/lib/homelab-agent")
	if raw := os.Getenv("UPDATES_ENABLED"); raw != "" {
		if cfg.UpdatesEnabled, err = strconv.ParseBool(raw); err != nil {
			return cfg, fmt.Errorf("UPDATES_ENABLED: %w (use true or false)", err)
		}
	}
	for _, dir := range strings.Split(os.Getenv("UPDATE_ALLOWED_DIRS"), ":") {
		if dir = strings.TrimSpace(dir); dir != "" {
			cfg.UpdateAllowedDirs = append(cfg.UpdateAllowedDirs, dir)
		}
	}
	if cfg.UpdatesEnabled && len(cfg.UpdateAllowedDirs) == 0 {
		return cfg, errors.New("UPDATES_ENABLED needs UPDATE_ALLOWED_DIRS: the directories whose compose projects may be updated, colon-separated")
	}
	if cfg.Interval < time.Second {
		return cfg, errors.New("INTERVAL must be at least 1s")
	}

	// A token in a file keeps the secret out of `systemctl show` and the
	// process environment.
	if path := os.Getenv("HOST_TOKEN_FILE"); path != "" {
		raw, err := os.ReadFile(path)
		if err != nil {
			return cfg, fmt.Errorf("HOST_TOKEN_FILE: %w", err)
		}
		cfg.Token = strings.TrimSpace(string(raw))
	}

	if stdoutOnly {
		return cfg, nil
	}
	if cfg.APIURL == "" {
		return cfg, errors.New("API_URL is required, e.g. http://monitor.tailnet.ts.net:8080")
	}
	if cfg.Token == "" {
		return cfg, errors.New("HOST_TOKEN or HOST_TOKEN_FILE is required (create one with `php artisan host:create`)")
	}
	return cfg, nil
}

func envOr(name, fallback string) string {
	if v := os.Getenv(name); v != "" {
		return v
	}
	return fallback
}

func envDuration(name string, fallback time.Duration) (time.Duration, error) {
	raw := os.Getenv(name)
	if raw == "" {
		return fallback, nil
	}
	d, err := time.ParseDuration(raw)
	if err != nil {
		return 0, fmt.Errorf("%s: %w (use a value like 30s or 15m)", name, err)
	}
	return d, nil
}
