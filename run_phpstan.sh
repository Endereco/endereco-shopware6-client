#!/usr/bin/env bash

# Define Shopware versions to analyse against (one phpstan.<version>.neon per version)
versions=("6.6.0.0" "6.6.1.2" "6.6.3.1" "6.6.4.1" "6.6.5.1" "6.6.6.1" "6.6.7.1" "6.6.8.2" "6.6.9.0" "6.6.10.31")

# phpstan is installed separately in tools/phpstan and runs from there
cd "$(dirname "$0")/tools/phpstan" || exit 1

output_dir=$(mktemp -d)
trap 'rm -rf "$output_dir"' EXIT

# Run all versions in parallel; each writes its output to its own file
pids=()

for version in "${versions[@]}"; do
    vendor/bin/phpstan analyse \
        -c "../../phpstan.$version.neon" \
        --memory-limit=-1 \
        --no-progress \
        > "$output_dir/$version.log" 2>&1 &
    pids+=($!)
done

# Wait for all parallel jobs and collect the failed versions
failed_versions=()

for i in "${!pids[@]}"; do
    version="${versions[$i]}"
    if wait "${pids[$i]}"; then
        echo "Shopware $version: OK"
    else
        echo "Shopware $version: FAILED"
        failed_versions+=("$version")
    fi
done

if [ ${#failed_versions[@]} -gt 0 ]; then
    for version in "${failed_versions[@]}"; do
        echo ""
        echo "PHPStan errors with Shopware $version:"
        cat "$output_dir/$version.log"
    done
    exit 1
else
    echo "No PHPStan errors found."
fi
