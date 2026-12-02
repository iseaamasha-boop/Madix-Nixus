#!/usr/bin/env bash
# Builds the single-file server installer with the server code embedded.
#   bash madix-guard/deploy/build.sh [output-file]
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(git -C "$HERE" rev-parse --show-toplevel)
OUT=${1:-$ROOT/madix-guard/deploy/dist/madix-guard-vps.sh}
REV=$(git -C "$ROOT" rev-parse --short=8 HEAD 2>/dev/null || echo manual)
VERSION="$(date -u +%Y.%m.%d)-$REV"

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

# Ship server/ as server/ inside the payload, without tests or any local config.
mkdir -p "$WORK/server"
if git -C "$ROOT" rev-parse --git-dir >/dev/null 2>&1; then
    git -C "$ROOT" archive --format=tar HEAD:madix-guard/server | tar -x -C "$WORK/server"
else
    cp -a "$ROOT/madix-guard/server/." "$WORK/server/"
fi
rm -rf "$WORK/server/tests" "$WORK/server/config"/config*.php "$WORK/server/storage"/* 2>/dev/null || true

tar --sort=name --mtime='@0' --owner=0 --group=0 --numeric-owner -C "$WORK" -czf "$WORK/payload.tgz" server
SHA=$(sha256sum "$WORK/payload.tgz" | awk '{print $1}')

mkdir -p "$(dirname "$OUT")"
sed -e "s/__MADIX_VERSION__/$VERSION/" -e "s/__MADIX_SHA256__/$SHA/" "$HERE/install.sh" > "$OUT.tmp"
{
    printf '\n'
    base64 -w 76 "$WORK/payload.tgz"
} >> "$OUT.tmp"
# The installer reads everything after the marker line; the marker is the last line of install.sh.
chmod 755 "$OUT.tmp"
mv -f "$OUT.tmp" "$OUT"
echo "$OUT  ($VERSION, $(du -h "$OUT" | awk '{print $1}'))"
