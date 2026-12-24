# MCP for PHP

[![CI](https://github.com/Muvon/php-ext-mcp/actions/workflows/check.yml/badge.svg)](https://github.com/Muvon/php-ext-mcp/actions/workflows/check.yml)
[![License: Apache-2.0](https://img.shields.io/badge/License-Apache_2.0-blue.svg)](LICENSE)

Native [Model Context Protocol](https://modelcontextprotocol.io/specification/2026-07-28) servers, clients and gateways for PHP. Your application is plain PHP (Composer package `muvon/mcp`); framing, subprocesses, HTTP/TLS and the protocol model live in a small Rust extension (`mcp.so`) built on the official Rust SDK, [rmcp 3.12.1](https://docs.rs/rmcp/3.12.1/rmcp/). PHP handlers run synchronously on the PHP thread; nothing of yours executes on a Rust thread.

Targets **MCP 2026-07-28**; the 2025-11-25 `initialize` handshake remains available for legacy peers. The HTTP server host serves modern requests and stateless 2025-11-25 clients.

## What you can build

| Need | Use |
| --- | --- |
| A stdio MCP server for an IDE or agent | [`Mcp\Server`](src/Server.php) + [`Mcp\StdioServer`](src/StdioServer.php) — [example](examples/server.php) |
| A Streamable HTTP MCP server | [`Mcp\HttpServer`](src/HttpServer.php) behind [Swoole](examples/swoole-server.php) or a [plain PHP front controller](examples/http.php) |
| A PHP client for any MCP server | [`Mcp\Client`](src/Client.php) over stdio or HTTP |
| Bridge an existing server between stdio and HTTP | [`Mcp\Gateway`](src/Gateway.php): [stdio → HTTP](examples/http-upstream.php), [HTTP → stdio](examples/swoole-server.php), [transparent stdio relay](examples/stdio-proxy.php) |

Out of scope: an OAuth/authorization server, Windows, PHP below 8.5.13, a legacy HTTP session store, sandboxing of upstream tools. [Limits and security](#limits-and-security) lists the exact boundaries.

## Requirements

| Component | Supported |
| --- | --- |
| PHP | **8.5.13** and **8.6.0**, with separate NTS and ZTS CLI builds. The application API is identical on both; the extension binary is **not** — build one per PHP API and threading ABI. |
| Platform | Linux x86-64 is built and tested in CI. macOS uses the same commands (the Cargo configuration adds the dynamic-lookup link flag) but is not covered by CI. No Windows transport. |
| Swoole (optional) | **6.3.0 on PHP 8.5.13**. Stock Swoole does not build with PHP 8.6.0; use the plain PHP front controller there. |
| Toolchain | A current stable Rust toolchain (edition 2024) with Cargo, a C compiler, libclang, pkg-config, OpenSSL development headers for Linux TLS, and matching PHP CLI + development headers (`php-config`). |

Composer only loads the PHP classes; it never builds the extension.

## Install

### 1. Build the extension

```sh
export PHP="$(command -v php)" PHP_CONFIG="$(command -v php-config)"
# php and php-config must come from the same PHP build, or the module API will differ
test "$("$PHP" -n -r 'echo PHP_VERSION;')" = "$("$PHP_CONFIG" --version)"
cargo build --release --locked
```

The build produces `target/release/libmcp.so` on Linux and `libmcp.dylib` on macOS. Install it as `mcp.so` into the extension directory of that same PHP:

```sh
install -m 755 target/release/libmcp.so "$("$PHP_CONFIG" --extension-dir)/mcp.so"   # macOS: libmcp.dylib
```

Keep one build per PHP version and per threading model (NTS/ZTS); never mix binaries between them.

### 2. Load it

```sh
php -d extension=mcp.so --ri mcp
```

```
mcp

Version => 0.1.0
```

To make it permanent, add `extension=mcp.so` to the `php.ini` — or a scanned `.ini` file, listed by `php --ini` — of every SAPI and process that uses it: the CLI, FPM pools, Swoole workers, and the subprocesses that `Client::stdio()` spawns.

### 3. Install the PHP package

`composer.json` requires `ext-mcp`, so run Composer with the extension loaded:

```sh
composer install                                          # php.ini already loads mcp.so
php -d extension=mcp.so "$(command -v composer)" install  # otherwise
```

IDE stubs for the two native classes live in [stubs/mcp.php](stubs/mcp.php); never autoload that file.

## Quick start: a stdio server

The repository ships this server as [examples/server.php](examples/server.php):

```php
<?php
declare(strict_types=1);

use Mcp\Server;
use Mcp\StdioServer;

require __DIR__ . '/vendor/autoload.php';

$server = new Server('php-echo', '1.0.0');
$server->tool((object) [
    'name' => 'echo',
    'description' => 'Return the supplied arguments.',
    'inputSchema' => (object) ['type' => 'object'],
], static fn (object $params): object => (object) [
    'content' => [],
    'structuredContent' => $params->arguments ?? new stdClass(),
]);
StdioServer::run($server->handle(...));
```

Save this client as `demo.php` in the repository root:

```php
<?php
declare(strict_types=1);

use Mcp\Client;

require __DIR__ . '/vendor/autoload.php';

$client = Client::stdio([PHP_BINARY, __DIR__ . '/examples/server.php']);
try {
    $tools = $client->listTools(); // discovery already ran on connect
    $reply = $client->callTool('echo', (object) ['value' => 42]);
    echo json_encode([$tools->tools[0]->name, $reply->structuredContent, $reply->isError]), PHP_EOL;
} finally {
    $client->close();
}
```

`PHP_BINARY` must be a PHP that loads `mcp.so` (step 2): the child server process needs the extension as much as the parent does. For a throwaway run without touching system configuration, point `PHPRC` at a temporary ini containing `extension=/absolute/path/mcp.so` — the child inherits it. If you rely on `-d extension=mcp.so` instead, pass the same option inside the argv: `Client::stdio([PHP_BINARY, '-d', 'extension=mcp.so', …])`.

```sh
php demo.php
```

```
["echo",{"value":42},false]
```

Data model: JSON objects decode to PHP `stdClass` objects and JSON arrays to PHP lists. Use `(object) []`, not `[]`, for empty arguments and capabilities.

## HTTP: a Streamable HTTP server

Two hosts expose the same endpoint, `POST /mcp`:

| Host | Command | Notes |
| --- | --- | --- |
| Swoole | `php examples/swoole-server.php` | `127.0.0.1:8080`, coroutines enabled, 16 MiB package limit. Optional argv turns it into an HTTP → stdio gateway. |
| Plain PHP | `php -S 127.0.0.1:8080 examples/http.php` | No Swoole; CI exercises it under the built-in server. The PHP 8.6 path. |

Try either with curl:

```sh
curl -sS http://127.0.0.1:8080/mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -H 'Mcp-Protocol-Version: 2026-07-28' \
  -H 'Mcp-Method: tools/call' \
  -H 'Mcp-Name: echo' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"echo","arguments":{"value":42},"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}'
```

```
{"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","content":[],"structuredContent":{"value":42}}}
```

(The plain PHP host returns the same object with its keys in another order.)

Request contract enforced by `HttpServer`:

| Rule | Rejected with |
| --- | --- |
| `POST` to the configured path (`/mcp`) | 405 / 404 |
| `Content-Type: application/json`, body ≤ 16 MiB | 415 / 413 |
| `Accept` lists both `application/json` and `text/event-stream` | 406 |
| A request carrying an `Origin` must match the allowlist exactly; the default allowlist is empty | 403 |
| A modern request (`_meta` carries the protocol version): `Mcp-Protocol-Version` and `Mcp-Method` must equal the `_meta` protocol version and `method`, and the version must be `2026-07-28` | 400 (`-32020` / `-32022`) |
| A modern `tools/call`, `prompts/get` or `resources/read` must carry `Mcp-Name` equal to the `name` or `uri` | 400 (`-32020`) |
| A request without the modern `_meta` is a 2025-11-25 client: `initialize` is answered with `2025-11-25`; every later request must carry `Mcp-Protocol-Version: 2025-11-25`; its JSON-RPC errors travel in a 200 | 400 (`-32022`) |
| A 2025-11-25 request to a `Gateway` (its upstreams live for one exchange) | 400 (`-32020`) |

Responses are JSON, or an SSE stream (`text/event-stream`, `X-Accel-Buffering: no`) once a handler emits a notification such as progress. Notifications without an id are acknowledged with `202`. The endpoint is stateless: there is no `Mcp-Session-Id`. A modern request carries its own metadata; a 2025-11-25 request relies on the version header alone, since a stateless host keeps nothing from `initialize`.

A tool schema may mark an argument property with `x-mcp-header`; the host then requires the mirrored `Mcp-Param-<Header>` request header to match before the handler runs. The bundled client mirrors these headers by itself once it has listed the tools.

To wire your own Swoole host:

```php
$host = new Swoole\Http\Server('127.0.0.1', 8080);
$host->set(['enable_coroutine' => true, 'package_max_length' => 16 * 1024 * 1024]);
$host->on('request', new Mcp\HttpServer($app, ['https://app.example'])); // exact trusted origins
```

## Writing a server

`new Server(string $name, string $version, object $capabilities = new stdClass(), string $instructions = '')`

`$instructions` tells the client's model how to use the server as a whole. It is sent in `initialize` and `server/discover`; `''` sends none.
Not every client passes it on and some cut it, so put what matters most first and keep each tool's description complete.

| Call | Behaviour |
| --- | --- |
| `$server->tool(object $definition, callable $handler)` | Registers a tool; `name` and `inputSchema` (an object) are required. Handler: `fn (object $params, ?callable $emit)`. `$params` is the raw `tools/call` params, including `_meta`, `requestState` and `inputResponses`. |
| `$server->on(string $method, callable $handler)` | Registers any other request or notification method. Handler: `fn (object $params, ?callable $emit, int\|string\|null $id)`; use `$id` to tag subscription acknowledgements and events. Your code owns schemas, authorization, cursors, task storage and side effects. Built-in methods cannot be overridden. |
| `$server->handle(string $json, ?callable $emit = null): ?string` | Processes one wire frame; returns the response frame, or `null` for a notification. Transports call this. |

Handler results:

- An object or array becomes the `result` (`content` defaults to `[]`); a string becomes a text content block; `null` becomes an empty result. Return `['isError' => true, 'content' => [...]]` for a failure the model should see.
- Throw `Mcp\RpcError` for a JSON-RPC error; its code, message and data go on the wire. Any other exception becomes `isError: true` with "Tool execution failed" (tools) or `-32603 Internal error` (custom methods). Exception messages never reach the peer.
- `$emit('notifications/progress', (object) [...])` sends a notification before the result; both hosts support it.
- Advertise in `$capabilities` only what your handlers implement. `tools` is added automatically when a tool is registered.

Modern (2026-07-28) requests carry `_meta` with `io.modelcontextprotocol/protocolVersion` and `io.modelcontextprotocol/clientCapabilities`; the client adds these for you. `Server` also accepts the legacy `initialize` / `notifications/initialized` handshake over stdio.

`StdioServer::run()` is sequential: stdout belongs to MCP only (write diagnostics to `STDERR`), frames are limited to 16 MiB, and a running blocking handler cannot be interrupted by an incoming cancellation.

## Writing a client

`Client::stdio(array $argv, ?object $identity = null, ?object $capabilities = null, float $timeout = 30, bool $legacy = false)`
`Client::http(string $url, ?string $token = null, ?object $identity = null, ?object $capabilities = null, float $timeout = 30, bool $legacy = false)`

Discovery runs on connect (`server/discover`); `$client->version` and `$client->serverInfo` hold the negotiated version and the peer's metadata. A peer that only speaks the 2025-11-25 handshake is detected automatically; pass `legacy: true` for a known legacy server to skip discovery. `http()` sends a separately obtained bearer token over HTTPS — the package implements no OAuth discovery, DCR, login or token refresh.

| Method | Purpose |
| --- | --- |
| `listTools()`, `listPrompts()`, `listResources()`, `listResourceTemplates()` | One page each, including the opaque `nextCursor`; pass it back to paginate. |
| `callTool($name, $arguments = null, $onNotification = null): ToolResult` | `ToolResult` exposes `$type`, `$isError`, `$content` (list of blocks), `$structuredContent` and `$raw` — the entire decoded result, including metadata, task handles and input requests. |
| `getPrompt()`, `readResource()`, `complete()` | The standard methods. |
| `request($method, $params = null, $onNotification = null)` | Any core or extension method, with the raw result. `$onNotification` receives every notification that interleaves. |
| `requestWithInput($method, $params, $answer, $maxRounds = 4)` | Bounded multi-round trip (MRTR): `$answer($input, $key)` decides exactly what to release for each `input_required` request. |
| `listen($notifications, $onNotification)` | Subscribes and consumes events until completion; use a dedicated client and an appropriate timeout. |
| `onPeerRequest(callable)` | Answers legacy server-to-client requests (sampling, roots, elicitation). Modern peers receive `-32601`. |
| `notify($method, $params = null)`, `close()` | Notifications and teardown. |

Rules that keep a client correct:

- **One in-flight request per client.** Create a second client for concurrency — in Swoole, one per coroutine.
- **Nothing is replayed.** A timeout, I/O failure or mismatched response id closes the connection; create a new client instead of retrying a side-effecting call. A failed discovery probe is the only exchange that may be retried, with the legacy handshake.
- **JSON-RPC errors are exceptions; tool failures are results.** A protocol error from the peer is thrown as `Mcp\RpcError` (`getCode()`, `getMessage()`, `$data`); a failed tool call returns a `ToolResult` with `isError: true`.
- Only use what the peer advertises in `$client->serverInfo->capabilities` — `tasks/get`, for example, is an optional extension, not a core method. Roots, sampling and user input are never released implicitly; your callback decides what to answer.
- `$timeout` is in seconds, within (0, 86400], and bounds every exchange including discovery.

## Swoole

Create clients **inside a worker after fork**. Each live upstream has a bounded native transport queue and its own Tokio reactor; PHP waits on a readiness descriptor with `Swoole\Coroutine\System::waitEvent` inside a coroutine, so other coroutines keep running while a peer is slow. No PHP callable runs on a Tokio thread, and no Swoole hooks need to be enabled. Outside a coroutine the same client waits synchronously. Limit the number of concurrent clients like any other outbound connection pool. Swoole 6.3.0 exists for PHP 8.5.13 only.

## Gateways and relays

| Direction | How |
| --- | --- |
| stdio → HTTP | `php examples/http-upstream.php https://upstream.example/mcp` (`Gateway::http`) |
| HTTP → stdio | `php examples/swoole-server.php /opt/tools/server arg`, or `$host->on('request', new Mcp\HttpServer(Mcp\Gateway::stdio(['/opt/tools/server'])))` |
| stdio → stdio, byte-transparent | `php examples/stdio-proxy.php /absolute/path/to/server arg1` |

A gateway exchange opens an isolated upstream per request, forwards the original id and metadata, streams notifications, and closes the upstream when done. Use a **modern, stateless** upstream: a subprocess's in-memory state does not survive separate HTTP requests. When the gateway serves HTTP, `tools/call` first consults the upstream catalogue so schema-declared routing headers can be validated before execution.

The operator owns the executable, environment, upstream URI and bearer token — never accept them from downstream parameters. A gateway is not a sandbox, an OAuth issuer or a credential-forwarding proxy.

## Limits and security

- Frames up to 16 MiB (stdio and HTTP), bounded queues, request deadlines. No background delivery of callbacks, implicit MRTR approval, automatic task scheduling, or cross-request gateway session affinity.
- Downstream authentication, TLS termination, rate limits, body limits in front of the SAPI, process sandboxing and integrity protection for server-issued state (`requestState`, cursors, task handles) belong to the deployment and the application.
- Behind a reverse proxy: preserve singleton `Mcp-*` headers, reject duplicates before a SAPI collapses them, enforce body limits before buffering, and disable proxy and PHP output buffering for SSE.
- The RMCP HTTP transport reserializes SDK models: unknown fields on known message types may not survive over HTTP. Raw stdio frames keep custom fields.
- `NativeProtocol::validate*()` checks message shape, not application data; it is not a JSON Schema validator.

See [doc/compatibility.md](doc/compatibility.md) for the full boundary table, the protocol method map and the official specification links.

## Verification

```sh
bash ci/check.sh                               # fmt, clippy, build, composer validate, PHP suites, independent Rust SDK peer
SWOOLE_SO=/path/to/swoole.so bash ci/check.sh  # additionally: Swoole coroutine client and live HTTP → stdio gateway
```

`ci/check.sh` expects `php` and `php-config` on `PATH` (or `PHP` / `PHP_CONFIG`), Composer and a Rust toolchain. GitHub Actions runs it on Linux for both NTS and ZTS against PHP 8.5.13 (with Swoole 6.3.0) and 8.6.0 (without Swoole).

## Troubleshooting

| Symptom | Cause and fix |
| --- | --- |
| `Unable to initialize module … These options need to match` or `undefined symbol: executor_globals` | The `.so` was built against a different PHP API (other minor version, ZTS vs NTS, different `php-config`). Rebuild with the matching `PHP` / `PHP_CONFIG`; keep one build per PHP version. |
| `Extension 'mcp' not present` or `Class "Mcp\NativeProtocol" not found` | The extension is not loaded in that process. Check `php -m`, `php --ini`, the FPM pool, Swoole workers and child argv. |
| Composer reports that `ext-mcp` is missing | Run Composer with the extension loaded (step 3). |
| HTTP `403` | The request carried an `Origin` outside the allowlist; configure exact trusted origins. |
| HTTP `406` | `Accept` must list both `application/json` and `text/event-stream`. |
| HTTP `400` with `-32020` | A `Mcp-Protocol-Version`, `Mcp-Method` or `Mcp-Name` header is missing or does not match the frame. |
| HTTP `400` with `-32022` from a 2025-11-25 client | The request lacked `Mcp-Protocol-Version: 2025-11-25`; send the version `initialize` returned on every request. |
| `MCP deadline exceeded` or `Mismatched JSON-RPC response id` | The connection was closed; create a new client. Requests are never replayed. |
| `oversized or unterminated stdio frame` right after `Client::stdio()` connects | The child server did not load the extension; its fatal error went to stdout. Load `mcp.so` through `php.ini` or pass `-d extension=mcp.so` in the argv (step 2). |
| Swoole missing on PHP 8.6 | Stock Swoole 6.3.0 does not build there. Use PHP 8.5.13 with Swoole, or the plain PHP front controller. |

## License

[Apache-2.0](LICENSE). Packaging, publishing and deployment are separate steps.
