#!/usr/bin/env bash
set -euo pipefail
php="${PHP:-php}"
args=(-n -d "extension=${MCP_EXTENSION:?set MCP_EXTENSION}")
"$php" "${args[@]}" --ri mcp
for file in src/*.php examples/*.php tests/*.php tests/fixture/*.php; do "$php" -n -l "$file" >/dev/null || { "$php" -n -l "$file"; exit 1; }; done
for test in server http-server http-client http-upstream http-sapi client catalogue lifecycle stdio-proxy; do "$php" "${args[@]}" "tests/$test.php"; done
"${MCP_SDK_PEER:?set MCP_SDK_PEER}" client "$php" "${args[@]}" tests/fixture/server.php
if [[ -n ${SWOOLE_SO:-} ]]; then
    "$php" "${args[@]}" -d "extension=$SWOOLE_SO" tests/swoole.php
    "$php" "${args[@]}" tests/swoole-gateway.php
fi
