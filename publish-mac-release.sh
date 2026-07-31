#!/bin/bash
set -euo pipefail

REPOSITORY="datkinson82/SingWS"

usage() {
    cat <<'EOF'
Publish one or both SingWS macOS DMGs to a GitHub release.

Usage:
  ./publish-mac-release.sh SingWS-0.3.13.0-arm64.dmg
  ./publish-mac-release.sh SingWS-0.3.13.0-intel.dmg
  ./publish-mac-release.sh SingWS-0.3.13.0-arm64.dmg SingWS-0.3.13.0-intel.dmg

Each release keeps one versioned DMG per architecture.
EOF
}

if [[ "$#" -lt 1 ]]; then
    usage
    exit 2
fi

command -v gh >/dev/null 2>&1 || {
    echo "GitHub CLI is required. Install it with: brew install gh"
    exit 1
}

gh auth status --hostname github.com >/dev/null 2>&1 || {
    echo "GitHub CLI is not signed in. Run: gh auth login"
    exit 1
}

VERSION=""
INPUT_FILES=()

for dmg in "$@"; do
    [[ -f "$dmg" ]] || {
        echo "DMG not found: $dmg"
        exit 1
    }

    filename="$(basename "$dmg")"
    if [[ "$filename" =~ ^SingWS-([0-9]+\.[0-9]+\.[0-9]+\.[0-9]+)-(arm64|intel)\.dmg$ ]]; then
        file_version="${BASH_REMATCH[1]}"
    else
        echo "Unexpected filename: $filename"
        echo "Expected: SingWS-x.x.x.x-arm64.dmg or SingWS-x.x.x.x-intel.dmg"
        exit 1
    fi

    if [[ -n "$VERSION" && "$VERSION" != "$file_version" ]]; then
        echo "All DMGs must have the same version."
        exit 1
    fi

    VERSION="$file_version"
    INPUT_FILES+=("$dmg")
done

TAG="v${VERSION}"
if gh release view "$TAG" --repo "$REPOSITORY" >/dev/null 2>&1; then
    echo "Adding files to existing release $TAG..."
    gh release upload "$TAG" "${INPUT_FILES[@]}" \
        --repo "$REPOSITORY" \
        --clobber
else
    echo "Creating draft release $TAG..."
    gh release create "$TAG" "${INPUT_FILES[@]}" \
        --repo "$REPOSITORY" \
        --title "SingWS ${VERSION}" \
        --notes "SingWS ${VERSION} for macOS." \
        --draft
fi

echo
ASSET_NAMES="$(gh release view "$TAG" \
    --repo "$REPOSITORY" \
    --json assets \
    --jq '.assets[].name')"

if grep -qx "SingWS-${VERSION}-arm64.dmg" <<<"$ASSET_NAMES" &&
   grep -qx "SingWS-${VERSION}-intel.dmg" <<<"$ASSET_NAMES"; then
    gh release edit "$TAG" \
        --repo "$REPOSITORY" \
        --draft=false \
        --latest
    echo "Published SingWS ${VERSION} as the latest release."
else
    echo "Uploaded this build to draft release $TAG."
    echo "The release will become public automatically after the other Mac build is uploaded."
fi

echo
echo "Permanent Apple Silicon link:"
echo "  https://singws.com/download-mac.php?arch=arm64"
echo "Permanent Intel link:"
echo "  https://singws.com/download-mac.php?arch=intel"
