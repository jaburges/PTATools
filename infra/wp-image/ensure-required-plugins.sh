#!/usr/bin/env bash
# Always replace the export's copies with verified WordPress.org packages.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$HERE/plugin-checks.sh"
plugins_dir="${1:?plugins dir}"
conf="${2:?required-plugins.conf}"
object_cache_dest="${3:-}"

mkdir -p "$plugins_dir"
stage="$(mktemp -d "$plugins_dir/.required.XXXXXXXX")"
trap 'rm -rf "$stage"' EXIT

while IFS=$'\t' read -r slug version entry expected archive; do
  [[ -z "$slug" || "$slug" == \#* ]] && continue
  if [[ ! "$slug" =~ ^[a-z0-9-]+$ || ! "$expected" =~ ^[a-f0-9]{64}$ ]]; then
    echo "ERROR: invalid plugin slug or SHA-256 in $conf: $slug" >&2
    exit 1
  fi
  echo "    fetching $slug $version"
  archive="${archive:-$slug.$version.zip}"
  curl -fsSL --retry 3 -o "$stage/plugin.zip" "https://downloads.wordpress.org/plugin/$archive"
  actual="$(sha256_file "$stage/plugin.zip")"
  if [[ "$actual" != "$expected" ]]; then
    echo "ERROR: $archive SHA-256 expected $expected, found $actual" >&2
    exit 1
  fi
  unzip -q "$stage/plugin.zip" -d "$stage"
  check_version "$stage/$slug/$entry" "$version"
  if [[ "$slug" == redis-cache ]]; then
    check_version "$stage/$slug/includes/object-cache.php" "$version"
  fi

  # Never unzip over an old release: files removed upstream would survive.
  rm -rf "$plugins_dir/$slug"
  mv "$stage/$slug" "$plugins_dir/$slug"
done < "$conf"

if [[ -n "$object_cache_dest" ]]; then
  src="$plugins_dir/redis-cache/includes/object-cache.php"
  mkdir -p "$(dirname "$object_cache_dest")"
  rm -f "$object_cache_dest"
  cp "$src" "$object_cache_dest"
  echo "    wrote object-cache drop-in"
fi

echo "==> plugins that will ship:"
ls -1 "$plugins_dir" | sed 's/^/    /'
