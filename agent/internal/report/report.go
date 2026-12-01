// Package report defines the JSON document the agent posts to the API.
package report

import "time"

// Report is one batch: metrics sampled at CollectedAt plus the current state.
type Report struct {
	CollectedAt time.Time `json:"collected_at"`
	Metrics     []Metric  `json:"metrics"`
	State       State     `json:"state"`
}

// Metric is a single numeric sample. Labels narrow it down to a mount point
// or a container; host-wide metrics have none.
type Metric struct {
	Name   string            `json:"name"`
	Value  float64           `json:"value"`
	Labels map[string]string `json:"labels,omitempty"`
}

// State describes the host right now. The API overwrites its copy on every
// report, so nothing here is historical.
type State struct {
	OS        string     `json:"os"`
	UptimeSec uint64     `json:"uptime_sec"`
	Load      [3]float64 `json:"load"`
	// PendingUpdates is null when the host has no apt or it could not be
	// queried: "unknown" must not look like "up to date".
	PendingUpdates *int `json:"pending_updates"`
	// Packages lists those upgrades; null together with PendingUpdates.
	Packages       *[]Package `json:"packages"`
	RebootRequired bool       `json:"reboot_required"`
	// UpdatesEnabled says that this agent accepts update commands. It is off
	// unless the operator turned it on for this host.
	UpdatesEnabled bool `json:"updates_enabled"`
	// Containers is omitted (nil) when Docker is unreachable and an empty
	// list when Docker answered and has no containers. The API marks
	// containers missing from a report as removed, so a Docker restart must
	// not be reported as "everything is gone".
	Containers *[]Container `json:"containers,omitempty"`
}

// Container is the state of one Docker container.
type Container struct {
	ID          string     `json:"id"`
	Name        string     `json:"name"`
	Project     *string    `json:"project"`
	Service     *string    `json:"service"`
	Image       string     `json:"image"`
	ImageDigest *string    `json:"image_digest"`
	Status      string     `json:"status"`
	Restarts    int        `json:"restarts"`
	StartedAt   *time.Time `json:"started_at"`
	FinishedAt  *time.Time `json:"finished_at"`
	ExitCode    *int       `json:"exit_code"`
	// ImageVersion and ImageSource are the image's OCI labels, when present.
	ImageVersion *string `json:"image_version"`
	ImageSource  *string `json:"image_source"`
	// Updatable: the agent would accept an update command for this container.
	// RollbackAvailable: it kept the previous image of an earlier update.
	Updatable         bool `json:"updatable"`
	RollbackAvailable bool `json:"rollback_available"`
}

// Package is one pending apt upgrade. Current is empty for a package that
// the upgrade would newly install.
type Package struct {
	Name    string `json:"name"`
	Current string `json:"current"`
	New     string `json:"new"`
}
