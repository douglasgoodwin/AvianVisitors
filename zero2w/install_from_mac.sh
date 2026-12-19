#!/usr/bin/env bash
# Install THIS checkout onto a freshly flashed Pi, instead of cloning GitHub.
#
#   zero2w/install_from_mac.sh <user>@<host>            copy, install, reboot
#   zero2w/install_from_mac.sh --follow <user>@<host>   re-attach to a running install
#
# The install runs detached on the Pi, so a dropped SSH session does not stop
# it. Commit your changes first: the Pi receives the committed HEAD of the
# current branch as a shallow clone.

set -euo pipefail

# Where the Pi fetches later updates from (README, "Updating"). Override with
# STATION_ORIGIN=<url> for another fork.
STATION_ORIGIN=${STATION_ORIGIN:-https://github.com/douglasgoodwin/AvianVisitors.git}

follow_only=0
if [ "${1:-}" = --follow ]; then follow_only=1; shift; fi
[ "$#" -eq 1 ] || { echo "Usage: $0 [--follow] <user>@<host>" >&2; exit 64; }
target=$1

follow() {
  ssh -t "$target" '
    tail -n +1 -f ~/avian-install.log & tail_pid=$!
    while [ ! -e ~/avian-install.status ]; do sleep 5; done
    sleep 2; kill "$tail_pid" 2>/dev/null
    status=$(cat ~/avian-install.status)
    if [ "$status" = 0 ]; then
      echo; echo "Install finished. Rebooting."
      sudo reboot
    else
      echo; echo "Install failed with status $status. Log: ~/avian-install.log" >&2
      exit 1
    fi'
}

if [ "$follow_only" = 1 ]; then follow; exit 0; fi

repo=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)
branch=$(git -C "$repo" symbolic-ref --quiet --short HEAD) \
  || { echo "Check out a branch first (HEAD is detached)." >&2; exit 1; }
if [ -n "$(git -C "$repo" status --porcelain)" ]; then
  echo "Uncommitted changes in $repo. Commit them first; only committed files are installed." >&2
  git -C "$repo" status --short >&2
  exit 1
fi

echo "Checking $target"
ssh "$target" 'bash -s' <<'REMOTE'
set -e
[ "$(id -u)" != 0 ] || { echo "Log in as a normal user, not root." >&2; exit 1; }
[ "$(uname -m)" = aarch64 ] || { echo "Needs 64-bit Raspberry Pi OS (found $(uname -m))." >&2; exit 1; }
sudo -n true 2>/dev/null || { echo "Passwordless sudo is not working." >&2; exit 1; }
if [ -e "$HOME/BirdNET-Pi" ]; then
  echo "$HOME/BirdNET-Pi already exists. This script only does first installs." >&2
  exit 1
fi
missing=
for cmd in git jq rsync; do command -v "$cmd" >/dev/null || missing="$missing $cmd"; done
if [ -n "$missing" ]; then sudo apt-get update -qq && sudo apt-get install -y -qq $missing; fi
REMOTE

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
echo "Preparing $branch @ $(git -C "$repo" rev-parse --short HEAD)"
git clone --quiet --depth 1 --branch "$branch" "file://$repo" "$work/BirdNET-Pi"
git -C "$work/BirdNET-Pi" remote set-url origin "$STATION_ORIGIN"

echo "Copying to $target (about 1.2 GB, slow over the Zero's WiFi)"
rsync -a --partial "$work/BirdNET-Pi/" "$target:BirdNET-Pi/"

echo "Starting the installer on the Pi"
ssh "$target" '
  rm -f ~/avian-install.status
  cd ~ && nohup setsid bash -c "~/BirdNET-Pi/scripts/install_birdnet.sh; echo \$? > ~/avian-install.status" \
    > ~/avian-install.log 2>&1 < /dev/null &'

follow
