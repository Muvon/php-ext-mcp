//! Independent peer: uses rmcp's real Service implementations, not PHP code.
use rmcp::{
    ClientLifecycleMode, ClientServiceExt, RoleServer, ServerHandler, ServiceExt,
    model::*,
    service::RequestContext,
    transport::{StreamableHttpClientTransport, TokioChildProcess, stdio},
};
use serde_json::json;

struct Peer;

impl ServerHandler for Peer {
    fn get_info(&self) -> ServerConfig {
        ServerConfig::new(ServerCapabilities::builder().enable_tools().build())
    }

    async fn list_tools(
        &self,
        _: Option<PaginatedRequestParams>,
        _: RequestContext<RoleServer>,
    ) -> Result<ListToolsResult, ErrorData> {
        Ok(ListToolsResult::with_all_items(vec![Tool::new(
            "echo",
            "Echo arguments",
            json!({"type":"object"}).as_object().unwrap().clone(),
        )]))
    }

    async fn call_tool(
        &self,
        params: CallToolRequestParams,
        ctx: RequestContext<RoleServer>,
    ) -> Result<CallToolResponse, ErrorData> {
        if params.name != "echo" {
            return Err(ErrorData::invalid_params("unknown tool", None));
        }
        if let Some(token) = ctx.meta.get_progress_token() {
            ctx.peer
                .notify_progress(ProgressNotificationParam::new(token, 1.0))
                .await
                .unwrap();
        }
        Ok(CallToolResult::structured(json!(params.arguments)).into())
    }
}

#[tokio::main(flavor = "current_thread")]
async fn main() -> Result<(), Box<dyn std::error::Error>> {
    let mut args = std::env::args().skip(1);
    let mode = args.next().unwrap();
    if mode == "server" {
        Peer.serve(stdio()).await?.waiting().await?;
        return Ok(());
    }
    let lifecycle = ClientLifecycleMode::Discover {
        preferred_versions: vec![ProtocolVersion::LATEST],
    };
    let service = match mode.as_str() {
        "http" => {
            ().serve_with_lifecycle(
                StreamableHttpClientTransport::from_uri(args.next().unwrap()),
                lifecycle,
            )
            .await?
        }
        "client" => {
            let mut cmd = tokio::process::Command::new(args.next().unwrap());
            cmd.args(args);
            ().serve_with_lifecycle(TokioChildProcess::new(cmd)?, lifecycle)
                .await?
        }
        _ => panic!("expected server, client or http"),
    };
    let tools = service.list_tools(None).await?;
    assert!(tools.tools.iter().any(|t| t.name == "echo"));
    let response = service
        .call_tool(
            CallToolRequestParams::new("echo")
                .with_arguments(json!({"value":42}).as_object().unwrap().clone()),
        )
        .await?;
    assert_eq!(response.structured_content, Some(json!({"value":42})));
    service.cancel().await?;
    Ok(())
}
