#!/usr/bin/env bash
# Low-memory station profile (Raspberry Pi Zero 2 W and other 512 MB boards).
#
# Follows the BirdNET-Pi "RPi0W2 Installation Guide": 2 GB of swap, WiFi power
# save off, 30 second recordings, and the optional web extras left disabled.
# It also sets up a single USB microphone as a named mono ALSA device.
#
#   low_memory_profile.sh wanted   exit 0 when this board should use the profile
#   low_memory_profile.sh pre      before install_services.sh: marker, swap,
#                                  WiFi power save, birdnet.conf values
#   low_memory_profile.sh post     after install_services.sh: microphone
#   low_memory_profile.sh status   print what is in effect
#
# AVIAN_LOW_MEMORY=1 forces the profile on, AVIAN_LOW_MEMORY=0 forces it off.
# install_services.sh and restart_services.sh read the marker file below.

set -u

MARKER=/etc/birdnet/low-memory-profile
CONF=/etc/birdnet/birdnet.conf
SWAP_TARGET_MB=2048
EXTRA_SWAPFILE=/var/swap.birdnet

profile_wanted() {
  case "${AVIAN_LOW_MEMORY:-auto}" in
    1) return 0 ;;
    0) return 1 ;;
  esac
  [ -e "$MARKER" ] && return 0
  local mem_kb
  mem_kb=$(awk '/^MemTotal:/ {print $2}' /proc/meminfo)
  [ "${mem_kb:-0}" -gt 0 ] && [ "$mem_kb" -lt 1000000 ]
}

set_conf() {
  # set_conf KEY VALUE - replace the first assignment, or append one.
  local key=$1 value=$2 file
  file=$(readlink -f -- "$CONF") || return 1
  if grep -qE "^${key}=" "$file"; then
    sed -i -E "0,/^${key}=.*/s||${key}=${value}|" "$file"
  else
    printf '%s=%s\n' "$key" "$value" >> "$file"
  fi
}

ensure_swap() {
  local have_kb need_mb free_kb
  if [ -f /etc/dphys-swapfile ]; then
    # Bookworm and older: the guide's own change, written so it applies
    # whatever the current values are.
    sudo sed -i -E \
      -e "s/^#?CONF_SWAPSIZE=.*/CONF_SWAPSIZE=${SWAP_TARGET_MB}/" \
      -e 's/^#?CONF_MAXSWAP=.*/CONF_MAXSWAP=4096/' /etc/dphys-swapfile
    grep -q '^CONF_SWAPSIZE=' /etc/dphys-swapfile \
      || echo "CONF_SWAPSIZE=${SWAP_TARGET_MB}" | sudo tee -a /etc/dphys-swapfile >/dev/null
    grep -q '^CONF_MAXSWAP=' /etc/dphys-swapfile \
      || echo 'CONF_MAXSWAP=4096' | sudo tee -a /etc/dphys-swapfile >/dev/null
    sudo systemctl restart dphys-swapfile || echo "Could not restart dphys-swapfile; it applies after the reboot" >&2
    return 0
  fi
  # Newer images manage swap differently. Top up with a plain swap file.
  have_kb=$(awk '/^SwapTotal:/ {print $2}' /proc/meminfo)
  need_mb=$(( SWAP_TARGET_MB - ${have_kb:-0} / 1024 ))
  if [ "$need_mb" -lt 256 ] || sudo test -e "$EXTRA_SWAPFILE"; then
    return 0
  fi
  free_kb=$(df --output=avail / | tail -n 1)
  if [ "${free_kb:-0}" -lt $(( (need_mb + 4096) * 1024 )) ]; then
    echo "Not enough free disk for a ${need_mb} MB swap file; skipping" >&2
    return 0
  fi
  echo "Adding a ${need_mb} MB swap file at $EXTRA_SWAPFILE"
  sudo fallocate -l "${need_mb}M" "$EXTRA_SWAPFILE" 2>/dev/null \
    || sudo dd if=/dev/zero of="$EXTRA_SWAPFILE" bs=1M count="$need_mb" status=none
  sudo chmod 600 "$EXTRA_SWAPFILE"
  sudo mkswap "$EXTRA_SWAPFILE" >/dev/null
  sudo swapon "$EXTRA_SWAPFILE" || echo "swapon failed; the file is used after the reboot" >&2
  grep -qF "$EXTRA_SWAPFILE" /etc/fstab \
    || echo "$EXTRA_SWAPFILE none swap sw,pri=5 0 0" | sudo tee -a /etc/fstab >/dev/null
}

wifi_power_save_off() {
  if [ -d /etc/NetworkManager/conf.d ]; then
    printf '[connection]\nwifi.powersave = 2\n' \
      | sudo tee /etc/NetworkManager/conf.d/90-birdnet-wifi-powersave-off.conf >/dev/null
  else
    sudo tee /etc/systemd/system/birdnet-wifi-powersave-off.service >/dev/null <<'UNIT'
[Unit]
Description=Turn WiFi power save off
After=network.target
[Service]
Type=oneshot
ExecStart=/sbin/iw dev wlan0 set power_save off
[Install]
WantedBy=multi-user.target
UNIT
    sudo systemctl enable birdnet-wifi-powersave-off.service >/dev/null 2>&1 || true
  fi
  command -v iw >/dev/null 2>&1 && sudo iw dev wlan0 set power_save off 2>/dev/null || true
}

do_pre() {
  echo "Applying the low-memory profile"
  sudo touch "$MARKER"
  ensure_swap
  wifi_power_save_off
  set_conf RECORDING_LENGTH 30
  set_conf CHANNELS 1
}

do_post() {
  # One USB capture card: record from it by name. Card numbers move between
  # boots, names do not (docs/audio.md). A raw plughw device also keeps the
  # live stream off, which is what this profile wants.
  local cards count
  cards=$(LC_ALL=C arecord -L 2>/dev/null | grep '^plughw:CARD=' || true)
  count=$(printf '%s\n' "$cards" | grep -c . || true)
  if [ "$count" = 1 ]; then
    set_conf REC_CARD "\"$cards\""
    echo "Recording from $cards"
  else
    echo "Found $count capture devices; REC_CARD left unchanged." >&2
    echo "Plug in the microphone, then run: $0 post" >&2
  fi
}

do_status() {
  if [ -e "$MARKER" ]; then echo "profile: on"; else echo "profile: off"; fi
  free -m | sed -n '1,3p'
  swapon --show 2>/dev/null
  grep -E '^(RECORDING_LENGTH|CHANNELS|REC_CARD)=' "$CONF" 2>/dev/null
  for unit in birdnet_recording birdnet_analysis livestream birdnet_stats \
    chart_viewer spectrogram_viewer birdnet_log web_terminal; do
    printf '%-22s %-9s %s\n' "$unit" \
      "$(systemctl is-enabled "$unit" 2>/dev/null)" \
      "$(systemctl is-active "$unit" 2>/dev/null)"
  done
}

case "${1:-}" in
  wanted) profile_wanted ;;
  pre)    do_pre ;;
  post)   do_post ;;
  status) do_status ;;
  *) echo "Usage: $0 wanted|pre|post|status" >&2; exit 64 ;;
esac
