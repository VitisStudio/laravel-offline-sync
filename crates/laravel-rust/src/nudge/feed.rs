//! The LISTEN session of `sync:nudge`, the PHP package's `PostgresChangeFeed`.

use std::sync::Arc;
use std::time::Duration;

use futures_util::{StreamExt as _, stream};
use laravel::config::database::{PostgresOptions, Source, SslMode};
use rustls::client::danger::{HandshakeSignatureValid, ServerCertVerified, ServerCertVerifier};
use rustls::pki_types::pem::PemObject as _;
use rustls::pki_types::{CertificateDer, PrivateKeyDer, ServerName, UnixTime};
use rustls::{ClientConfig, DigitallySignedStruct, RootCertStore, SignatureScheme};
use tokio::sync::mpsc;
use tokio_postgres::tls::{MakeTlsConnect, TlsConnect};
use tokio_postgres::{AsyncMessage, Client, Config, NoTls, Socket};
use tokio_postgres_rustls::MakeRustlsConnect;

/// The channel that `sync_log_change` and `sync_user_groups_notify` notify at commit.
pub const CHANNEL: &str = "offline_sync";

/// Names the session in `pg_stat_activity`.
pub const APPLICATION: &str = "offline-sync-nudge";

/// A database session that hears each commit that logs a change or changes a user's groups.
pub(super) struct ChangeFeed {
    client: Client,
    heard: mpsc::UnboundedReceiver<()>,
}

impl ChangeFeed {
    /// Opens a session of its own to the default connection's database and listens.
    pub(super) async fn listen() -> laravel::Result<Self> {
        let connection = laravel::db::default_connection()?;
        let (config, ssl) = config(&connection.configuration().source)?;
        let (client, heard) = if ssl == SslMode::Disable {
            connect(&config, NoTls).await?
        } else {
            connect(&config, MakeRustlsConnect::new(tls(ssl, &connection)?)).await?
        };
        client.batch_execute(&format!("LISTEN {CHANNEL}")).await?;

        Ok(Self { client, heard })
    }

    /// Waits up to `wait` for a commit, then takes every other commit already heard, so one read
    /// of the log covers them all. Fails when the session is lost, which drops what it held.
    pub(super) async fn wait(&mut self, wait: Duration) -> laravel::Result<bool> {
        match tokio::time::timeout(wait, self.heard.recv()).await {
            Ok(Some(())) => {
                while self.heard.try_recv().is_ok() {}

                Ok(true)
            }
            Ok(None) => Err(laravel::Error::msg(
                "The LISTEN session of sync:nudge closed.",
            )),
            Err(_) => {
                // A half-open connection never fails a wait, so a quiet turn proves the session is alive.
                self.client.simple_query("SELECT 1").await?;

                Ok(false)
            }
        }
    }
}

/// Connects, and drives the connection in a task that passes on each notify. The task ends with
/// the connection, which closes the channel.
async fn connect<T>(
    config: &Config,
    tls: T,
) -> laravel::Result<(Client, mpsc::UnboundedReceiver<()>)>
where
    T: MakeTlsConnect<Socket> + Send + 'static,
    T::Stream: Send + 'static,
    T::TlsConnect: Send,
    <T::TlsConnect as TlsConnect<Socket>>::Future: Send,
{
    let (client, mut connection) = config.connect(tls).await?;
    let (heard, receiver) = mpsc::unbounded_channel();

    tokio::spawn(async move {
        let mut messages = stream::poll_fn(move |cx| connection.poll_message(cx));
        while let Some(Ok(message)) = messages.next().await {
            if matches!(message, AsyncMessage::Notification(_)) && heard.send(()).is_err() {
                return;
            }
        }
    });

    Ok((client, receiver))
}

/// The session's settings, from the connection's URL or typed options.
fn config(source: &Source) -> laravel::Result<(Config, SslMode)> {
    let mut config = match source {
        Source::Url(url) => url.parse::<Config>()?,
        Source::Postgres(options) => typed(options),
        #[allow(unreachable_patterns)]
        _ => {
            return Err(laravel::Error::msg(
                "sync:nudge listens on Postgres, and the default connection is another database.",
            ));
        }
    };
    let ssl = match source {
        Source::Postgres(options) => options.ssl_mode,
        _ => match config.get_ssl_mode() {
            tokio_postgres::config::SslMode::Disable => SslMode::Disable,
            tokio_postgres::config::SslMode::Require => SslMode::Require,
            _ => SslMode::Prefer,
        },
    };
    config.application_name(APPLICATION);
    config.connect_timeout(Duration::from_secs(10));

    Ok((config, ssl))
}

fn typed(options: &PostgresOptions) -> Config {
    let mut config = Config::new();
    match &options.socket {
        Some(socket) => config.host_path(socket),
        None => config.host(&options.host),
    };
    config.port(options.port).user(&options.username);
    if let Some(password) = &options.password {
        config.password(password);
    }
    if let Some(database) = &options.database {
        config.dbname(database);
    }
    if let Some(startup) = &options.options {
        config.options(startup);
    }
    config.ssl_mode(match options.ssl_mode {
        SslMode::Disable => tokio_postgres::config::SslMode::Disable,
        SslMode::Prefer => tokio_postgres::config::SslMode::Prefer,
        _ => tokio_postgres::config::SslMode::Require,
    });

    config
}

/// The framework's TLS rules for its own Postgres connections: `prefer` and `require` encrypt
/// without checking the certificate, as libpq does, and `prefer` falls back to plain text when the
/// server has no TLS. `verify-ca` and `verify-full` check the certificate against `ssl_root_cert`,
/// or the web's roots without one, and both check the host name here.
fn tls(ssl: SslMode, connection: &laravel::db::Connection) -> laravel::Result<ClientConfig> {
    let options = match &connection.configuration().source {
        Source::Postgres(options) => Some(options),
        _ => None,
    };
    let builder = ClientConfig::builder_with_provider(Arc::new(provider()))
        .with_safe_default_protocol_versions()?;
    let builder = if matches!(ssl, SslMode::Prefer | SslMode::Require) {
        builder
            .dangerous()
            .with_custom_certificate_verifier(Arc::new(AnyCertificate))
    } else {
        let mut roots = RootCertStore::empty();
        match options.and_then(|options| options.ssl_root_cert.as_deref()) {
            Some(path) => {
                for cert in CertificateDer::pem_file_iter(path)? {
                    roots.add(cert?)?;
                }
            }
            None => roots.extend(webpki_roots::TLS_SERVER_ROOTS.iter().cloned()),
        }
        builder.with_root_certificates(roots)
    };

    match options.map(|options| (&options.ssl_client_cert, &options.ssl_client_key)) {
        Some((Some(cert), Some(key))) => {
            let certs = CertificateDer::pem_file_iter(cert)?.collect::<Result<Vec<_>, _>>()?;
            let key = PrivateKeyDer::from_pem_file(key)?;
            Ok(builder.with_client_auth_cert(certs, key)?)
        }
        _ => Ok(builder.with_no_client_auth()),
    }
}

/// `sslmode=require`: encrypt, and trust whichever certificate the server shows.
#[derive(Debug)]
struct AnyCertificate;

impl ServerCertVerifier for AnyCertificate {
    fn verify_server_cert(
        &self,
        _: &CertificateDer<'_>,
        _: &[CertificateDer<'_>],
        _: &ServerName<'_>,
        _: &[u8],
        _: UnixTime,
    ) -> Result<ServerCertVerified, rustls::Error> {
        Ok(ServerCertVerified::assertion())
    }

    fn verify_tls12_signature(
        &self,
        message: &[u8],
        cert: &CertificateDer<'_>,
        signature: &DigitallySignedStruct,
    ) -> Result<HandshakeSignatureValid, rustls::Error> {
        rustls::crypto::verify_tls12_signature(message, cert, signature, &schemes())
    }

    fn verify_tls13_signature(
        &self,
        message: &[u8],
        cert: &CertificateDer<'_>,
        signature: &DigitallySignedStruct,
    ) -> Result<HandshakeSignatureValid, rustls::Error> {
        rustls::crypto::verify_tls13_signature(message, cert, signature, &schemes())
    }

    fn supported_verify_schemes(&self) -> Vec<SignatureScheme> {
        schemes().supported_schemes()
    }
}

fn schemes() -> rustls::crypto::WebPkiSupportedAlgorithms {
    provider().signature_verification_algorithms
}

/// The framework's own choice for its TLS connections.
fn provider() -> rustls::crypto::CryptoProvider {
    rustls::crypto::aws_lc_rs::default_provider()
}
