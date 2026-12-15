#!/usr/bin/env bash
# The image build must refuse to ship without WooCommerce / Stripe.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
CONF="$ROOT/infra/wp-image/required-plugins.conf"
SCRIPT="$ROOT/infra/wp-image/ensure-required-plugins.sh"

fail=0
pass() { echo "[PASS] $1"; }
bad() { echo "[FAIL] $1"; fail=1; }

grep -q $'^woocommerce-gateway-stripe\t' "$CONF" && pass "Stripe is on the required-plugins list" || bad "Stripe missing from required-plugins.conf"
grep -q $'^redis-cache\t' "$CONF" && pass "Redis Cache is required" || bad "redis-cache missing from required-plugins.conf"
grep -q $'^multiple-roles\t' "$CONF" && pass "Multiple Roles is required" || bad "multiple-roles missing from required-plugins.conf"

for slug in woocommerce woocommerce-payments templatespare; do
  grep -q "^${slug}"$'\t' "$CONF" && pass "$slug is pinned" || bad "$slug not pinned"
done

source "$ROOT/infra/wp-image/plugin-checks.sh"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/plugins/woocommerce" "$tmp/src/woocommerce" "$tmp/bin"
touch "$tmp/plugins/woocommerce/obsolete.php"
printf ' * Version: 1.2.3\n' > "$tmp/src/woocommerce/woocommerce.php"
(cd "$tmp/src" && zip -qr "$tmp/fixture.zip" woocommerce)
printf 'woocommerce\t1.2.3\twoocommerce.php\t%s\n' "$(sha256_file "$tmp/fixture.zip")" > "$tmp/manifest"
# Replace only the HTTP transfer, exercising the actual package verifier offline.
cat > "$tmp/bin/curl" <<'SH'
#!/usr/bin/env bash
while [[ $# -gt 0 && "$1" != -o ]]; do shift; done
cp "$FIXTURE" "$2"
SH
chmod +x "$tmp/bin/curl"
export PATH="$tmp/bin:$PATH" FIXTURE="$tmp/fixture.zip"
bash "$SCRIPT" "$tmp/plugins" "$tmp/manifest"
[[ ! -e "$tmp/plugins/woocommerce/obsolete.php" ]] || bad "stale files survived"
check_version "$tmp/plugins/woocommerce/woocommerce.php" 1.2.3
printf 'corrupt' >> "$FIXTURE"
if bash "$SCRIPT" "$tmp/plugins" "$tmp/manifest"; then
  bad "accepted an archive with an incorrect hash"
else
  pass "rejected a changed download"
fi

if [[ "$fail" -ne 0 ]]; then
  echo "required-plugin checks failed"
  exit 1
fi
echo "required-plugin checks passed"
