//! A per-connection reactor, created after a Swoole worker forks. Only owned
//! strings cross the boundary. One wake byte per queued event makes the same
//! receiver usable from a blocking CLI and a coroutine reactor.
use std::{
    io::{Read, Write},
    os::{fd::AsRawFd, unix::net::UnixStream},
    process::Stdio,
    thread,
    time::Duration,
};

use ext_php_rs::{flags::ClassFlags, prelude::*};
use rmcp::{
    model::ClientJsonRpcMessage,
    transport::{
        Transport,
        streamable_http_client::{
            StreamableHttpClientTransport, StreamableHttpClientTransportConfig,
        },
    },
};
use tokio::{
    io::{AsyncBufReadExt, AsyncReadExt, AsyncWriteExt, BufReader},
    process::Command,
    sync::{mpsc, oneshot},
};

const MAX: usize = 16 * 1024 * 1024;
const CAPACITY: usize = 16;
type Event = Result<String, String>;

enum Endpoint {
    Stdio(Vec<String>),
    Http(String, Option<String>),
}

struct Output {
    events: mpsc::Sender<Event>,
    signal: UnixStream,
}

impl Output {
    async fn publish(&self, event: Event) -> Result<(), String> {
        self.events
            .send(event)
            .await
            .map_err(|_| "channel closed")?;
        (&self.signal).write_all(&[1]).map_err(|e| e.to_string())
    }
}

async fn stdio(
    argv: Vec<String>,
    mut commands: mpsc::Receiver<String>,
    output: &Output,
    stop: oneshot::Receiver<()>,
) -> Result<(), String> {
    let mut child = Command::new(&argv[0])
        .args(&argv[1..])
        .kill_on_drop(true)
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::inherit())
        .spawn()
        .map_err(|e| format!("starting stdio peer: {e}"))?;
    let mut input = child.stdin.take().ok_or("missing child stdin")?;
    let mut reader = BufReader::new(child.stdout.take().ok_or("missing child stdout")?);
    // Independent pumps: writing a large frame must never stop stdout draining.
    let result = tokio::select! {
        _ = stop => Ok(()),
        result = async {
            while let Some(frame) = commands.recv().await {
                input.write_all(frame.as_bytes()).await.map_err(|e| e.to_string())?;
                input.write_all(b"\n").await.map_err(|e| e.to_string())?;
                output.publish(Ok(String::new())).await?;
            }
            Ok(())
        } => result,
        result = async {
            loop {
                let mut line = Vec::new();
                let n = (&mut reader).take(MAX as u64 + 2).read_until(b'\n', &mut line)
                    .await.map_err(|e| e.to_string())?;
                if n == 0 { break Ok(()); }
                if !(2..=MAX + 1).contains(&n) || line.pop() != Some(b'\n') {
                    break Err("oversized or unterminated stdio frame".into());
                }
                output.publish(Ok(String::from_utf8(line).map_err(|e| e.to_string())?)).await?;
            }
        } => result,
    };
    drop(input);
    // A deliberately stopped connection does not leave a subprocess running.
    if child.try_wait().map_err(|e| e.to_string())?.is_none() {
        child.kill().await.map_err(|e| e.to_string())?;
    }
    result
}

async fn http(
    uri: String,
    token: Option<String>,
    mut commands: mpsc::Receiver<String>,
    output: &Output,
) -> Result<(), String> {
    let mut config = StreamableHttpClientTransportConfig::with_uri(uri);
    config.auth_header = token;
    config.reinit_on_expired_session = false;
    let mut transport = StreamableHttpClientTransport::from_config(config);
    loop {
        tokio::select! {
            command = commands.recv() => {
                let Some(frame) = command else { break };
                let message: ClientJsonRpcMessage = serde_json::from_str(&frame).map_err(|e| e.to_string())?;
                transport.send(message).await.map_err(|e| e.to_string())?;
                output.publish(Ok(String::new())).await?;
            },
            message = transport.receive() => {
                let Some(message) = message else { break };
                output.publish(Ok(serde_json::to_string(&message).map_err(|e| e.to_string())?)).await?;
            },
        }
    }
    Ok(())
}

#[php_class]
#[php(name = "Mcp\\NativeTransport")]
#[php(flags = ClassFlags::Final.union(ClassFlags::NotSerializable))]
pub struct NativeTransport {
    commands: mpsc::Sender<String>,
    events: mpsc::Receiver<Event>,
    signal: UnixStream,
    stop: Option<oneshot::Sender<()>>,
    worker: Option<thread::JoinHandle<()>>,
}

impl NativeTransport {
    fn start(endpoint: Endpoint) -> PhpResult<Self> {
        let (signal, wake) = UnixStream::pair().map_err(|e| e.to_string())?;
        let (commands, rx) = mpsc::channel(CAPACITY);
        let (tx, events) = mpsc::channel(CAPACITY);
        let (stop, cancel) = oneshot::channel();
        let runtime = tokio::runtime::Builder::new_current_thread()
            .enable_all()
            .build()
            .map_err(|e| e.to_string())?;
        let worker = thread::Builder::new()
            .name("php-mcp-io".into())
            .spawn(move || {
                runtime.block_on(async move {
                    let output = Output {
                        events: tx,
                        signal: wake,
                    };
                    let result = match endpoint {
                        Endpoint::Stdio(argv) => stdio(argv, rx, &output, cancel).await,
                        Endpoint::Http(uri, token) => tokio::select! {
                            _ = cancel => Ok(()),
                            result = http(uri, token, rx, &output) => result,
                        },
                    };
                    if let Err(error) = result {
                        let _ = output.publish(Err(error)).await;
                    }
                });
            })
            .map_err(|e| e.to_string())?;
        Ok(Self {
            commands,
            events,
            signal,
            stop: Some(stop),
            worker: Some(worker),
        })
    }
}

#[php_impl]
impl NativeTransport {
    pub fn stdio(argv: Vec<String>) -> PhpResult<Self> {
        if argv.first().is_none_or(String::is_empty) {
            return Err("stdio requires an executable".into());
        }
        Self::start(Endpoint::Stdio(argv))
    }

    #[php(sensitive(token))]
    pub fn http(url: String, token: Option<String>) -> PhpResult<Self> {
        if !url.starts_with("https://") && !url.starts_with("http://") {
            return Err("expected an HTTP(S) endpoint".into());
        }
        if token.is_some() && !url.starts_with("https://") {
            return Err("bearer credentials require HTTPS".into());
        }
        Self::start(Endpoint::Http(url, token))
    }

    pub fn send(&self, json: String) -> PhpResult<()> {
        if json.len() > MAX || json.contains('\n') {
            return Err("expected a single MCP frame of at most 16 MiB".into());
        }
        self.commands
            .try_send(json)
            .map_err(|e| e.to_string().into())
    }

    pub fn descriptor(&self) -> i64 {
        self.signal.as_raw_fd().into()
    }

    pub fn receive(&mut self, timeout_ms: i64) -> PhpResult<Option<String>> {
        if timeout_ms < 0 {
            return Err("negative read timeout".into());
        }
        self.signal
            .set_nonblocking(timeout_ms == 0)
            .map_err(|e| e.to_string())?;
        if timeout_ms > 0 {
            self.signal
                .set_read_timeout(Some(Duration::from_millis(timeout_ms as u64)))
                .map_err(|e| e.to_string())?;
        }
        let mut wake = [0];
        match self.signal.read(&mut wake) {
            Ok(0) => Ok(None),
            Ok(_) => self
                .events
                .try_recv()
                .map_err(|e| e.to_string())?
                .map(Some)
                .map_err(Into::into),
            Err(e)
                if matches!(
                    e.kind(),
                    std::io::ErrorKind::WouldBlock | std::io::ErrorKind::TimedOut
                ) =>
            {
                Err("MCP read timed out".into())
            }
            Err(e) => Err(e.to_string().into()),
        }
    }

    pub fn close(&mut self) {
        self.events.close();
        self.stop.take();
        if let Some(worker) = self.worker.take() {
            let _ = worker.join();
        }
    }
}

impl Drop for NativeTransport {
    fn drop(&mut self) {
        self.close();
    }
}
