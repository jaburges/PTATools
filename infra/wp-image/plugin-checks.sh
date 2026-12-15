#!/usr/bin/env bash
# Sourced by the host scripts; run directly in the image without booting WordPress.
set -euo pipefail

sha256_file() {
  if command -v sha256sum >/dev/null; then
    sha256sum < "$1"
  else
    shasum -a 256 < "$1"
  fi | awk '{print $1}'
}

plugin_version() {
  # WordPress reads headers from the first 8 KiB. Multiple Roles has no leading '*'.
  LC_ALL=C dd if="$1" bs=8192 count=1 2>/dev/null | LC_ALL=C awk '
    /^[[:space:]*]*Version:/ {
      sub(/^[[:space:]*]*Version:[[:space:]]*/, "")
      sub(/[[:space:]]+$/, "")
      print
      exit
    }'
}

check_version() {
  local file="$1" expected="$2" actual
  if [[ ! -f "$file" ]]; then
    echo "ERROR: missing $file" >&2
    return 1
  fi
  actual="$(plugin_version "$file")"
  if [[ -z "$expected" || "$actual" != "$expected" ]]; then
    echo "ERROR: $file expected $expected, found ${actual:-no Version header}" >&2
    return 1
  fi
  echo "    $file: $actual"
}

check_wp_content() {
  local root="$1" conf="$2" pta_version="$3" slug version entry rest
  check_version "$root/plugins/Azure Plugin/azure-plugin.php" "$pta_version" || return 1
  while IFS=$'\t' read -r slug version entry rest; do
    [[ -z "$slug" || "$slug" == \#* ]] && continue
    check_version "$root/plugins/$slug/$entry" "$version" || return 1
    if [[ "$slug" == redis-cache ]]; then
      check_version "$root/object-cache.php" "$version" || return 1
    fi
  done < "$conf"
  if ! cmp -s "$root/plugins/redis-cache/includes/object-cache.php" "$root/object-cache.php"; then
    echo "ERROR: $root/object-cache.php missing or different from Redis Cache drop-in" >&2
    return 1
  fi
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  conf="$(dirname "$0")/required-plugins.conf"
  if [[ "$(sha256_file "$conf")" != "${1:?expected manifest digest}" ]]; then
    echo "ERROR: image plugin manifest differs from checkout" >&2
    exit 1
  fi
  for root in /var/www/html /usr/src/wordpress; do
    check_wp_content "$root/wp-content" "$conf" "${2:?expected PTA Tools version}"
  done
  echo "Verified image plugins: $1 $2"
fi
