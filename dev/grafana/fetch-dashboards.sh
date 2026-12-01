#!/bin/sh
# Downloads community dashboards from grafana.com into the volume Grafana
# reads at startup. Runs once per `make up`; a dashboard that is already
# there is kept, so the stack also starts offline.
set -eu

dir=/dashboards
mkdir -p "$dir"

fetch() {
    id=$1 file=$2
    if [ -s "$dir/$file" ]; then
        echo "$file: already present"
        return
    fi
    echo "$file: downloading dashboard $id"
    # Dashboards exported for sharing reference the datasource through an
    # input variable; provisioning has no import step, so point it at the
    # provisioned datasource uid directly.
    if wget -q -O - "https://grafana.com/api/dashboards/$id/revisions/latest/download" \
        | sed 's/\${DS_PROMETHEUS}/prometheus/g' > "$dir/$file.tmp"; then
        mv "$dir/$file.tmp" "$dir/$file"
    else
        rm -f "$dir/$file.tmp"
        echo "$file: download failed, Grafana will start without it" >&2
    fi
}

fetch 1860 node-exporter-full.json
