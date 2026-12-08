#!/usr/bin/env bash
# Installs and starts the Gotenberg renderer for page2pdf with Docker Compose.
#
#   bin/install-renderer.sh [--basic-auth] [--version 9.x.y] [--port 3000] [--no-pull]
#
# What it does:
#   1. Checks that Docker and the Compose plugin are installed and running.
#   2. Creates docker/.env from docker/.env.example (mode 600) if it is missing.
#   3. With --basic-auth, generates renderer credentials into docker/.env and
#      prints the matching lines for the API's .env.
#   4. Pulls the pinned image and starts the service (port bound to 127.0.0.1).
#   5. Waits until GET /health reports "up".
#
# Re-running it is safe: existing settings in docker/.env are kept.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DOCKER_DIR="$ROOT/docker"
ENV_FILE="$DOCKER_DIR/.env"

BASIC_AUTH=0
VERSION=""
PORT=""
PULL=1

usage() { sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//'; exit "${1:-0}"; }

while [[ $# -gt 0 ]]; do
  case "$1" in
    --basic-auth) BASIC_AUTH=1 ;;
    --version) VERSION="${2:?--version needs a value}"; shift ;;
    --port) PORT="${2:?--port needs a value}"; shift ;;
    --no-pull) PULL=0 ;;
    -h|--help) usage 0 ;;
    *) echo "Unknown option: $1" >&2; usage 1 ;;
  esac
  shift
done

say()  { printf '\033[1m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[33mwarning:\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[31merror:\033[0m %s\n' "$*" >&2; exit 1; }

# Sets KEY=VALUE in docker/.env, replacing an existing (or commented) line.
set_env() {
  local key="$1" value="$2" tmp
  tmp="$(mktemp "$DOCKER_DIR/.env.XXXXXX")"
  if grep -Eq "^#? ?${key}=" "$ENV_FILE"; then
    awk -v k="$key" -v v="$value" '
      $0 ~ "^#? ?" k "=" { if (!done) { print k "=" v; done=1 }; next } { print }
    ' "$ENV_FILE" >"$tmp"
  else
    cat "$ENV_FILE" >"$tmp"
    printf '%s=%s\n' "$key" "$value" >>"$tmp"
  fi
  chmod 600 "$tmp"
  mv "$tmp" "$ENV_FILE"
}

get_env() { grep -E "^$1=" "$ENV_FILE" 2>/dev/null | tail -n1 | cut -d= -f2- || true; }

# 1. Prerequisites -----------------------------------------------------------
command -v docker >/dev/null 2>&1 || die "Docker is not installed. Install Docker Engine (Linux) or Docker Desktop (macOS): https://docs.docker.com/engine/install/"
docker compose version >/dev/null 2>&1 || die "The Docker Compose plugin is missing (need 'docker compose', v2)."
docker info >/dev/null 2>&1 || die "Cannot reach the Docker daemon. Start Docker, or add this user to the docker group."
command -v curl >/dev/null 2>&1 || die "curl is required for the health check."

# 2. Settings ----------------------------------------------------------------
if [[ ! -f "$ENV_FILE" ]]; then
  say "Creating docker/.env from docker/.env.example"
  install -m 600 "$DOCKER_DIR/.env.example" "$ENV_FILE"
fi
chmod 600 "$ENV_FILE"

[[ -n "$VERSION" ]] && { [[ "$VERSION" =~ ^9\.[0-9]+\.[0-9]+$ ]] || die "--version must be an exact Gotenberg 9 version such as 9.11.0"; set_env GOTENBERG_VERSION "$VERSION"; }
[[ -n "$PORT" ]] && { [[ "$PORT" =~ ^[0-9]+$ ]] || die "--port must be a number"; set_env GOTENBERG_PORT "$PORT"; }

# 3. Basic auth --------------------------------------------------------------
if [[ $BASIC_AUTH -eq 1 ]]; then
  if [[ -z "$(get_env PAGE2PDF_RENDERER_PASSWORD)" ]]; then
    say "Generating renderer basic auth credentials"
    set_env PAGE2PDF_RENDERER_USER "page2pdf"
    set_env PAGE2PDF_RENDERER_PASSWORD "$(openssl rand -hex 24 2>/dev/null || LC_ALL=C tr -dc 'a-f0-9' </dev/urandom | head -c 48)"
  fi
  set_env COMPOSE_FILE "compose.yaml:compose.basic-auth.yaml"
fi

PORT="$(get_env GOTENBERG_PORT)"; PORT="${PORT:-3000}"
VERSION="$(get_env GOTENBERG_VERSION)"; VERSION="${VERSION:-9.11.0}"

# 4. Start -------------------------------------------------------------------
cd "$DOCKER_DIR"
docker compose config --quiet || die "docker/compose.yaml or docker/.env is invalid."

if [[ $PULL -eq 1 ]]; then
  say "Pulling gotenberg/gotenberg:${VERSION}-chromium"
  docker compose pull --quiet
fi
say "Starting the renderer"
docker compose up -d --remove-orphans

published="$(docker compose port renderer 3000 2>/dev/null || true)"
case "$published" in
  127.0.0.1:*) ;;
  *) warn "Renderer port is published as '${published:-unknown}', not on 127.0.0.1. Fix docker/compose.yaml before going live." ;;
esac

# 5. Health ------------------------------------------------------------------
auth=()
if [[ "$(get_env COMPOSE_FILE)" == *basic-auth* ]]; then
  auth=(-u "$(get_env PAGE2PDF_RENDERER_USER):$(get_env PAGE2PDF_RENDERER_PASSWORD)")
fi

say "Waiting for http://127.0.0.1:${PORT}/health"
for _ in $(seq 1 60); do
  if curl -fsS ${auth[@]+"${auth[@]}"} "http://127.0.0.1:${PORT}/health" 2>/dev/null | grep -q '"status":"up"'; then
    say "Renderer is up (Gotenberg ${VERSION})."
    echo
    echo "Set these in the API's .env:"
    echo "  PAGE2PDF_RENDERER_URL=http://127.0.0.1:${PORT}"
    echo "  PAGE2PDF_RENDER_TIMEOUT=$(get_env GOTENBERG_API_TIMEOUT | tr -d 's' || echo 30)"
    if [[ ${#auth[@]} -gt 0 ]]; then
      echo "  PAGE2PDF_RENDERER_USER=$(get_env PAGE2PDF_RENDERER_USER)"
      echo "  PAGE2PDF_RENDERER_PASSWORD=<the value in docker/.env>"
    fi
    if command -v swapon >/dev/null 2>&1 && [[ -n "$(swapon --show --noheadings 2>/dev/null)" ]]; then
      warn "Swap is enabled. tmpfs and process memory can be swapped to disk: disable or encrypt swap."
    fi
    exit 0
  fi
  sleep 2
done

docker compose logs --tail 50 renderer >&2 || true
die "The renderer did not become healthy within 120 seconds (logs above)."
