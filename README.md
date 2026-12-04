# MCP for PHP

Build an MCP server, connect to one as a client, or expose a stdio tool server over Streamable HTTP. The target is [MCP 2026-07-28](https://modelcontextprotocol.io/specification/2026-07-28), using the [official Rust SDK, rmcp 3.12.1](https://docs.rs/rmcp/3.12.1/rmcp/). PHP 8.5.13 and PHP 8.6 use the same application API, **not** the same extension binary.

## Build

On Linux or macOS, use Cargo, a C compiler, libclang, pkg-config, OpenSSL development libraries, and matching PHP CLI/development headers. Composer loads the PHP classes; it does not build the native extension.

```sh
export PHP="$(command -v php)" PHP_CONFIG="$(command -v php-config)"
cargo build --release --locked
# Linux (on macOS the build output is libmcp.dylib):
install -m 755 target/release/libmcp.so "$(php-config --extension-dir)/mcp.so"
# Add extension=mcp.so to the configuration for the SAPI that will load it.
php --ri mcp
composer install
```

## Create a server

```php
use Mcp\Server;
use Mcp\StdioServer;

require __DIR__ . '/vendor/autoload.php';

$server = new Server('catalog', '1.0.0');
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

For HTTP, pass the server to the [Swoole host](examples/swoole-server.php) or use the [plain PHP front controller](examples/http.php) without Swoole. Both expose POST `/mcp`; the default rejects any supplied browser Origin. Configure exact trusted origins explicitly. Keep diagnostics off stdout in a stdio server. JSON objects are PHP objects; JSON lists are PHP lists. Use `(object) []`, not `[]`, for empty arguments and capabilities.

## Use a client

```php
use Mcp\Client;
use Mcp\RpcError;

require __DIR__ . '/vendor/autoload.php';

$client = Client::stdio([PHP_BINARY, __DIR__ . '/examples/server.php']);
// Or: Client::http('https://example.org/mcp', token: $upstreamCredential);
try {
    $tools = $client->listTools();
    $reply = $client->callTool('echo', (object) ['value' => 42]);
    var_dump($reply->structuredContent, $reply->isError);
} catch (RpcError $e) {
    // A JSON-RPC failure, distinct from a tool result with isError=true.
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
} finally {
    $client->close();
}
```

Discovery runs on connect. A recognized legacy-only peer can use the 2025-11-25 handshake; pass `legacy: true` for a known legacy server that does not answer discovery. Ordinary requests are never replayed after an I/O failure. A timeout or mismatched response id invalidates the connection.

- Use `listResources()`, `listResourceTemplates()`, `readResource()`, `listPrompts()`, `getPrompt()` and `complete()` for the standard methods. List methods return a single page including its opaque `nextCursor`.
- `request($method, $params, $onNotification)` exposes core and extension methods without losing the wire-level result. For example, `tasks/get` is an **optional extension**, not a core method. Only use capabilities the peer actually advertises.
- `callTool()` returns a `ToolResult`; its `raw` field retains the entire decoded result including metadata, structured content, task handles or input requests. `requestWithInput()` runs bounded, explicit multi-round trips; its application callback decides what data to release. Do not expose filesystem roots, model sampling or user input implicitly.
- `listen($filter, $onNotification)` consumes an opted-in subscription. Give it a dedicated client and an appropriate timeout. Do not share a client between simultaneously executing requests.
- Server-side `on($method, $handler)` registers an application handler for methods beyond the tool registry. The handler receives `($params, $emit, $id)`; use the original request id to tag subscription acknowledgements and events. Advertise matching capabilities; application code owns its schemas, authorization, cursor semantics, task storage and side effects.

## Swoole and proxies

Create clients **inside a worker after fork**. Each live upstream has a bounded native transport queue and its own Tokio reactor. PHP waits on a readiness descriptor using `Swoole\Coroutine\System::waitEvent` inside a Swoole coroutine. No PHP callable or zval runs on a Tokio thread. Outside coroutines the same client waits synchronously. Limit the number of concurrent clients like any other outbound connection pool.

For a byte-transparent, bidirectional **stdio → stdio** relay, run:

```sh
php examples/stdio-proxy.php /absolute/path/to/server arg1
```

For **stdio → Streamable HTTP**, run `php examples/http-upstream.php https://upstream.example/mcp`. For **Streamable HTTP → stdio**, register the gateway with the same HTTP adapter:

```php
$gateway = Mcp\Gateway::stdio(['/opt/tools/server']);
$host->on('request', new Mcp\HttpServer($gateway));
```

A gateway exchange opens an isolated upstream, forwards its original id and metadata, streams notifications, and closes the upstream. Tool calls also consult the upstream tool catalogue to validate schema-declared routing headers before execution. Use a **modern, stateless** upstream: a subprocess's in-memory state does not survive separate HTTP requests. Never accept the executable, environment, upstream URI or bearer token from downstream parameters. A gateway is not a sandbox, an OAuth issuer, or a credential-forwarding proxy.

## Verification

```sh
bash ci/check.sh                       # ABI load, clippy, PHP suites, independent Rust SDK peer
SWOOLE_SO=/path/to/swoole.so bash ci/check.sh
```

See [compatibility and limits](doc/compatibility.md) for supported transports, Swoole versions and official protocol references. Production packaging, publishing and deployment are separate steps.
