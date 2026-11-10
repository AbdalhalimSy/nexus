#!/usr/bin/env bash
# Publish HEAD to the public remote as a new commit, without this repository's history.
# The private remote keeps the full history. Refuses to publish a tree that contains
# a private-key block, a filled APP_KEY, a real-looking agent token, or any string
# listed in scripts/private/publish-denylist.txt when that file exists.
set -euo pipefail

cd "$(dirname "$0")/.."
REMOTE="${NEXUS_PUBLIC_REMOTE:-public}"

if [ -n "$(git status --porcelain)" ]; then
    echo "Working tree is not clean. Commit or stash first." >&2
    exit 1
fi
url="$(git remote get-url "$REMOTE")"

workdir="$(mktemp -d)"
trap 'rm -rf "$workdir"' EXIT
mkdir -p "$workdir/tree"
git archive HEAD | tar -x -C "$workdir/tree"

python3 - "$workdir/tree" "scripts/private/publish-denylist.txt" <<'PY'
import re
import sys
from pathlib import Path

root = Path(sys.argv[1])
extra = Path(sys.argv[2])
needles = []
if extra.is_file():
    needles = [line.strip() for line in extra.read_text().splitlines() if line.strip() and not line.startswith("#")]

token = re.compile(r"nxa_[A-Za-z0-9]{20,}")
app_key = re.compile(r"APP_KEY=base64:[A-Za-z0-9+/=]{20,}")
bad = []
for path in root.rglob("*"):
    if not path.is_file():
        continue
    rel = path.relative_to(root).as_posix()
    if path.name == ".env" or (path.name.startswith(".env.") and not path.name.endswith(".example")):
        bad.append(f"{rel}: environment file")
        continue
    data = path.read_bytes()
    pem = b"-----BEGIN "
    if pem + b"OPENSSH PRIVATE KEY-----" in data or pem + b"RSA PRIVATE KEY-----" in data or pem + b"PRIVATE KEY-----" in data:
        bad.append(f"{rel}: private key")
        continue
    text = data.decode("utf-8", errors="ignore")
    for needle in needles:
        if needle in text or needle in rel:
            bad.append(f"{rel}: private marker")
            break
    else:
        if app_key.search(text):
            bad.append(f"{rel}: filled APP_KEY")
        for match in token.finditer(text):
            if set(match.group(0)[4:]) != {"x"}:
                bad.append(f"{rel}: agent token")
                break

if bad:
    print("\n".join(bad), file=sys.stderr)
    sys.exit("Refusing to publish.")
print(f"Snapshot scan clean ({sum(1 for _ in root.rglob('*') if _.is_file())} files).")
PY

if ! git clone --quiet "$url" "$workdir/repo" 2>"$workdir/clone.err"; then
    mkdir -p "$workdir/repo"
    git -C "$workdir/repo" init -b main
    git -C "$workdir/repo" remote add origin "$url"
fi

rsync -a --delete --exclude '.git' "$workdir/tree/" "$workdir/repo/"
git -C "$workdir/repo" add -A
if git -C "$workdir/repo" diff --cached --quiet; then
    echo "Public remote already matches HEAD."
    exit 0
fi

if git -C "$workdir/repo" rev-parse --verify HEAD >/dev/null 2>&1; then
    message="$(git log -1 --format=%s)"
else
    message="Publish SAYA Nexus as a self-hosted app."
fi
git -C "$workdir/repo" commit -m "$message"

if git -C "$workdir/repo" log -1 --format=%B | grep -q 'Co-authored-by:'; then
    tree="$(git -C "$workdir/repo" rev-parse 'HEAD^{tree}')"
    parent="$(git -C "$workdir/repo" rev-parse --verify 'HEAD^' 2>/dev/null || true)"
    if [ -n "$parent" ]; then
        rewritten="$(git -C "$workdir/repo" commit-tree "$tree" -p "$parent" -m "$message")"
    else
        rewritten="$(git -C "$workdir/repo" commit-tree "$tree" -m "$message")"
    fi
    git -C "$workdir/repo" reset --soft "$rewritten"
fi

if git -C "$workdir/repo" log -1 --format=%B | grep -q 'Co-authored-by:'; then
    echo "Public commit still has an attribution trailer. Not pushing." >&2
    exit 1
fi

git -C "$workdir/repo" push origin HEAD:main
echo "Published $(git -C "$workdir/repo" rev-parse --short HEAD) to ${url}"
