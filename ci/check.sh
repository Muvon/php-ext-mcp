#!/usr/bin/env bash
set -euo pipefail
export PHP="${PHP:-$(command -v php)}" PHP_CONFIG="${PHP_CONFIG:-$(command -v php-config)}"
test "$("$PHP" -n -r 'echo PHP_VERSION;')" = "$("$PHP_CONFIG" --version)"
cargo fmt --check
cargo clippy --locked --lib --example sdk-peer -- -D warnings
cargo build --locked --lib --example sdk-peer
artifacts="$(cd "${CARGO_TARGET_DIR:-target}" && pwd)/debug"
export MCP_EXTENSION="$artifacts/libmcp.so" MCP_SDK_PEER="$artifacts/examples/sdk-peer"
composer_bin="${COMPOSER_BINARY:-$(command -v composer)}"
"$PHP" -n -d "extension=$MCP_EXTENSION" "$composer_bin" validate --strict
"$PHP" -n -d "extension=$MCP_EXTENSION" "$composer_bin" install --no-interaction --no-plugins --no-scripts
bash tests/run.sh
