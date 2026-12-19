# Zero 2 W build

This checkout is tuned for a Raspberry Pi Zero 2 W (512 MB) and installs from
your Mac rather than from GitHub. The tuning follows the BirdNET-Pi
"RPi0W2 Installation Guide".

## What the low-memory profile does

It switches on by itself on any board with under 1 GB of RAM
(`scripts/low_memory_profile.sh`):

| Change | Why |
|---|---|
| Swap raised to 2 GB | the guide's first step; the pip install and analysis need it |
| WiFi power save off | the guide's second step; stops the Zero dropping off the network |
| `RECORDING_LENGTH=30` | the guide's third step |
| `CHANNELS=1`, `REC_CARD` set to the USB mic by name | mono mic; the name survives reboots; no PulseAudio |
| Left disabled: live stream, web terminal, log viewer, Streamlit stats, chart viewer, spectrogram viewer | the guide's optional list |

Recording, analysis, the collage, and the admin overlay are untouched.
Because the microphone is opened directly, live audio in the browser is off.

Check what is in effect on the Pi: `low_memory_profile.sh status`

To bring one extra back: `sudo systemctl enable --now chart_viewer.service`

## Install

1. Flash Raspberry Pi OS Lite (64-bit) with Raspberry Pi Imager. Set a
   username, your WiFi, hostname `birdnet`, and enable SSH (add your public
   key if you can, the install makes several connections).
2. Plug in the USB microphone and boot the Pi.
3. On the Mac, commit your changes, then:

   ```
   zero2w/install_from_mac.sh <user>@birdnet.local
   ```

   It copies the committed checkout, runs the installer detached on the Pi,
   follows the log, and reboots at the end. Expect an hour or more. If the
   connection drops, the install keeps going:

   ```
   zero2w/install_from_mac.sh --follow <user>@birdnet.local
   ```

4. Open `http://birdnet.local/`. In Settings, confirm the location (it is
   guessed from your IP address) and set an admin password.

## Updating

The Pi updates from your fork, one commit at a time. Push first; the Pi can
only fetch what is on GitHub.

On the Pi, as the station user (not root):

```
cd ~/BirdNET-Pi
git fetch --depth 1 origin zero2w
git diff --stat HEAD origin/zero2w
```

The last command lists what will change. The first run after an install can
take a minute or two while git indexes the illustrations. If the list looks
right:

```
git reset --hard origin/zero2w
sudo systemctl restart birdnet_recording birdnet_analysis
```

`reset --hard` discards edits made on the Pi to files the repository tracks.
Settings, the detections database, recordings, and the species lists are not
tracked and are left alone.

A station installed before this section was written still points at the
original project. Repoint it once:

```
git -C ~/BirdNET-Pi remote set-url origin https://github.com/douglasgoodwin/AvianVisitors.git
```

Two kinds of change need one more step, because the Pi runs installed copies:

- `monitor/pi/monitor_push.py`:
  `sudo install -m 0755 ~/BirdNET-Pi/monitor/pi/monitor_push.py /usr/local/bin/avian-monitor-push`
- Service definitions or the root helpers under `/usr/local/sbin`: reinstall
  from the Mac instead.

Do not use Tools -> Pull latest. It expects an unmodified official release
and now stops at once because the station points at a fork. Leave the weekly
`update_birdnet.sh` line in `/etc/crontab` commented out.

## Remote monitor

See `monitor/README.md`.
