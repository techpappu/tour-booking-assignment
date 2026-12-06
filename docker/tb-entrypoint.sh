#!/usr/bin/env bash
set -euo pipefail

if [[ "${1:-}" == apache2* ]]; then
  shift
  exec /usr/local/bin/docker-entrypoint.sh apache2-tb "$@"
fi

exec "$@"
