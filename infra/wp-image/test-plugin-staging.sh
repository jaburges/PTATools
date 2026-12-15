#!/usr/bin/env bash
# Integration test: downloads the real WordPress.org archives, no Docker or Azure.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$HERE/plugin-checks.sh"
conf="$HERE/required-plugins.conf"
root="$(mktemp -d "$HERE/.plugin-test.XXXXXXXX")"
trap 'rm -rf "$root"' EXIT

mkdir -p "$root/plugins/Azure Plugin" "$root/plugins/unrelated"
pta="$HERE/../../Azure Plugin/azure-plugin.php"
cp "$pta" "$root/plugins/Azure Plugin/"
version="$(plugin_version "$pta")"
echo stale > "$root/object-cache.php"
while IFS=$'\t' read -r slug pin entry rest; do
  [[ -z "$slug" || "$slug" == \#* ]] && continue
  mkdir -p "$root/plugins/$slug"
  echo 'Version: 0.0.0' > "$root/plugins/$slug/$entry"
  touch "$root/plugins/$slug/removed-upstream.php"
done < "$conf"

bash "$HERE/ensure-required-plugins.sh" "$root/plugins" "$conf" "$root/object-cache.php"
[[ -d "$root/plugins/unrelated" ]]
for slug in woocommerce woocommerce-payments woocommerce-gateway-stripe redis-cache templatespare multiple-roles; do
  [[ ! -e "$root/plugins/$slug/removed-upstream.php" && -d "$root/plugins/$slug" ]]
done
check_wp_content "$root" "$conf" "$version"

# Use the smallest package for negative cases. Neither failure may replace it.
while IFS=$'\t' read -r slug pin entry hash archive; do
  [[ "$slug" == multiple-roles ]] || continue
  archive="${archive:-$slug.$pin.zip}"
  for test_case in SHA-256 'expected 0.0.0'; do
    if [[ "$test_case" == SHA-256 ]]; then
      printf '%s\t%s\t%s\t%064d\t%s\n' "$slug" "$pin" "$entry" 0 "$archive"
    else
      printf '%s\t0.0.0\t%s\t%s\t%s\n' "$slug" "$entry" "$hash" "$archive"
    fi > "$root/reject.conf"
    if bash "$HERE/ensure-required-plugins.sh" "$root/plugins" "$root/reject.conf" \
        > /dev/null 2>"$root/error" || ! grep -Fq "$test_case" "$root/error"; then
      echo "Expected staging to reject $test_case" >&2
      exit 1
    fi
    check_version "$root/plugins/$slug/$entry" "$pin"
  done
done < "$conf"

must_reject() {
  if check_wp_content "$root" "$conf" "$1" > /dev/null 2>"$root/error" ||
      ! grep -Fq "$2" "$root/error"; then
    echo "Expected verification to reject $2" >&2
    exit 1
  fi
}
must_reject "0.0.0" "Azure Plugin/azure-plugin.php"
echo drift >> "$root/object-cache.php"
must_reject "$version" "different from Redis Cache drop-in"
cp "$root/plugins/redis-cache/includes/object-cache.php" "$root/object-cache.php"
echo 'Version: 0.0.0' > "$root/plugins/woocommerce/woocommerce.php"
must_reject "$version" "woocommerce/woocommerce.php"
echo "Plugin staging checks passed"
