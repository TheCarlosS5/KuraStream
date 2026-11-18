#!/usr/bin/env bash
# ==============================================================================
# test_production_stack.sh - True Production Stack Smoke Harness (Linux/Docker)
#
# Validates KuraStream end-to-end behind Nginx + PHP-FPM:
# 1. Package Preparation (MediaStation)
# 2. Poisoned Package Import (PreparedMediaImporter + 0 FFmpeg calls guarantee)
# 3. Live Nginx + Poisoned FPM HTTP Streaming & Security Verification
# 4. Normal FPM Rejection of Unprepared Multipart Admin Upload
# ==============================================================================

set -euo pipefail

# --- 1. Platform & Requirement Preflight Checks ---
if [ "$(uname -s)" != "Linux" ]; then
    echo "::error::test_production_stack.sh is a Linux-only production harness (current OS: $(uname -s))."
    exit 1
fi

command -v docker >/dev/null 2>&1 || {
    echo "::error::Docker is required to run the production stack harness."
    exit 1
}

# Database safety check: refuse any database not ending in _test
DB_NAME="${DB_NAME:-kurastream_test}"
case "$DB_NAME" in
    *_test) ;;
    *)
        echo "::error::Refusing to run: DB_NAME ('$DB_NAME') must end with '_test' to prevent data loss."
        exit 1
        ;;
esac

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_USER="${DB_USER:-kurastream}"
DB_PASS="${DB_PASS:-testpassword}"

NGINX_PORT="${KURA_PORT:-3001}"
API_PORT="${KURA_API_PORT:-9000}"
STREAM_PORT="${KURA_STREAM_PORT:-9001}"

SKIP_BUILD=0
BUILD_NETWORK="${KURA_BUILD_NETWORK:-}"

while [ $# -gt 0 ]; do
    case "$1" in
        --skip-build)
            SKIP_BUILD=1
            shift
            ;;
        --build-network)
            BUILD_NETWORK="$2"
            shift 2
            ;;
        --build-network=*)
            BUILD_NETWORK="${1#*=}"
            shift
            ;;
        --help|-h)
            echo "Usage: $0 [--skip-build] [--build-network <network>]"
            echo "Environment variables:"
            echo "  DB_HOST, DB_PORT, DB_NAME (must end in _test), DB_USER, DB_PASS"
            echo "  KURA_PORT (default: 3001)"
            echo "  KURA_BUILD_NETWORK (e.g. 'host' if Docker daemon lacks bridge)"
            exit 0
            ;;
        *)
            echo "::error::Unknown argument '$1'"
            exit 1
            ;;
    esac
done

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

# --- 2. Isolated Workspace & Trap Cleanup ---
WORK_DIR=$(mktemp -d "${TMPDIR:-/tmp}/kura_smoke.XXXXXX")
touch "$WORK_DIR/.smoke_marker"

CONTAINER_SUFFIX=$(head -c 6 /dev/urandom | od -An -tx1 | tr -d ' \n')
APP_CONTAINER="kura_smoke_app_${CONTAINER_SUFFIX}"
NGINX_CONTAINER="kura_smoke_nginx_${CONTAINER_SUFFIX}"
FIXTURE_CONTAINER="kura_smoke_fixture_${CONTAINER_SUFFIX}"

DB_CLEANED=0
COMMON_ENV=()
COMMON_MOUNTS=()

cleanup() {
    local exit_code=$?
    trap - EXIT INT TERM
    set +e
    echo "Cleaning up containers and temporary smoke directory..."

    # Allow harness DB cleanup from trap on failure if state exists, preserving original exit code
    if [ "${DB_CLEANED:-0}" -eq 0 ] && [ -n "${WORK_DIR:-}" ] && [ -f "$WORK_DIR/smoke/.smoke_marker" ] && [ -f "$WORK_DIR/smoke/state.json" ] && [ "${#COMMON_ENV[@]}" -gt 0 ]; then
        echo "Running database fixture cleanup from trap..."
        docker exec --user kurastream "$FIXTURE_CONTAINER" \
            php /kura-tests/prepared_deploy_smoke.php --cleanup --work-dir /kura-smoke >/dev/null 2>&1 || true
        DB_CLEANED=1
    fi

    if [ -n "$WORK_DIR" ] && [ -f "$WORK_DIR/.smoke_marker" ]; then
        docker exec "$FIXTURE_CONTAINER" sh -c 'test -f /work/.smoke_marker && rm -rf /work/.smoke_marker /work/*' >/dev/null 2>&1 || true
        rm -rf "$WORK_DIR" >/dev/null 2>&1 || true
    fi
    docker stop "$APP_CONTAINER" "$NGINX_CONTAINER" "$FIXTURE_CONTAINER" >/dev/null 2>&1 || true
    docker rm -f "$APP_CONTAINER" "$NGINX_CONTAINER" "$FIXTURE_CONTAINER" >/dev/null 2>&1 || true
    exit "$exit_code"
}
trap cleanup EXIT INT TERM

# Create subdirectories for mounting
mkdir -p "$WORK_DIR/smoke" "$WORK_DIR/library" "$WORK_DIR/cache/subtitles" "$WORK_DIR/packages"
touch "$WORK_DIR/smoke/.smoke_marker"
chmod -R 0777 "$WORK_DIR" || true

# Generate cryptographic secrets for this run (never printed to logs/argv)
export JWT_SECRET=$(openssl rand -hex 32)
export KURA_DELIVERY_SECRET=$(openssl rand -hex 32)
export KURA_PRODUCTION_SMOKE=1
export KURA_APP_DIR=/app
export KURA_SMOKE_WORK=/kura-smoke
export DB_NAME
export DB_HOST
export DB_PORT
export DB_USER
export DB_PASS

# Common environment variables for all test container invocations
COMMON_ENV=(
    -e KURA_PRODUCTION_SMOKE=1
    -e KURA_APP_DIR=/app
    -e KURA_SMOKE_WORK=/kura-smoke
    -e DB_HOST
    -e DB_PORT
    -e DB_NAME
    -e DB_USER
    -e DB_PASS
    -e JWT_SECRET
    -e KURA_DELIVERY_SECRET
)

# Common volume mounts for test container invocations
COMMON_MOUNTS=(
    -v "$WORK_DIR/smoke:/kura-smoke"
    -v "$REPO_DIR/tests/fixtures:/kura-tests:ro"
    -v "$WORK_DIR/packages:/kura-packages"
    -v "$WORK_DIR/library:/app/library"
    -v "$WORK_DIR/cache:/var/cache/kurastream"
)

# --- 3. Docker Builds and Security Audit (Non-Root & Sensitive File Exclusion) ---
if [ "$SKIP_BUILD" -eq 0 ]; then
    BUILD_OPT=""
    if [ -n "$BUILD_NETWORK" ]; then
        BUILD_OPT="--network=$BUILD_NETWORK"
        echo "Using build network: $BUILD_NETWORK"
    fi

    echo "Building application image (kurastream:test)..."
    if [ -n "$BUILD_OPT" ]; then
        docker build "$BUILD_OPT" -t kurastream:test "$REPO_DIR"
        echo "Building nginx front-end image (kurastream-nginx:test)..."
        docker build "$BUILD_OPT" -t kurastream-nginx:test -f "$REPO_DIR/docker/nginx.Dockerfile" "$REPO_DIR"
    else
        docker build -t kurastream:test "$REPO_DIR"
        echo "Building nginx front-end image (kurastream-nginx:test)..."
        docker build -t kurastream-nginx:test -f "$REPO_DIR/docker/nginx.Dockerfile" "$REPO_DIR"
    fi
fi

# Reuse one fixture container while retaining separate PHP processes for sender,
# poisoned receiver and HTTP checks. Large images are expensive to clone on vfs.
echo "Starting isolated fixture runner..."
docker run -d --name "$FIXTURE_CONTAINER" --network host \
    "${COMMON_ENV[@]}" "${COMMON_MOUNTS[@]}" \
    -v "$WORK_DIR:/work" --entrypoint sleep kurastream:test infinity >/dev/null

echo "Verifying application non-root execution..."
USER_ID=$(docker exec "$FIXTURE_CONTAINER" id -u kurastream)
GROUP_ID=$(docker exec "$FIXTURE_CONTAINER" id -g kurastream)
if [ "$USER_ID" = "0" ]; then
    echo "::error::The application user is root (UID 0), must be non-root"
    exit 1
fi
docker exec "$FIXTURE_CONTAINER" grep -q '^user = kurastream' /usr/local/etc/php-fpm.d/10-api.conf
docker exec "$FIXTURE_CONTAINER" chown -R "$USER_ID:$GROUP_ID" /work/smoke /work/packages /work/library /work/cache
echo "Verified non-root application user (UID $USER_ID)"

echo "Verifying packaging security (commit 9d6c0eb rules: no baked credentials/deploy scripts)..."
docker exec "$FIXTURE_CONTAINER" sh -c '
    set -e
    test -f /app/php_backend/router.php || { echo "::error::Required router.php missing from /app"; exit 1; }
    test -f /app/php_backend/worker.php || { echo "::error::Required worker.php missing from /app"; exit 1; }
    test -f /app/docker/entrypoint.sh || { echo "::error::Required entrypoint.sh missing from /app"; exit 1; }
    for forbidden in /app/deploy_remote.py /app/.env /app/.env.* /app/apikeys.txt /app/scripts/*.py; do
        if [ -e "$forbidden" ]; then
            echo "::error::Forbidden file baked into image: $forbidden"
            exit 1
        fi
    done
    echo "Verified packaging security: sensitive files absent, required runtime files present"
'

# Health polling helper supporting curl, wget, or container PHP fallback
check_health() {
    local port="$1"
    if command -v curl >/dev/null 2>&1; then
        curl -s -o /dev/null -w "%{http_code}" "http://127.0.0.1:${port}/api/health" 2>/dev/null || true
    elif command -v wget >/dev/null 2>&1; then
        if wget -S --spider "http://127.0.0.1:${port}/api/health" 2>&1 | grep -q "HTTP/.* 200"; then
            echo "200"
        else
            echo "000"
        fi
    else
        docker exec --user kurastream "$FIXTURE_CONTAINER" php -r "
            \$ch = @curl_init('http://127.0.0.1:${port}/api/health');
            if (\$ch) {
                curl_setopt(\$ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt(\$ch, CURLOPT_TIMEOUT, 2);
                curl_exec(\$ch);
                echo (string)curl_getinfo(\$ch, CURLINFO_HTTP_CODE);
                curl_close(\$ch);
            }
        " 2>/dev/null || true
    fi
}

# --- 4. Phase 1: Prepare Media Package (PC Station Emulation) ---
echo "--- [Phase 1/5] Preparing 2s MKV Media Package via MediaStation ---"
docker exec -e KURA_ALLOW_MEDIA_PROCESSING=1 --user kurastream "$FIXTURE_CONTAINER" \
    php /kura-tests/prepared_deploy_smoke.php --prepare --work-dir /kura-smoke --output-dir /kura-packages
docker exec --user kurastream "$FIXTURE_CONTAINER" test -w /kura-smoke/poison.log

# --- 5. Phase 2: Separate Process Poisoned Import (Receiver Emulation) ---
echo "--- [Phase 2/5] Importing Package with Poisoned FFmpeg into /app/library ---"
docker exec --user kurastream "$FIXTURE_CONTAINER" \
    php -d auto_prepend_file=/kura-tests/prepared_ffmpeg_poison.php \
        /kura-tests/prepared_deploy_smoke.php --import --work-dir /kura-smoke --library-dir /app/library

# --- 6. Phase 3: Start Production Stack (Nginx + Poisoned FPM) ---
echo "--- [Phase 3/5] Starting Production Stack (Nginx + Poisoned FPM) ---"
docker run -d --name "$APP_CONTAINER" --network host \
    "${COMMON_ENV[@]}" \
    "${COMMON_MOUNTS[@]}" \
    kurastream:test php-fpm --nodaemonize -d auto_prepend_file=/kura-tests/prepared_ffmpeg_poison.php

docker run -d --name "$NGINX_CONTAINER" --network host \
    -e KURA_PORT="$NGINX_PORT" \
    -e KURA_API_UPSTREAM="127.0.0.1:${API_PORT}" \
    -e KURA_STREAM_UPSTREAM="127.0.0.1:${STREAM_PORT}" \
    -e KURA_LIBRARY_DIR=/app/library \
    -v "$WORK_DIR/library:/app/library:ro" \
    kurastream-nginx:test

# Wait for stack readiness
READY=0
for i in $(seq 1 30); do
    STATUS=$(check_health "$NGINX_PORT")
    if [ "$STATUS" = "200" ]; then
        READY=1
        echo "Production stack healthy (HTTP 200) on attempt $i"
        break
    fi
    sleep 1
done

if [ "$READY" -ne 1 ]; then
    echo "::error::Stack failed to become healthy within 30 seconds"
    docker logs "$APP_CONTAINER" || true
    docker logs "$NGINX_CONTAINER" || true
    exit 1
fi

# Run comprehensive HTTP checks against Nginx (prepared streaming, range, variants, fonts, poison absent)
echo "Running HTTP Prepared Media Stack Verification..."
docker exec --user kurastream "$FIXTURE_CONTAINER" \
    php /kura-tests/prepared_deploy_smoke.php --check --work-dir /kura-smoke --nginx-url "http://127.0.0.1:${NGINX_PORT}"

# --- 7. Phase 4: Unprepared Upload Rejection (Restart with Normal FPM) ---
echo "--- [Phase 4/5] Verifying /api/import rejects unprepared media ---"
docker stop "$APP_CONTAINER" >/dev/null 2>&1
docker rm "$APP_CONTAINER" >/dev/null 2>&1

docker run -d --name "$APP_CONTAINER" --network host \
    "${COMMON_ENV[@]}" \
    "${COMMON_MOUNTS[@]}" \
    kurastream:test

# Wait for stack readiness again
READY_UPLOAD=0
for i in $(seq 1 20); do
    STATUS=$(check_health "$NGINX_PORT")
    if [ "$STATUS" = "200" ]; then
        READY_UPLOAD=1
        break
    fi
    sleep 1
done

if [ "$READY_UPLOAD" -ne 1 ]; then
    echo "::error::Stack failed to become healthy for upload test within 20 seconds"
    docker logs "$APP_CONTAINER" || true
    docker logs "$NGINX_CONTAINER" || true
    exit 1
fi

docker exec --user kurastream "$FIXTURE_CONTAINER" \
    php /kura-tests/prepared_deploy_smoke.php --check-upload --work-dir /kura-smoke --nginx-url "http://127.0.0.1:${NGINX_PORT}"

# --- 8. Phase 5: Database Cleanup ---
echo "--- [Phase 5/5] Database Cleanup ---"
docker exec --user kurastream "$FIXTURE_CONTAINER" \
    php /kura-tests/prepared_deploy_smoke.php --cleanup --work-dir /kura-smoke
DB_CLEANED=1

echo "=============================================================================="
echo "SUCCESS: Production Stack Harness completed with 0 errors!"
echo "=============================================================================="
exit 0
