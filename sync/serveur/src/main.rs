mod blocks;
mod queue;

use anyhow::{ensure, Context};
use axum::{
    extract::{DefaultBodyLimit, Path, Request, State},
    http::{header, HeaderMap, StatusCode},
    middleware::{self, Next},
    response::{IntoResponse, Response},
    routing::{get, post, put},
    Extension, Json, Router,
};
use chacha20poly1305::{KeyInit, XChaCha20Poly1305};
use commun::{Group, Status, PREFIX, WIRE_LIMIT};
use sha2::{Digest, Sha256};
use sqlx::{mysql::MySqlPoolOptions, MySqlPool};
use std::{env, sync::Arc, time::Duration};
use tokio::sync::Semaphore;

#[derive(Clone)]
struct App {
    db: MySqlPool,
    cipher: Arc<XChaCha20Poly1305>,
    changes: tokio::sync::broadcast::Sender<i64>,
    quota: i64,
    require_email: bool,
    permits: Arc<Semaphore>,
}

#[derive(Clone, Copy)]
struct Device {
    id: i64,
    user: i32,
}

struct Error(StatusCode);
type Result<T> = std::result::Result<T, Error>;
const INVALID: Error = Error(StatusCode::UNPROCESSABLE_ENTITY);
const DENIED: Error = Error(StatusCode::FORBIDDEN);
const INTERNAL: Error = Error(StatusCode::INTERNAL_SERVER_ERROR);

impl IntoResponse for Error {
    fn into_response(self) -> Response {
        self.0.into_response()
    }
}

impl From<sqlx::Error> for Error {
    fn from(e: sqlx::Error) -> Self {
        eprintln!("sync database: {e}");
        INTERNAL
    }
}

async fn authenticate(app: &App, headers: &HeaderMap) -> Result<Device> {
    let unauth = || Error(StatusCode::UNAUTHORIZED);
    let token = headers
        .get(header::AUTHORIZATION)
        .and_then(|v| v.to_str().ok())
        .and_then(|v| v.strip_prefix("Bearer "))
        .ok_or_else(unauth)?;
    if !token.strip_prefix("cds_").is_some_and(commun::valid_hash) {
        return Err(unauth());
    }
    let identity: Option<(i64, i32)> = sqlx::query_as(
        "SELECT d.id,d.user_id FROM sync_devices d JOIN users u ON u.id=d.user_id
         WHERE d.token_hash=? AND d.session_version=u.session_version
         AND (u.is_banned=0 OR u.banned_until<=UTC_TIMESTAMP())
         AND (?=0 OR (u.email IS NOT NULL AND u.email_verified_at IS NOT NULL)
             OR EXISTS (SELECT 1 FROM oauth_accounts a WHERE a.user_id=u.id AND a.provider='google'
                AND a.email_verified=1 AND a.email<>''))",
    )
    .bind(hex::encode(Sha256::digest(token.as_bytes())))
    .bind(app.require_email)
    .fetch_optional(&app.db)
    .await?;
    let (id, user) = identity.ok_or_else(unauth)?;
    let blocked: Option<String> = sqlx::query_scalar(
        "SELECT setting_key FROM site_settings
        WHERE setting_key IN ('maintenance_mode','uploads_disabled','downloads_disabled')
        AND setting_value='1' LIMIT 1",
    )
    .fetch_optional(&app.db)
    .await?;
    if blocked.is_some() {
        return Err(Error(StatusCode::SERVICE_UNAVAILABLE));
    }
    Ok(Device { id, user })
}

// Subscribe first, then check the durable queues to close the reconnect race.
async fn changes(
    State(app): State<App>,
    Extension(d): Extension<Device>,
    axum::extract::Query(query): axum::extract::Query<std::collections::HashMap<String, String>>,
) -> Result<StatusCode> {
    let mut rx = app.changes.subscribe();
    let groups = query
        .get("ids")
        .ok_or(INVALID)?
        .split(',')
        .map(str::parse::<i64>)
        .collect::<std::result::Result<std::collections::HashSet<_>, _>>()
        .map_err(|_| INVALID)?;
    if groups.len() > 512 {
        return Err(INVALID);
    }
    let check = async {
        loop {
            let ids=sqlx::query_scalar::<_,i64>("SELECT DISTINCT group_id FROM pending_sync WHERE device_id=? UNION SELECT DISTINCT group_id FROM pending_guest WHERE device_id=?")
                .bind(d.id).bind(d.id).fetch_all(&app.db).await?;
            if ids.iter().any(|id| groups.contains(id)) {
                return Ok::<_, Error>(());
            }
            loop {
                match rx.recv().await {
                    Ok(id) if !groups.contains(&id) => continue,
                    _ => break,
                }
            }
        }
    };
    if let Ok(result) = tokio::time::timeout(Duration::from_secs(22), check).await {
        result?;
    }
    Ok(StatusCode::NO_CONTENT)
}

async fn guard(State(app): State<App>, mut req: Request, next: Next) -> Result<Response> {
    let _permit = app
        .permits
        .try_acquire()
        .map_err(|_| Error(StatusCode::TOO_MANY_REQUESTS))?;
    let device = authenticate(&app, req.headers()).await?;
    // Waiting clients must never exhaust the transfer slots.
    if req.uri().path().ends_with("/groups/changes") {
        drop(_permit);
    }
    req.extensions_mut().insert(device);
    let mut res = next.run(req).await;
    res.headers_mut()
        .insert(header::CACHE_CONTROL, "private, no-store".parse().unwrap());
    Ok(res)
}

async fn member(
    db: &mut sqlx::MySqlConnection,
    d: Device,
    g: i64,
    lock: bool,
) -> Result<Option<String>> {
    let query = if lock {
        "SELECT user_id,file_name FROM sync_groups WHERE id=? FOR UPDATE"
    } else {
        "SELECT user_id,file_name FROM sync_groups WHERE id=?"
    };
    let (owner, file): (i32, Option<String>) = sqlx::query_as(query)
        .bind(g)
        .fetch_optional(&mut *db)
        .await?
        .ok_or(DENIED)?;
    if owner == d.user {
        sqlx::query("SELECT 1 FROM sync_members WHERE group_id=? AND device_id=?")
            .bind(g)
            .bind(d.id)
            .fetch_optional(db)
            .await?
            .ok_or(DENIED)?;
    } else {
        let permission: String = sqlx::query_scalar(
            "SELECT i.permission FROM sync_guests m JOIN sync_invitations i USING(group_id,user_id)
            WHERE m.group_id=? AND m.user_id=? AND m.device_id=? AND i.status='accepted'",
        )
        .bind(g)
        .bind(d.user)
        .bind(d.id)
        .fetch_optional(db)
        .await?
        .ok_or(DENIED)?;
        if lock && permission != "write" {
            return Err(DENIED);
        }
    }
    Ok(file)
}

async fn groups(
    State(app): State<App>,
    Extension(d): Extension<Device>,
) -> Result<Json<Vec<Group>>> {
    sqlx::query(
        "UPDATE sync_devices SET last_seen=UTC_TIMESTAMP() WHERE id=?
        AND (last_seen IS NULL OR last_seen<UTC_TIMESTAMP()-INTERVAL 30 SECOND)",
    )
    .bind(d.id)
    .execute(&app.db)
    .await?;
    let rows: Vec<(i64, String, Option<String>,i32)> = sqlx::query_as(
        "SELECT g.id,g.name,g.file_name,0 FROM sync_groups g JOIN sync_members m ON m.group_id=g.id
         WHERE m.device_id=? AND g.user_id=?
         UNION ALL SELECT g.id,g.name,g.file_name,IF(i.permission='read',1,0) FROM sync_groups g
         JOIN sync_guests m ON m.group_id=g.id JOIN sync_invitations i ON i.group_id=g.id AND i.user_id=m.user_id
         WHERE m.device_id=? AND i.status='accepted' ORDER BY id",
    )
    .bind(d.id)
    .bind(d.user).bind(d.id)
    .fetch_all(&app.db)
    .await?;
    Ok(Json(
        rows.into_iter()
            .map(|(id, name, file_name, ro)| Group {
                read_only: ro != 0,
                id,
                name,
                file_name,
            })
            .collect(),
    ))
}

async fn status(
    State(app): State<App>,
    Extension(d): Extension<Device>,
    Path(g): Path<i64>,
    Json(status): Json<Status>,
) -> Result<StatusCode> {
    let mut db = app.db.acquire().await?;
    member(&mut db, d, g, false).await?;
    sqlx::query(
        "UPDATE sync_members SET last_error=?,last_sync=IF(?,UTC_TIMESTAMP(),last_sync)
        WHERE group_id=? AND device_id=?",
    )
    .bind((!status.ok).then_some("Échec du cycle local"))
    .bind(status.ok)
    .bind(g)
    .bind(d.id)
    .execute(&mut *db)
    .await?;
    sqlx::query(
        "UPDATE sync_guests SET last_error=?,last_sync=IF(?,UTC_TIMESTAMP(),last_sync)
        WHERE group_id=? AND device_id=?",
    )
    .bind((!status.ok).then_some("Échec du cycle local"))
    .bind(status.ok)
    .bind(g)
    .bind(d.id)
    .execute(&mut *db)
    .await?;
    Ok(StatusCode::NO_CONTENT)
}

#[tokio::main]
async fn main() -> anyhow::Result<()> {
    let key = tokio::fs::read_to_string(env::var("SYNC_KEY_FILE")?).await?;
    let bytes = hex::decode(key.trim()).context("expected hex key")?;
    ensure!(bytes.len() == 32, "expected a 32-byte key");
    let quota = env::var("SYNC_QUOTA_BYTES")
        .unwrap_or("10737418240".into())
        .parse()?;
    ensure!(quota > 0, "positive quota required");
    let addr: std::net::SocketAddr = env::var("SYNC_LISTEN")
        .unwrap_or("127.0.0.1:8787".into())
        .parse()?;
    ensure!(addr.ip().is_loopback(), "service must listen on loopback");
    let db = MySqlPoolOptions::new()
        .max_connections(12)
        .acquire_timeout(Duration::from_secs(8))
        .connect(&env::var("DATABASE_URL")?)
        .await?;
    sqlx::query("SELECT revision FROM pending_sync LIMIT 0")
        .execute(&db)
        .await?;
    let app = App {
        db: db.clone(),
        cipher: Arc::new(XChaCha20Poly1305::new_from_slice(&bytes).unwrap()),
        changes: tokio::sync::broadcast::channel(256).0,
        quota,
        require_email: env::var("SYNC_REQUIRE_EMAIL").as_deref() != Ok("0"),
        permits: Arc::new(Semaphore::new(8)),
    };
    let api = Router::new()
        .route("/groups", get(groups))
        .route("/groups/changes", get(changes))
        .route("/groups/{g}/status", post(status))
        .route("/groups/{g}/missing", post(blocks::missing))
        .route(
            "/groups/{g}/blocks/{hash}",
            put(blocks::upload).get(blocks::download),
        )
        .route("/groups/{g}/commit", post(queue::commit))
        .route("/groups/{g}/pending", get(queue::pending))
        .route("/groups/{g}/ack", post(queue::ack))
        .layer(DefaultBodyLimit::max(WIRE_LIMIT))
        .layer(middleware::from_fn_with_state(app.clone(), guard))
        .with_state(app);
    let listener = tokio::net::TcpListener::bind(addr).await?;
    tokio::spawn(blocks::collect(db));
    println!("CloudDrop Sync {addr}{PREFIX}");
    axum::serve(listener, Router::new().nest(PREFIX, api)).await?;
    Ok(())
}
