#!/usr/bin/env bash
#
# Publish a Tallport release that installations pick up through the built-in
# updater (System > Status > Update Now, or `php artisan tallport:update`).
#
#   ./release.sh ["release notes"] [extra gh release create options]
#   ./release.sh version ["release notes"] [extra gh release create options]
#   ./release.sh -m "release notes" ...
#
# Without a version, the last number of the current version is incremented
# (1.8.243.4 -> 1.8.243.5); give one only for a significant change.
# Release notes are optional: they go at the top of the GitHub release,
# above the list of changes GitHub generates, and into the release commit.
# Any argument that isn't a version number is taken as the notes.
#
# Extra options go to `gh release create`, e.g. --draft to review the release
# on GitHub before publishing it: installations only see published releases
# that are not marked as pre-release.
#
# This bumps 'version' in config/app.php only; 'compatibility_version' is the
# FreeScout version for FreeScout modules and is changed by hand.
#
# The release is checked here, not by waiting for CI: dependencies, published
# assets, MariaDB tests and the full ./test.sh (with the browser tests: this machine
# needs Chrome) must pass before publication.
# SKIP_TESTS=1 SKIP_TESTS_REASON="..." skips tests only in an emergency.

set -euo pipefail

cd "$(dirname "$0")"

current=$(sed -n "s/^[[:space:]]*'version'[[:space:]]*=>[[:space:]]*'\([^']*\)'.*/\1/p" config/app.php)
if [ -z "$current" ]; then
    echo "Cannot read the current version from config/app.php" >&2
    exit 1
fi

# Name the repository explicitly: with an upstream remote gh can't pick one.
repo=$(git remote get-url origin | sed -E 's#^(git@github\.com:|ssh://git@github\.com/|https://github\.com/)##; s#\.git$##')

version=""
notes=""
gh_options=()
while [ $# -gt 0 ]; do
    case "$1" in
        -m|--message)
            if [ $# -lt 2 ]; then
                echo "$1 needs the release notes as its value" >&2
                exit 1
            fi
            notes="$2"
            shift 2
            ;;
        -*)
            # Options for gh release create (with their values, if any).
            gh_options+=("$@")
            break
            ;;
        *)
            if [ -z "$version" ] && [ -z "$notes" ] && [[ "$1" =~ ^[0-9]+(\.[0-9]+)*$ ]]; then
                version="$1"
            elif [ -z "$notes" ]; then
                notes="$1"
            else
                echo "Unexpected argument: $1 (quote the release notes)" >&2
                exit 1
            fi
            shift
            ;;
    esac
done

if [ -z "$version" ]; then
    version=$(echo "$current" | awk -F. -v OFS=. '{ $NF++; print }')

    # A previous run committed "Release <current>" but didn't get to create the
    # GitHub release: finish that one instead of bumping again. Only a clear
    # "not found" counts; any other error (network, API) stops the script.
    if [ -n "$(git log --format=%H --grep="^Release $current\$" -1)" ]; then
        if ! view_output=$(gh release view "$current" --repo "$repo" 2>&1 >/dev/null); then
            if [ "$view_output" = "release not found" ]; then
                version="$current"
            else
                echo "Cannot check whether release $current exists on GitHub: $view_output" >&2
                exit 1
            fi
        fi
    fi
fi

if ! [[ "$version" =~ ^[0-9]+(\.[0-9]+)*$ ]]; then
    echo "Invalid version: $version" >&2
    exit 1
fi
if [ "$version" != "$current" ] && ! php -r 'exit(version_compare($argv[1], $argv[2], ">") ? 0 : 1);' "$version" "$current"; then
    echo "Version $version must be higher than the current version $current" >&2
    exit 1
fi

if [ "$(git rev-parse --abbrev-ref HEAD)" != "main" ]; then
    echo "Releases are made from main" >&2
    exit 1
fi
if [ -n "$(git status --porcelain)" ]; then
    echo "Commit or stash your changes first" >&2
    exit 1
fi
git fetch --quiet origin main
if ! git merge-base --is-ancestor origin/main HEAD; then
    echo "main is behind or has diverged from origin/main: pull first" >&2
    exit 1
fi

if [ "${SKIP_TESTS:-}" = "1" ] && [ -z "${SKIP_TESTS_REASON:-}" ]; then
    echo "SKIP_TESTS=1 requires SKIP_TESTS_REASON for the release notes" >&2
    exit 1
fi

# Dependency integrity and audits cannot be skipped by SKIP_TESTS.
echo "Checking release dependencies and published assets"
if ! ./release-check.sh > /tmp/tallport-release-check.log 2>&1; then
    tail -30 /tmp/tallport-release-check.log >&2
    echo "Release checks failed: see /tmp/tallport-release-check.log" >&2
    exit 1
fi
tail -5 /tmp/tallport-release-check.log

if [ "${SKIP_TESTS:-}" = "1" ]; then
    echo "WARNING: releasing without running the tests (SKIP_TESTS=1): $SKIP_TESTS_REASON" >&2
    bypass_note="Tests skipped for this release: $SKIP_TESTS_REASON"
    if [ -n "$notes" ]; then
        notes="$notes"$'\n\n'"$bypass_note"
    else
        notes="$bypass_note"
    fi
else
    echo "Running MariaDB schema and search checks"
    if ! DB_TEST_DRIVER=mysql ./test.sh --filter='Snapshot.DatabaseSchemaTest|Feature.SearchTest' --fail-on-skipped > /tmp/tallport-release-db-tests.log 2>&1; then
        tail -30 /tmp/tallport-release-db-tests.log >&2
        echo "MariaDB checks failed: see /tmp/tallport-release-db-tests.log" >&2
        exit 1
    fi

    echo "Running ./test.sh on MariaDB"
    if ! BROWSER_TESTS=1 DB_TEST_DRIVER=mysql ./test.sh > /tmp/tallport-release-tests.log 2>&1; then
        tail -30 /tmp/tallport-release-tests.log >&2
        echo "Tests failed: see /tmp/tallport-release-tests.log" >&2
        exit 1
    fi
    tail -2 /tmp/tallport-release-tests.log
fi

if [ "$version" = "$current" ]; then
    echo "Finishing release $version"
else
    echo "Releasing $current -> $version"
    sed -i "s/^\([[:space:]]*'version'[[:space:]]*=>[[:space:]]*'\)$current'/\1$version'/" config/app.php
    if [ -n "$notes" ]; then
        git commit --quiet -m "Release $version" -m "$notes" config/app.php
    else
        git commit --quiet -m "Release $version" config/app.php
    fi
fi

if [ -n "$notes" ]; then
    gh_options=(--notes "$notes" "${gh_options[@]}")
fi

git push --quiet origin main
gh release create "$version" --repo "$repo" --target main --title "Tallport $version" --generate-notes "${gh_options[@]}"
