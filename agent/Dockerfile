# syntax=docker/dockerfile:1

# The agent normally runs as a plain binary under systemd (see deploy/).
# This image exists for the local dev stack and for hosts where a container
# is more convenient; it needs the host's /proc, /sys, /etc/os-release and the
# Docker socket mounted in, see dev/docker-compose.yml. It cannot count apt
# upgrades: there is no apt-get inside.

FROM golang:1.27-alpine AS build
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY . .
ARG VERSION=dev
RUN CGO_ENABLED=0 go build -trimpath -ldflags "-s -w -X main.version=${VERSION}" -o /agent .

FROM scratch
# CA certificates for an API behind HTTPS.
COPY --from=build /etc/ssl/certs/ca-certificates.crt /etc/ssl/certs/
COPY --from=build /agent /agent
ENTRYPOINT ["/agent"]
