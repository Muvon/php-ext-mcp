# Protocol and runtime boundaries

| Layer | Contract |
| --- | --- |
| PHP ABI | Linux x86-64 PHP **8.5.13** and **8.6.0**; separate builds for NTS and ZTS on each PHP API. Do not mix ZTS/NTS, libc targets, or module APIs. No Windows transport implementation. |
| Swoole | **6.3.0 on PHP 8.5.13**. Stock Swoole does **not** build with PHP 8.6.0; even the [upstream version guard](https://github.com/swoole/swoole-src/blob/77035a6c5162c22b7a94bb744b02eaf91a493130/ext-src/php_swoole_private.h#L148-L152) excludes it. Plain PHP on 8.6 does not require Swoole. No hooks need to be enabled for native MCP client waits. For 8.6 HTTP hosting use the plain PHP front controller until upstream Swoole supports that ABI. |
| Native extension | rmcp **3.12.1** wire models and Streamable HTTP client (including JSON/SSE, TLS and routing headers); Tokio handles stdio subprocesses, backpressure and completion signals. Raw stdio frames retain custom fields rather than round-tripping them through a typed Rust model. The RMCP HTTP transport serializes SDK models: do not assume **unknown fields on known message types** survive reserialization over HTTP. |
| Composer package | Client exchanges, PHP method dispatch, registration, typed tool results, stdio and Swoole HTTP hosts. SDK deserialization is not a JSON Schema validator for application data. Application callbacks run on the PHP thread. |
| Lifecycle | Modern metadata on every request and optional discovery (the high-level client always probes). A separate legacy initialize/initialized path targets 2025-11-25. An unanswered discovery probe is not an invitation to replay a side-effecting request. The PHP HTTP host serves 2025-11-25 clients statelessly (no session id) next to modern requests; it is not a legacy HTTP session store. |
| Concurrency | Independent clients can run in independent Swoole coroutines; one in-flight exchange per high-level client. Use a dedicated instance for long-lived subscriptions. The simple stdio server is sequential: a running blocking handler cannot be preempted by an incoming cancellation. |
| Limits | 16 MiB stdio frames, bounded queues, request deadlines; no background delivery of user callbacks, implicit MRTR approval, automatic task scheduling, or cross-request gateway session affinity. Authentication, TLS termination, resource limits, process sandboxing and integrity protection for server-issued state are deployment/application responsibilities. |

## Method map

The protocol date and the SDK crate version are different identifiers. Use the
[versioned specification](https://modelcontextprotocol.io/specification/2026-07-28),
[revision changelog](https://modelcontextprotocol.io/specification/2026-07-28/changelog)
and [RMCP API docs](https://docs.rs/rmcp/3.12.1/rmcp/) together.

| Protocol family | PHP entry points and application responsibilities |
| --- | --- |
| [Discovery](https://modelcontextprotocol.io/specification/2026-07-28/server/discover) | Client connection; server discovery with capabilities and metadata. Do not advertise features your handlers don't implement. |
| [Tools](https://modelcontextprotocol.io/specification/2026-07-28/server/tools) | Server tool registration, list/call; client list/call. Preserve arbitrary structured JSON, cache hints, error results and protocol-level errors separately. |
| [Resources and templates](https://modelcontextprotocol.io/specification/2026-07-28/server/resources) | List/read/template RPCs; handlers implement URI resolution, access control, pagination, and text/blob contents. |
| [Prompts](https://modelcontextprotocol.io/specification/2026-07-28/server/prompts) / [completion](https://modelcontextprotocol.io/specification/2026-07-28/server/utilities/completion) | List/get and completion RPCs; handlers own templates, arguments and completion logic. |
| [Multi-round trips](https://modelcontextprotocol.io/specification/2026-07-28/basic/patterns/mrtr) | Return input_required; client can handle requests manually or use a bounded callback loop. Echo requestState exactly; servers must authenticate it if it influences authorization or execution. |
| [Subscriptions](https://modelcontextprotocol.io/specification/2026-07-28/basic/patterns/subscriptions) and [progress](https://modelcontextprotocol.io/specification/2026-07-28/basic/patterns/progress) | Register subscriptions/listen, emit notifications and process them using the client callback. Opt-in filters, subscription identifiers, cancellation points and progress/log association belong to the producing handler. |
| [Extensions](https://modelcontextprotocol.io/extensions/overview) | Generic method registration/request, raw result and metadata. An extension is not automatically enabled because the transport can carry its messages. |
| [stdio](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/stdio) / [Streamable HTTP](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/streamable-http) | Both client transports; CLI, Swoole and synchronous HTTP server adapters. Both directions of the modern HTTP/stdio bridge are exercised against real peers. The stdio relay is byte-transparent. The modern HTTP gateway isolates upstreams per exchange; no multiplexing of legacy sessions or unsolicited legacy server requests onto HTTP. |
| [Authorization](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization) | Client accepts a separately obtained upstream bearer token over HTTPS. The package does not implement OAuth discovery, DCR, login, token storage/refresh, or an authorization server. Enforce downstream authentication before PHP method dispatch. |

The tests exercise concrete interoperability paths; they are not certification
of every optional extension or every possible peer.

## Hosting and verification

Use one `Server` per stdio session. Swoole's `HttpServer` validates the modern
headers on every modern request, independently of the last caller. A request
without the modern `_meta` takes the 2025-11-25 path: `initialize` is answered,
and every later request must carry `Mcp-Protocol-Version: 2025-11-25`, since the
host keeps no session. A `Gateway` behind `HttpServer` stays modern-only. When integrating behind a reverse proxy, preserve singleton
MCP headers, reject duplicates before they are collapsed by a SAPI, enforce
body limits before buffering, and disable proxy/PHP output buffering for SSE.
A disconnected PHP handler cannot be forcibly interrupted while executing
synchronous user code; long-running handlers must cooperate. Gateway waits are
bounded by the configured upstream deadline.

The Linux matrix runs `ci/check.sh` separately against 8.5.13 and 8.6.0
headers and CLIs, in both NTS and ZTS mode. These are CLI interoperability tests, not a threaded-SAPI stress test. It builds both the extension and the independent RMCP test
peer on the same libc as the PHP runner. Each 8.5 job additionally loads
Swoole and exercises a live HTTP → stdio gateway, including progress before
the final result. The 8.6 jobs do not claim Swoole coverage.
