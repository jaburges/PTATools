#!/usr/bin/env bash
# Check exact plugin versions and the Redis drop-in in the final image.
# This is the check that would have caught 3.147.81: Dockerfile RUN tests
# passed, then VOLUME /var/www/html discarded Stripe from the pushed layers.
#
# Usage: verify-image-plugins.sh [--local] registry/image:tag
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$HERE/plugin-checks.sh"
CONF="$HERE/required-plugins.conf"
SUB="${SUB:-97f6936d-7300-4a49-a2ad-cbfee3b28e00}"
REGISTRY="${REGISTRY:-wilderptsaacr.azurecr.io}"
LOCAL=0
if [[ "${1:-}" == --local ]]; then
  LOCAL=1
  shift
fi
IMAGE_REF="${1:?image reference, e.g. wilderptsaacr.azurecr.io/wilderptsa-wp:3.147.82}"

# Compare against the checkout, even if the image was given a custom tag.
digest="$(sha256_file "$CONF")"
pta_version="$(plugin_version "$HERE/../../Azure Plugin/azure-plugin.php")"
if [[ ! "$IMAGE_REF" =~ ^[a-zA-Z0-9][a-zA-Z0-9._/@:-]*$ || ! "$pta_version" =~ ^[0-9][a-zA-Z0-9._-]*$ ]]; then
  echo "ERROR: invalid image reference or PTA Tools version" >&2
  exit 1
fi

echo "==> verifying plugins in $IMAGE_REF"
args=(--rm --platform linux/amd64 --entrypoint bash "$IMAGE_REF"
      /usr/local/share/wp-image/plugin-checks.sh "$digest" "$pta_version")
if [[ "$LOCAL" -eq 1 ]]; then
  docker run --pull=never "${args[@]}"
elif ! output="$(az acr run --subscription "$SUB" -r "${REGISTRY%%.*}" \
  --cmd "docker run ${args[*]}" /dev/null 2>&1)"; then
  echo "$output" >&2
  exit 1
else
  echo "$output"
  if [[ "$output" != *"Verified image plugins: $digest $pta_version"* ]]; then
    echo "ERROR: ACR did not confirm plugin versions — do not deploy this tag" >&2
    exit 1
  fi
fi
