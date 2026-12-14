#!/usr/bin/env bash
#
# Checks that built macOS apps are signed in a way macOS accepts. Run it on a Mac, with one pattern for each app the
# build should have made, so that a missing app fails too:
#
#   bash .github/scripts/check-macos-signature.sh nativephp/electron/dist/mac/*.app nativephp/electron/dist/mac-arm64/*.app
#
# The release workflow runs it before it attaches the installers. Nothing in the build fails when an app is left
# unsigned, and on Apple Silicon macOS then tells everyone who downloads it that it "is damaged and can't be opened".
# That is what happened to 0.28.0.
#
# For every app it checks that:
#
# 1. The signature is valid and covers the whole app, including the frameworks and helper apps inside it.
# 2. A signature with the hardened runtime and no Apple team, which is what a build gets without a certificate (ad hoc)
#    or with a self-signed one, comes with the entitlement that lets the app and each of its helper apps load the app's
#    own frameworks. Without it the app quits at launch (see App\Console\Commands\PrepareDesktopBuild). A Developer ID
#    has a team, and its apps load their frameworks without the entitlement.
set -euo pipefail

library_validation="com.apple.security.cs.disable-library-validation"

if [ "$#" -eq 0 ]; then
    echo "Usage: $0 <path to an .app>..." >&2
    exit 2
fi

failed=0

for app in "$@"; do
    if [ ! -d "$app" ]; then
        echo "::error::There is no app at ${app}"
        failed=1
        continue
    fi

    if ! verification="$(codesign --verify --deep --strict --verbose=2 "$app" 2>&1)"; then
        echo "::error::${app} is not signed, or its signature does not cover the whole app. On Apple Silicon, macOS reports a downloaded copy as damaged."
        echo "$verification"
        failed=1
        continue
    fi

    # For example "adhoc,runtime" for an ad hoc signature, or "runtime" for one made with a certificate.
    details="$(codesign --display --verbose=2 "$app" 2>&1)"
    flags="$(printf '%s\n' "$details" | sed -n 's/.*flags=[^(]*(\([^)]*\)).*/\1/p' | head -n 1)"
    # A team's identifier for a Developer ID, "not set" for an ad hoc signature and for a self-signed certificate.
    team="$(printf '%s\n' "$details" | sed -n 's/^TeamIdentifier=//p' | head -n 1)"

    case ",${flags}," in
        *,runtime,*)
            if [ -z "$team" ] || [ "$team" = "not set" ]; then
                loads_its_frameworks=1
                for code in "$app" "$app"/Contents/Frameworks/*.app; do
                    # An app without helper apps leaves the pattern as it is.
                    [ -d "$code" ] || continue

                    entitlements="$(codesign --display --entitlements - "$code" 2>&1 || true)"
                    case "$entitlements" in
                        *"$library_validation"*) ;;
                        *)
                            echo "::error::${code} is signed with the hardened runtime and without an Apple team (ad hoc, or with a self-signed certificate), but without the ${library_validation} entitlement. The app would quit at launch."
                            loads_its_frameworks=0
                            ;;
                    esac
                done

                if [ "$loads_its_frameworks" -eq 0 ]; then
                    failed=1
                    continue
                fi
            fi
            ;;
    esac

    echo "${app}: the signature is valid and covers the whole app (${flags:-no flags}, team ${team:-not set})"
done

exit "$failed"
