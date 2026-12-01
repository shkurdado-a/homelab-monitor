package main

import (
	"context"
	"log/slog"
	"math"
	"time"

	"github.com/shkurdado-a/homelab-monitor/agent/internal/collect"
	"github.com/shkurdado-a/homelab-monitor/agent/internal/docker"
	"github.com/shkurdado-a/homelab-monitor/agent/internal/report"
	"github.com/shkurdado-a/homelab-monitor/agent/internal/update"
)

type collector struct {
	docker  *docker.Client
	updates *collect.Updates
	log     *slog.Logger
	// executor is nil unless update commands are enabled on this host.
	executor *update.Executor

	dockerDown bool // remembered so the outage is logged once, not every cycle
}

// prime takes the first reading of every cumulative CPU counter.
func (c *collector) prime(ctx context.Context) {
	collect.Prime()
	_, _ = c.docker.Containers(ctx)
}

func (c *collector) report(ctx context.Context) report.Report {
	now := time.Now().UTC().Truncate(time.Second)
	host := collect.Sample(ctx)
	pending := c.updates.Pending(ctx)

	containers, err := c.docker.Containers(ctx)
	dockerUp := err == nil
	if !dockerUp && !c.dockerDown {
		c.log.Warn("docker is unreachable, reporting host metrics only", "error", err)
	}
	if dockerUp && c.dockerDown {
		c.log.Info("docker is reachable again")
	}
	c.dockerDown = !dockerUp

	r := build(now, host, pending, containers, dockerUp)
	if c.executor != nil {
		r.State.UpdatesEnabled = true
		if r.State.Containers != nil {
			// Same order as `containers`: build keeps it.
			for i := range *r.State.Containers {
				ct := &containers[i]
				(*r.State.Containers)[i].Updatable = c.executor.Updatable(ct) == nil
				(*r.State.Containers)[i].RollbackAvailable = c.executor.RollbackAvailable(ct)
			}
		}
	}
	return r
}

// build turns raw samples into the wire format. It is a pure function so the
// mapping can be tested without a host or a Docker daemon.
func build(now time.Time, host collect.Host, pending *[]collect.Package, containers []docker.Container, dockerUp bool) report.Report {
	metrics := []report.Metric{}
	add := func(name string, value *float64, labels map[string]string) {
		if value != nil && !math.IsNaN(*value) && !math.IsInf(*value, 0) {
			metrics = append(metrics, report.Metric{Name: name, Value: round(*value), Labels: labels})
		}
	}

	add("cpu.usage_pct", host.CPUPercent, nil)
	add("cpu.temp_c", host.CPUTempC, nil)
	add("mem.used_pct", host.MemUsedPercent, nil)
	for _, d := range host.Disks {
		add("disk.used_pct", &d.UsedPercent, map[string]string{"mount": d.Mount})
	}

	state := report.State{
		OS:             host.OS,
		UptimeSec:      host.UptimeSec,
		Load:           [3]float64{round(host.Load[0]), round(host.Load[1]), round(host.Load[2])},
		RebootRequired: host.RebootRequired,
	}
	if pending != nil {
		// The count stays exact even when the list is cut.
		count := len(*pending)
		state.PendingUpdates = &count
		list := make([]report.Package, 0, min(count, maxPackages))
		for _, p := range (*pending)[:min(count, maxPackages)] {
			list = append(list, report.Package{Name: p.Name, Current: p.Current, New: p.New})
		}
		state.Packages = &list
	}

	if dockerUp {
		list := make([]report.Container, 0, len(containers))
		for _, ct := range containers {
			list = append(list, report.Container{
				ID:          ct.ID,
				Name:        ct.Name,
				Project:     optional(ct.Project),
				Service:     optional(ct.Service),
				Image:       ct.Image,
				ImageDigest: optional(ct.ImageDigest),
				Status:      ct.Status,
				Restarts:    ct.Restarts,
				StartedAt:   ct.StartedAt,
				FinishedAt:  ct.FinishedAt,
				ExitCode:    ct.ExitCode,

				ImageVersion: optional(ct.ImageVersion),
				ImageSource:  optional(ct.ImageSource),
			})
			if ct.Usage != nil {
				labels := map[string]string{"container": ct.Name}
				if ct.Project != "" {
					labels["project"] = ct.Project
				}
				add("container.cpu_pct", &ct.Usage.CPUPercent, labels)
				add("container.mem_mb", &ct.Usage.MemoryMB, labels)
			}
		}
		state.Containers = &list
	}

	return report.Report{CollectedAt: now, Metrics: metrics, State: state}
}

// maxPackages bounds the package list in one report.
const maxPackages = 300

func optional(s string) *string {
	if s == "" {
		return nil
	}
	return &s
}

// round keeps two decimals: more precision is noise and bloats the payload.
func round(v float64) float64 {
	return math.Round(v*100) / 100
}
