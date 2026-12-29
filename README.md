# 🌦️ Alpine Linux Weather Parser Docker Service

A lightweight, containerized PHP + Nginx service designed for Alpine Linux. It fetches localized National Weather Service (NWS) DWML forecast data, parses it, and automatically serves the output over **HTTPS** (with automatic HTTP-to-HTTPS redirection).

This tool is highly optimized for NAS environments and Alpine Linux hosts, providing both a responsive HTML dashboard and a plain-text format suited for NVR video overlays while keeping configuration and TLS certificates in persistent storage outside the container.

## ✨ Features

* **Dockerized Hardened Runtime:** Packages PHP 8.5, Nginx, OpenSSL, and `tini` inside an **Alpine Linux 3.25** container (`weather-parser:latest`) running as a dedicated non-root user (`UID/GID 10001`) with a read-only root filesystem, dropped Linux capabilities (`--cap-drop=ALL`), `no-new-privileges`, resource limits, and a built-in HTTPS healthcheck.
* **HTTPS & Strict Web Security:** Serves the dashboard and text output over HTTPS (HTTP/2, TLS 1.2/1.3 with modern AEAD ciphers) via Nginx, automatically redirects HTTP requests (and plain HTTP requests sent to the HTTPS port) to HTTPS, enforces strict Content Security Policy (self-contained CSS and externalized `app.js` with no external CDN scripts/styles), and sends security headers (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, plus HSTS when using a CA-signed certificate).
* **Persistent Storage Outside the Container:** Configuration (`/opt/weather-parser.conf`) and TLS certificates (`/opt/weather-parser/certs`) live on the host so settings and certificates survive reboots, container recreations, and image rebuilds.
* **Auto-Refreshed X.509 or Custom TLS PEM:** On every container start, validates any existing combined PEM file (X.509 certificate and private key: format, key match, validity dates, and domain match). Valid CA-signed/custom PEM certificates are applied directly; missing, invalid, expired, expiring-soon, or mismatched self-signed certificates are automatically refreshed for the server's DNS domain name.
* **Server DNS Domain Matching:** Automatically resolves the host's DNS domain name (via reverse DNS PTR lookup, FQDN, or `/etc/resolv.conf` search domain) and configures both the TLS certificate (`CN` and `SAN`) and Nginx (`server_name` and HTTPS redirects) to match it.
* **Native OpenRC Integration:** Managed via Alpine's `rc-service weather-parser` init script with automatic `docker` dependency ordering and Alpine `lbu` tracking support.
* **Multi-Format Output:** Generates a self-contained responsive web page (`index.html` + `app.js`), live refresh timestamp (`lastUpdate`), and plain-text output (`nvr-display.txt`).
* **Current-Day Air Quality Index (AQI):** Displays today's US EPA AQI with official 6-tier AirNow color coding (Good through Hazardous), health guidance, primary pollutant, and a visual scale bar. Uses the official AirNow API when `AIRNOW_API_KEY` is configured, and automatically falls back to the keyless Open-Meteo US EPA AQI API out of the box.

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
* `AIRNOW_API_KEY` *(optional)*: Free API key from [AirNow API](https://docs.airnowapi.org/) to fetch current-day AQI directly from EPA AirNow observations. If omitted, the service automatically fetches US EPA AQI from Open-Meteo with no API key required.

After modifying `/opt/weather-parser.conf`, restart the service to apply changes:

```bash
rc-service weather-parser restart
```

You can view the dashboard at `https://<YOUR_HOST_IP>:8443` (or `http://<YOUR_HOST_IP>:8080`, which redirects to HTTPS).

### TLS Certificates & Server DNS Domain

On every container startup, `docker-entrypoint.sh` resolves the server's DNS domain name (or uses `SERVER_DOMAIN` if set in `/opt/weather-parser.conf`), configures Nginx `server_name` and HTTP-to-HTTPS redirects for that domain, and validates the certificate in `SSL_CERT_DIR` (`/opt/weather-parser/certs`):

* **Existing CA-signed / custom PEM certificates:** Place a single combined PEM file containing both the X.509 certificate (or full chain) and its private key at `/opt/weather-parser/certs/server.pem` (or set a custom container path via `SSL_PEM_FILE`). If valid X.509 with valid dates and a matching private key, the existing PEM is applied directly to the HTTPS connection.
* **Auto-generated self-signed PEM:** If no valid PEM is present—or if an existing self-signed certificate is expired, not yet valid, expiring within 30 days (`SSL_RENEW_DAYS`), missing a SAN, or does not match the resolved server DNS domain—a fresh X.509 v3 ECDSA P-256 certificate and private key (valid for 365 days by default, `SSL_CERT_DAYS`) are generated automatically and saved into `server.pem` with the server's DNS domain in `CN` and `subjectAltName`.

To use your own certificate (for example, from an internal CA or Let's Encrypt), combine your certificate chain and private key into `/opt/weather-parser/certs/server.pem` (with `chmod 600`) and restart the service. The OpenRC init script automatically sets the required ownership and permissions for `/opt/weather-parser.conf` (`root:10001`, `0640`), `SSL_CERT_DIR` (`10001:10001`, `0700` with `0600` PEM), and `OUTPUT_DIR` (`10001:10001`):

```bash
cat fullchain.pem privkey.pem > /opt/weather-parser/certs/server.pem
chmod 600 /opt/weather-parser/certs/server.pem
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
