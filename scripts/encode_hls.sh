#!/usr/bin/env sh
set -eu

# Adaptive HLS (720p & 480p) FFmpeg transcoder helper for AVideo Encoder
# Usage: encode_hls.sh <input_video_path> <output_dir>

if [ "$#" -lt 2 ]; then
    echo "Usage: $0 <input_video_path> <output_dir>" >&2
    exit 1
fi

INPUT="$1"
OUT_DIR="$2"
SEG_TIME="${HLS_SEGMENT_DURATION:-6}"
THREADS="${FFMPEG_THREADS:-4}"

mkdir -p "${OUT_DIR}/720p" "${OUT_DIR}/480p"

HAS_AUDIO=""
if command -v ffprobe >/dev/null 2>&1; then
    HAS_AUDIO="$(ffprobe -v error -select_streams a:0 -show_entries stream=codec_type -of csv=p=0 "${INPUT}" 2>/dev/null || true)"
fi

if [ -n "${HAS_AUDIO}" ]; then
    ffmpeg -nostdin -y -loglevel error -i "${INPUT}" \
        -threads "${THREADS}" \
        -filter_complex "[0:v]split=2[v1][v2]; [v1]scale=w=1280:h=720:force_original_aspect_ratio=decrease:force_divisible_by=2[v720]; [v2]scale=w=854:h=480:force_original_aspect_ratio=decrease:force_divisible_by=2[v480]" \
        -map "[v720]" -map 0:a:0 -c:v:0 libx264 -pix_fmt yuv420p -b:v:0 2800k -maxrate:v:0 2996k -bufsize:v:0 4200k -c:a:0 aac -b:a:0 128k \
        -map "[v480]" -map 0:a:0 -c:v:1 libx264 -pix_fmt yuv420p -b:v:1 1400k -maxrate:v:1 1498k -bufsize:v:1 2100k -c:a:1 aac -b:a:1 96k \
        -f hls \
        -hls_time "${SEG_TIME}" \
        -hls_playlist_type vod \
        -hls_segment_filename "${OUT_DIR}/%v/seg_%04d.ts" \
        -master_pl_name master.m3u8 \
        -var_stream_map "v:0,a:0,name:720p v:1,a:1,name:480p" \
        "${OUT_DIR}/%v/index.m3u8"
else
    ffmpeg -nostdin -y -loglevel error -i "${INPUT}" \
        -threads "${THREADS}" \
        -filter_complex "[0:v]split=2[v1][v2]; [v1]scale=w=1280:h=720:force_original_aspect_ratio=decrease:force_divisible_by=2[v720]; [v2]scale=w=854:h=480:force_original_aspect_ratio=decrease:force_divisible_by=2[v480]" \
        -map "[v720]" -c:v:0 libx264 -pix_fmt yuv420p -b:v:0 2800k -maxrate:v:0 2996k -bufsize:v:0 4200k \
        -map "[v480]" -c:v:1 libx264 -pix_fmt yuv420p -b:v:1 1400k -maxrate:v:1 1498k -bufsize:v:1 2100k \
        -f hls \
        -hls_time "${SEG_TIME}" \
        -hls_playlist_type vod \
        -hls_segment_filename "${OUT_DIR}/%v/seg_%04d.ts" \
        -master_pl_name master.m3u8 \
        -var_stream_map "v:0,name:720p v:1,name:480p" \
        "${OUT_DIR}/%v/index.m3u8"
fi
