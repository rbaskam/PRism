#!/usr/bin/env bash
#
# Checks that built macOS apps are signed in a way macOS accepts. Run it on a Mac:
#
#   bash .github/scripts/check-macos-signature.sh nativephp/electron/dist/mac*/*.app
#
# The release workflow runs it before it attaches the installers. Nothing in the build fails when an app is left
# unsigned, and on Apple Silicon macOS then tells everyone who downloads it that it "is damaged and can't be opened".
# That is what happened to 0.28.0.
#
# For every app it checks that:
#
# 1. The signature is valid and covers the whole app, including the frameworks and helper apps inside it.
# 2. An ad hoc signature with the hardened runtime, which is what a build without a Developer ID certificate gets,
#    comes with the entitlement that lets the app load its own frameworks. Without it the app quits at launch
#    (see App\Console\Commands\PrepareDesktopBuild).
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

    # For example "adhoc,runtime" for an ad hoc signature, or "runtime" for a Developer ID.
    flags="$(codesign --display --verbose=2 "$app" 2>&1 | sed -n 's/.*flags=[^(]*(\([^)]*\)).*/\1/p' | head -n 1)"

    case ",${flags}," in
        *,adhoc,*)
            case ",${flags}," in
                *,runtime,*)
                    if ! codesign --display --entitlements - "$app" 2>&1 | grep -q "$library_validation"; then
                        echo "::error::${app} is signed ad hoc with the hardened runtime, but without the ${library_validation} entitlement. It would quit at launch."
                        failed=1
                        continue
                    fi
                    ;;
            esac
            ;;
    esac

    echo "${app}: the signature is valid and covers the whole app (${flags:-no flags})"
done

exit "$failed"
