#!/usr/bin/env bash
# Restart a station that has dropped off the network or stopped analysing.
#
# A Zero 2 W has WiFi and nothing else, so when the WiFi chip or the analysis
# hangs, nobody can reach it to fix it. Run from a systemd timer every two
# minutes (zero2w/README.md, "Station guard"), this script:
#
#   - pings the router. After 3 failed checks it restarts NetworkManager,
#     after 5 (about ten minutes) it reboots.
#   - counts recordings waiting for analysis. If 20 or more are waiting and
#     the number has not gone down for 3 checks it restarts the analysis,
#     after 5 it reboots.
#
# It never reboots more than 3 times in a row. After that it only logs, until
# the network and the analysis are both healthy again. So a router that is
# switched off overnight costs three short restarts, not a loop.
#
# Try it without acting:  sudo GUARD_DRY_RUN=1 /usr/local/sbin/station-guard
# Log: /var/log/station-guard.log, and `journalctl -t station-guard`.

set -u
PATH=/usr/sbin:/usr/bin:/sbin:/bin

CHECKS_SOFT=3        # checks before the gentle fix
CHECKS_HARD=5        # checks before a reboot (timer interval x 5)
BOOT_GRACE=300       # seconds after boot before anything counts
BACKLOG_LIMIT=20     # waiting recordings (30 s each) that mean "behind"
MAX_REBOOTS=3        # consecutive reboots before giving up

STATE_DIR=${GUARD_STATE_DIR:-/var/lib/station-guard}   # survives reboot
RUN_DIR=${GUARD_RUN_DIR:-/run/station-guard}           # cleared by reboot
LOG=${GUARD_LOG:-/var/log/station-guard.log}
DRY_RUN=${GUARD_DRY_RUN:-0}

say() {
  printf '%s %s\n' "$(date '+%F %T')" "$*" >>"$LOG" 2>/dev/null
  logger -t station-guard -- "$*" 2>/dev/null
  [ "$DRY_RUN" = 1 ] && printf '%s\n' "$*"
  return 0
}

num() { local v; v=$(cat "$1" 2>/dev/null); case "$v" in ''|*[!0-9]*) echo 0 ;; *) echo "$v" ;; esac; }

stream_dir() {
  if [ -n "${GUARD_STREAM_DIR:-}" ]; then printf '%s\n' "$GUARD_STREAM_DIR"; return; fi
  local recs
  recs=$(sed -n 's/^RECS_DIR=//p' /etc/birdnet/birdnet.conf 2>/dev/null | tr -d "\"'" | head -1)
  printf '%s\n' "${recs:-/home/bird/BirdSongs}/StreamData"
}

network_ok() {
  case "${GUARD_TEST_NET:-}" in ok) return 0 ;; down) return 1 ;; esac
  local gw
  gw=$(ip -4 route show default 2>/dev/null | awk '{print $3; exit}')
  [ -n "$gw" ] && ping -c 2 -W 3 -q "$gw" >/dev/null 2>&1
}

act() {   # act <description> <command...>
  local what=$1; shift
  if [ "$DRY_RUN" = 1 ]; then say "dry run, would: $what"; return 0; fi
  say "$what"
  "$@"
}

force_reboot() {
  sync
  systemctl reboot &
  sleep 240        # a healthy system is gone long before this
  sync
  echo b >/proc/sysrq-trigger
}

mkdir -p "$STATE_DIR" "$RUN_DIR" || exit 1

uptime_s=${GUARD_TEST_UPTIME:-$(cut -d. -f1 /proc/uptime)}
if [ "$uptime_s" -lt "$BOOT_GRACE" ]; then
  [ "$DRY_RUN" = 1 ] && say "booted ${uptime_s}s ago, inside the ${BOOT_GRACE}s grace period"
  exit 0
fi

# --- network ---------------------------------------------------------------
if network_ok; then net_ok=1; net_fails=0
else net_ok=0; net_fails=$(( $(num "$RUN_DIR/net_fails") + 1 )); fi
echo "$net_fails" >"$RUN_DIR/net_fails"

# --- analysis backlog ------------------------------------------------------
dir=$(stream_dir)
backlog=$(find "$dir" -maxdepth 1 -name '*.wav' 2>/dev/null | wc -l)
previous=$(num "$RUN_DIR/backlog")
echo "$backlog" >"$RUN_DIR/backlog"
if [ "$backlog" -ge "$BACKLOG_LIMIT" ] && [ "$backlog" -ge "$previous" ]; then
  stall_fails=$(( $(num "$RUN_DIR/stall_fails") + 1 ))
else
  stall_fails=0
fi
echo "$stall_fails" >"$RUN_DIR/stall_fails"

reboots=$(num "$STATE_DIR/reboots")
if [ "$net_ok" = 1 ] && [ "$backlog" -lt "$BACKLOG_LIMIT" ]; then
  if [ "$reboots" -gt 0 ]; then
    say "healthy again after $reboots guard reboot(s)"
    echo 0 >"$STATE_DIR/reboots"
  fi
  [ "$DRY_RUN" = 1 ] && say "healthy: router answers, $backlog recording(s) waiting"
  exit 0
fi

[ "$DRY_RUN" = 1 ] && say "state: network_ok=$net_ok net_fails=$net_fails backlog=$backlog (was $previous) stall_fails=$stall_fails reboots=$reboots"

# --- gentle fixes ----------------------------------------------------------
if [ "$net_fails" -eq "$CHECKS_SOFT" ]; then
  act "router unreachable for $net_fails checks: restarting NetworkManager" \
    systemctl try-restart NetworkManager.service
fi
if [ "$stall_fails" -eq "$CHECKS_SOFT" ]; then
  act "analysis stuck with $backlog recordings waiting: restarting birdnet_analysis" \
    systemctl restart birdnet_analysis.service
fi

# --- reboot ----------------------------------------------------------------
reason=''
[ "$net_fails" -ge "$CHECKS_HARD" ] && reason="router unreachable for $net_fails checks"
[ "$stall_fails" -ge "$CHECKS_HARD" ] && reason="${reason:+$reason; }analysis stuck with $backlog recordings waiting"
[ -n "$reason" ] || exit 0

if [ "$reboots" -ge "$MAX_REBOOTS" ]; then
  # Say so once when the limit is reached, then about once an hour.
  worst=$(( net_fails > stall_fails ? net_fails : stall_fails ))
  if [ "$worst" -eq "$CHECKS_HARD" ] || [ $(( worst % 30 )) -eq 0 ]; then
    say "$reason, but already rebooted $reboots times in a row: leaving it running"
  fi
  exit 0
fi

if [ "$DRY_RUN" = 1 ]; then
  say "dry run, would: reboot ($reason), guard reboot $((reboots + 1)) of $MAX_REBOOTS"
  exit 0
fi
echo $((reboots + 1)) >"$STATE_DIR/reboots"
say "rebooting: $reason (guard reboot $((reboots + 1)) of $MAX_REBOOTS)"
force_reboot
