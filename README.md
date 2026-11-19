# 🌦️ Alpine Linux Weather Parser Docker Service

A lightweight, containerized PHP + Nginx service designed for Alpine Linux. It fetches localized National Weather Service (NWS) DWML forecast data, parses it, and automatically serves the output over **HTTPS** (with automatic HTTP-to-HTTPS redirection).

This tool is highly optimized for NAS environments and Alpine Linux hosts, providing both a responsive HTML dashboard and a plain-text format suited for NVR video overlays while keeping configuration and TLS certificates in persistent storage outside the container.

## ✨ Features

* **Dockerized Runtime:** Packages PHP, Nginx, and OpenSSL inside an Alpine-based container (`weather-parser:latest`) for consistent operation across hosts and upgrades.
* **HTTPS with Automatic Redirect:** Serves the dashboard and text output over HTTPS via Nginx and automatically redirects HTTP requests (and plain HTTP requests sent to the HTTPS port) to HTTPS.
* **Persistent Storage Outside the Container:** Configuration (`/opt/weather-parser.conf`) and TLS certificates (`/opt/weather-parser/certs`) live on the host so settings and certificates survive reboots, container recreations, and image rebuilds.
* **Auto-Generated or Custom TLS Certificates:** Automatically generates a persistent self-signed certificate on first setup, or lets you drop your own `server.crt` and `server.key` into `/opt/weather-parser/certs`.
* **Native OpenRC Integration:** Managed via Alpine's `rc-service weather-parser` init script with automatic `docker` dependency ordering and Alpine `lbu` tracking support.
* **Multi-Format Output:** Generates a Bootstrap-styled web page (`index.html`), live refresh timestamp (`lastUpdate`), and plain-text output (`nvr-display.txt`).

## 📋 Prerequisites

This setup targets **Alpine Linux** with OpenRC. The installation script will automatically install and start the following host prerequisites:
* `docker`
* `git`
* `openssl`
* `ca-certificates`
* `terminus-font`

## 🚀 Fresh Installation

Run the following as root (or using `sudo`):

```bash
wget -qO- https://raw.githubusercontent.com/gpocali/weather-parser/main/setup.sh | sh -s -- --install
```

**Post-Installation:**
By default, a fresh install creates `/opt/weather-parser.conf` with coordinates for New York City. Edit `/opt/weather-parser.conf` to set your location and ports, then restart the service:

```bash
nano /opt/weather-parser.conf
rc-service weather-parser restart
```

If using a diskless Alpine install, persist your changes:

```bash
lbu commit -d
```

## 🔄 Migrating an Existing Script-Based Installation

If you previously installed `weather-parser` using the legacy host-script `setup.sh`, use the temporary `migrate-to-docker.sh` script to convert your installation to Docker with HTTPS while preserving your existing `/opt/weather-parser.conf` (or migrating `/etc/weather-parser.conf`):

```bash
wget -qO- https://raw.githubusercontent.com/gpocali/weather-parser/main/migrate-to-docker.sh | sh
```

The migration script will:
1. Back up your existing configuration to `/opt/weather-parser.conf.pre-docker.bak` and append `HTTPS_PORT` and `SSL_CERT_DIR` defaults if missing.
2. Stop the legacy `weather-parser` PHP and `darkhttpd` processes and remove `/usr/libexec/weather-parser.php` and legacy host packages (`darkhttpd`, `php`, etc.).
3. Install Docker dependencies, generate initial TLS certificates in `/opt/weather-parser/certs`, build the Docker image, and register/start the new OpenRC Docker service.

## ⚙️ Configuration

All persistent settings live outside the container in `/opt/weather-parser.conf`:

```ini
# /opt/weather-parser.conf
TIMEZONE="US/Eastern"
LATITUDE="40.869"
LONGITUDE="-73.5295"
OUTPUT_DIR="/var/www/weather"
WEB_PORT="8080"
HTTPS_PORT="8443"
SSL_CERT_DIR="/opt/weather-parser/certs"
GIT_REPO="https://github.com/gpocali/weather-parser.git"
```

* `WEB_PORT`: HTTP port that redirects all traffic (`301`) to `HTTPS_PORT`. Set equal to `HTTPS_PORT` or leave empty to disable the separate HTTP redirect listener.
* `HTTPS_PORT`: HTTPS port served by Nginx inside the container.
* `SSL_CERT_DIR`: Host directory mounted to `/etc/weather-parser/certs` inside the container.
* `OUTPUT_DIR`: Host directory mounted into the container for generated `index.html`, `nvr-display.txt`, and `lastUpdate`.

After modifying `/opt/weather-parser.conf`, restart the service to apply changes:

```bash
rc-service weather-parser restart
```

You can view the dashboard at `https://<YOUR_HOST_IP>:8443` (or `http://<YOUR_HOST_IP>:8080`, which redirects to HTTPS).

### Using Custom TLS Certificates

By default, a self-signed certificate is generated at:
* `/opt/weather-parser/certs/server.crt`
* `/opt/weather-parser/certs/server.key`

To use your own certificate (for example, from an internal CA or Let's Encrypt), replace `server.crt` and `server.key` in `/opt/weather-parser/certs/` and restart the service:

```bash
rc-service weather-parser restart
```

## 🛠️ Service Management & Updates

Manage the containerized service with standard OpenRC commands:

* **Start the service:** `rc-service weather-parser start`
* **Stop the service:** `rc-service weather-parser stop`
* **Restart the service:** `rc-service weather-parser restart`
* **Check status:** `rc-service weather-parser status`

### Updating the Service

Pull the latest repository changes, update the init script, rebuild the Docker image, and restart the container using either:

```bash
rc-service weather-parser update
```

or:

```bash
wget -qO- https://raw.githubusercontent.com/gpocali/weather-parser/main/setup.sh | sh -s -- --update
```

Your `/opt/weather-parser.conf` and `/opt/weather-parser/certs` files remain untouched across updates and container rebuilds.

## 🗑️ Uninstallation

To stop and remove the OpenRC service, Docker container, Docker image, cloned source directory, MOTD entries, and generated web assets (while keeping `/opt/weather-parser.conf` and `/opt/weather-parser/certs` intact):

```bash
wget -qO- https://raw.githubusercontent.com/gpocali/weather-parser/main/setup.sh | sh -s -- --uninstall
```
