#!/usr/bin/env bash
# Atomic Typesense 30.2 snapshot -> compressed archive -> Cloudflare R2 / AWS S3 upload with 14-day retention.
set -euo pipefail

TYPESENSE_HOST="${TYPESENSE_HOST:-http://127.0.0.1:8108}"
TYPESENSE_API_KEY="${TYPESENSE_API_KEY:?TYPESENSE_API_KEY must be set}"
SNAPSHOT_BASE_DIR="${SNAPSHOT_BASE_DIR:-/var/backups/typesense}"
REMOTE_BUCKET="${REMOTE_BUCKET:?REMOTE_BUCKET must be set (e.g. r2:magecopilot-typesense-backups or s3://magecopilot-backups)}"
UPLOAD_TOOL="${UPLOAD_TOOL:-rclone}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"

STAMP="$(date -u +%Y%m%d-%H%M%S)"
SNAPSHOT_DIR="${SNAPSHOT_BASE_DIR}/ts-${STAMP}"
ARCHIVE_PATH="${SNAPSHOT_BASE_DIR}/typesense-${STAMP}.tar.gz"

mkdir -p "${SNAPSHOT_BASE_DIR}"

echo "[Typesense Backup] Requesting atomic snapshot at ${SNAPSHOT_DIR}..."
HTTP_CODE="$(curl -sS -o /tmp/ts-snapshot-resp.json -w '%{http_code}' -X POST \
  -H "X-TYPESENSE-API-KEY: ${TYPESENSE_API_KEY}" \
  "${TYPESENSE_HOST%/}/operations/snapshot?snapshot_path=${SNAPSHOT_DIR}")"

if [ "${HTTP_CODE}" -lt 200 ] || [ "${HTTP_CODE}" -ge 300 ]; then
  echo "[Typesense Backup] ERROR: Snapshot endpoint returned HTTP ${HTTP_CODE}:" >&2
  cat /tmp/ts-snapshot-resp.json >&2 || true
  exit 1
fi

echo "[Typesense Backup] Archiving ${SNAPSHOT_DIR} -> ${ARCHIVE_PATH}..."
tar -C "${SNAPSHOT_BASE_DIR}" -czf "${ARCHIVE_PATH}" "ts-${STAMP}"
rm -rf "${SNAPSHOT_DIR}"

echo "[Typesense Backup] Uploading ${ARCHIVE_PATH} -> ${REMOTE_BUCKET}..."
if [ "${UPLOAD_TOOL}" = "aws" ]; then
  aws s3 cp "${ARCHIVE_PATH}" "${REMOTE_BUCKET%/}/typesense-${STAMP}.tar.gz" --only-show-errors
else
  rclone copyto "${ARCHIVE_PATH}" "${REMOTE_BUCKET%/}/typesense-${STAMP}.tar.gz"
fi

echo "[Typesense Backup] Enforcing ${RETENTION_DAYS}-day local and remote retention..."
find "${SNAPSHOT_BASE_DIR}" -maxdepth 1 -type f -name 'typesense-*.tar.gz' -mtime "+${RETENTION_DAYS}" -delete

if [ "${UPLOAD_TOOL}" = "rclone" ]; then
  rclone delete "${REMOTE_BUCKET%/}" --min-age "${RETENTION_DAYS}d"
fi

echo "[Typesense Backup] Completed cleanly: typesense-${STAMP}.tar.gz"
