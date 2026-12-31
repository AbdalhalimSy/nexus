#!/usr/bin/env bash
# Deploy origin/main to the host in deploy/host.env.
# Builds assets locally. The server needs PHP, Composer, and git. It does not need Node.
#   scripts/deploy.sh          deploy
#   scripts/deploy.sh --check  only confirm NEXUS_DEPLOY_PATH is the copy the site serves
set -euo pipefail

cd "$(dirname "$0")/.."

if [ -f deploy/host.env ]; then
    set -a
    # shellcheck disable=SC1091
    source deploy/host.env
    set +a
fi

: "${NEXUS_DEPLOY_HOST:?Set NEXUS_DEPLOY_HOST in deploy/host.env (see deploy/host.env.example)}"
: "${NEXUS_PUBLIC_URL:?Set NEXUS_PUBLIC_URL in deploy/host.env}"
case "$NEXUS_PUBLIC_URL" in
    https://*) ;;
    *) echo "NEXUS_PUBLIC_URL must start with https://" >&2; exit 1 ;;
esac

APP="${NEXUS_DEPLOY_PATH:-public_html/subdomains/nexus}"
PHP="${NEXUS_DEPLOY_PHP:-/opt/cpanel/ea-php84/root/usr/bin/php}"
COMPOSER="${NEXUS_DEPLOY_COMPOSER:-/usr/local/bin/composer.phar}"
URL="${NEXUS_PUBLIC_URL%/}"

# A health check alone passes even when the files went to a directory the site no longer
# uses. Write a random file through SSH and read it back over HTTPS before changing anything.
probe="deploy-check-$(openssl rand -hex 8).txt"
token="$(openssl rand -hex 16)"
ssh -o BatchMode=yes "$NEXUS_DEPLOY_HOST" "cd ~/'${APP}'/public && printf %s '${token}' > '${probe}' && chmod 644 '${probe}'"
served="$(curl -fsS --max-time 20 "${URL}/${probe}" 2>/dev/null || true)"
ssh -o BatchMode=yes "$NEXUS_DEPLOY_HOST" "rm -f ~/'${APP}/public/${probe}'"
if [ "$served" != "$token" ]; then
    echo "${URL} is not served from ~/${APP}/public on ${NEXUS_DEPLOY_HOST}. Fix NEXUS_DEPLOY_PATH in deploy/host.env. Nothing was deployed." >&2
    exit 1
fi
echo "Target confirmed: ${URL} is served from ~/${APP}"
if [ "${1:-}" = "--check" ]; then
    exit 0
fi

if [ -n "$(git status --porcelain)" ]; then
    echo "Working tree is not clean. Commit or stash first." >&2
    exit 1
fi
git fetch -q origin main
if [ "$(git rev-parse HEAD)" != "$(git rev-parse origin/main)" ]; then
    echo "Local HEAD differs from origin/main. Push (or pull) first so the server and the built assets match." >&2
    exit 1
fi
REV="$(git rev-parse --short HEAD)"

echo "Building assets for ${REV}..."
npm run build:herd >/dev/null

echo "Uploading assets..."
COPYFILE_DISABLE=1 tar --no-mac-metadata -C public -czf - build \
    | ssh -o BatchMode=yes "$NEXUS_DEPLOY_HOST" "cat > ~/${APP}/storage/app/build-${REV}.tgz"

echo "Deploying ${REV} on ${NEXUS_DEPLOY_HOST}..."
ssh -o BatchMode=yes "$NEXUS_DEPLOY_HOST" bash -s -- "$APP" "$PHP" "$COMPOSER" "$REV" <<'REMOTE'
set -euo pipefail
APP="$1"; PHP="$2"; COMPOSER="$3"; REV="$4"
cd ~/"$APP"

"$PHP" artisan down --retry=15 >/dev/null
trap '"$PHP" artisan up >/dev/null; echo "Deploy failed; site brought back up on the previous code where possible." >&2' ERR

git pull -q --ff-only origin main
test "$(git rev-parse --short HEAD)" = "$REV"

"$PHP" "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction --no-progress -q
"$PHP" artisan migrate --force --no-interaction

rm -rf public/build.new && mkdir public/build.new
tar -xzf "storage/app/build-${REV}.tgz" -C public/build.new --strip-components=1 2>/dev/null
rm -f "storage/app/build-${REV}.tgz"
rm -rf public/build.old && { [ -d public/build ] && mv public/build public/build.old || true; } && mv public/build.new public/build && rm -rf public/build.old

# Some hosts create files as 660. The web server must be able to read ./public.
find public -type d -exec chmod 755 {} + && find public -type f -exec chmod 644 {} +

"$PHP" artisan optimize:clear >/dev/null
"$PHP" artisan config:cache >/dev/null
"$PHP" artisan route:cache >/dev/null
"$PHP" artisan view:cache >/dev/null
"$PHP" artisan event:cache >/dev/null

trap - ERR
"$PHP" artisan up >/dev/null
echo "Live: $(git log -1 --format='%h %s')"
REMOTE

if code="$(curl -fs -o /dev/null -w '%{http_code}' "${URL}/up" 2>/dev/null)"; then
    echo "Health check: ${code}"
else
    echo "Health check failed for ${URL}/up" >&2
    exit 1
fi

entry="$(python3 -c 'import json; print(json.load(open("public/build/manifest.json"))["resources/js/main.tsx"]["file"])')"
page="$(curl -fsS --max-time 20 "${URL}/login" || true)"
case "$page" in
    *"build/${entry}"*) echo "Live build: ${REV}" ;;
    *) echo "${URL} does not serve the build of ${REV}. Check the server." >&2; exit 1 ;;
esac
