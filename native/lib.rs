//! CPU-only wire checks. Validate against the SDK but do not re-serialize:
//! proxies must retain fields introduced by extensions and newer peers.
mod transport;

use ext_php_rs::{flags::ClassFlags, prelude::*};
use rmcp::model::{ClientJsonRpcMessage, ProtocolVersion, ServerJsonRpcMessage};

#[php_class]
#[php(name = "Mcp\\NativeProtocol")]
#[php(flags = ClassFlags::Final)]
pub struct NativeProtocol;

#[php_impl]
impl NativeProtocol {
    pub fn version() -> String {
        ProtocolVersion::LATEST.to_string()
    }

    pub fn validate_client_message(json: &str) -> PhpResult<()> {
        serde_json::from_str::<ClientJsonRpcMessage>(json)
            .map(drop)
            .map_err(|err| err.to_string().into())
    }

    pub fn validate_server_message(json: &str) -> PhpResult<()> {
        serde_json::from_str::<ServerJsonRpcMessage>(json)
            .map(drop)
            .map_err(|err| err.to_string().into())
    }
}

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module
        .class::<NativeProtocol>()
        .class::<transport::NativeTransport>()
}
