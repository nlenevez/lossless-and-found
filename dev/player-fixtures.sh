#!/bin/sh
# Gapless test fixtures for public/assets/dev/player-test/.
# One continuous stereo cosine (L 997 Hz, R 1499 Hz, 0.5 FS, 44.1 kHz) cut
# sample-exactly into three tracks of odd lengths, as FLAC and as MP3.
# Any gap, overlap or click at a boundary shows up in the recording.
#
#   docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/app" -w /app laf-dev-php sh dev/player-fixtures.sh
set -eu
out=public/assets/dev/player-test/fixtures
mkdir -p "$out"
rate=44100
lens="160001 170003 150007"
total=0; for n in $lens; do total=$((total + n)); done
src="$out/whole.wav"
ffmpeg -nostdin -v error -y -f lavfi \
  -i "aevalsrc=0.5*cos(2*PI*997*t)|0.5*cos(2*PI*1499*t):s=$rate:n=1024" \
  -af "atrim=end_sample=$total" -c:a pcm_f32le "$src"
start=0; i=1; json=""
for n in $lens; do
  end=$((start + n))
  for f in flac mp3; do
    case $f in flac) c="-c:a flac -sample_fmt s16" ;; mp3) c="-c:a libmp3lame -b:a 320k" ;; esac
    # shellcheck disable=SC2086
    ffmpeg -nostdin -v error -y -i "$src" -af "atrim=start_sample=$start:end_sample=$end,asetpts=N/SR/TB" $c "$out/t$i.$f"
  done
  json="$json${json:+,}$n"
  start=$end; i=$((i + 1))
done
rm -f "$src"
printf '{"rate":%s,"freq":997,"amp":0.5,"lengths":[%s]}\n' "$rate" "$json" > "$out/manifest.json"
ls -l "$out"
