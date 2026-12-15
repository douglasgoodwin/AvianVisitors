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

Do not use Tools -> Pull latest on this station: it expects an unmodified
official release. There is no update path from the Mac yet; a station
installed this way stays on the version you installed.

## Remote monitor

See `monitor/README.md`.
