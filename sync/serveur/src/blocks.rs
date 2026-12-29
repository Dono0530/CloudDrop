use super::*;
use axum::body::Bytes;
use chacha20poly1305::{
    aead::{Aead, AeadCore, OsRng, Payload},
    XNonce,
};
use commun::{valid_hash, MAX_BLOCKS};
use sqlx::{MySql, MySqlConnection, QueryBuilder};
use std::collections::HashMap;

pub async fn lengths(
    conn: &mut MySqlConnection,
    group: i64,
    hashes: &[String],
    lock: bool,
) -> Result<HashMap<String, i32>> {
    let mut found = HashMap::new();
    for batch in hashes.chunks(512) {
        let mut sql =
            QueryBuilder::<MySql>::new("SELECT CONVERT(hash USING utf8mb4) COLLATE utf8mb4_general_ci,size_bytes FROM sync_blocks WHERE group_id=");
        sql.push_bind(group).push(" AND hash IN (");
        let mut list = sql.separated(",");
        for h in batch {
            list.push_bind(h);
        }
        sql.push(")");
        if lock {
            sql.push(" FOR UPDATE");
        }
        found.extend(
            sql.build_query_as::<(String, i32)>()
                .fetch_all(&mut *conn)
                .await?,
        );
    }
    Ok(found)
}

pub async fn missing(
    State(app): State<App>,
    Extension(d): Extension<Device>,
    Path(g): Path<i64>,
    Json(mut hashes): Json<Vec<String>>,
) -> Result<Json<Vec<String>>> {
    if hashes.len() > MAX_BLOCKS || !hashes.iter().all(|h| valid_hash(h)) {
        return Err(INVALID);
    }
    let mut db = app.db.acquire().await?;
    member(&mut db, d, g, false).await?;
    hashes.sort_unstable();
    hashes.dedup();
    let found = lengths(&mut db, g, &hashes, false).await?;
    hashes.retain(|h| !found.contains_key(h));
    Ok(Json(hashes))
}

pub async fn upload(
    State(app): State<App>,
    Extension(d): Extension<Device>,
    Path((g, hash)): Path<(i64, String)>,
    body: Bytes,
) -> Result<StatusCode> {
    if !valid_hash(&hash) {
        return Err(INVALID);
    }
    member(&mut *app.db.acquire().await?, d, g, true).await?;
    let owner: i32 = sqlx::query_scalar("SELECT user_id FROM sync_groups WHERE id=?")
        .bind(g)
        .fetch_one(&app.db)
        .await?;
    let cipher = app.cipher.clone();
    let aad = format!("{g}/{hash}");
    let expected = hash.clone();
    let (size, encrypted) = tokio::task::spawn_blocking(move || {
        let raw = commun::decompress(&body, &expected).map_err(|_| INVALID)?;
        // Canonical frame prevents a client storing unbounded padding against a small logical quota.
        let compressed = commun::compress(&raw).map_err(|_| INTERNAL)?;
        let nonce = XChaCha20Poly1305::generate_nonce(&mut OsRng);
        let mut encrypted = nonce.to_vec();
        encrypted.extend(
            cipher
                .encrypt(
                    &nonce,
                    Payload {
                        msg: &compressed,
                        aad: aad.as_bytes(),
                    },
                )
                .map_err(|_| INTERNAL)?,
        );
        Ok::<_, Error>((raw.len() as i32, encrypted))
    })
    .await
    .map_err(|_| INTERNAL)??;
    let mut tx = app.db.begin().await?;
    // Serialize the per-account staging budget across groups.
    sqlx::query("SELECT id FROM sync_groups WHERE user_id=? ORDER BY id LIMIT 1 FOR UPDATE")
        .bind(owner)
        .fetch_one(&mut *tx)
        .await?;
    member(&mut tx, d, g, true).await?;
    if sqlx::query_scalar::<_, i32>(
        "SELECT size_bytes FROM sync_blocks WHERE group_id=? AND hash=?",
    )
    .bind(g)
    .bind(&hash)
    .fetch_optional(&mut *tx)
    .await?
    .is_none()
    {
        let used: i64 = sqlx::query_scalar(
            "SELECT CAST(COALESCE(SUM(GREATEST(b.size_bytes,4096)),0) AS SIGNED)
            FROM sync_groups g JOIN sync_blocks b ON b.group_id=g.id WHERE g.user_id=?",
        )
        .bind(owner)
        .fetch_one(&mut *tx)
        .await?;
        if used.saturating_add(i64::from(size.max(4096))) > app.quota {
            return Err(Error(StatusCode::INSUFFICIENT_STORAGE));
        }
        sqlx::query("INSERT INTO sync_blocks(group_id,hash,size_bytes,ciphertext) VALUES(?,?,?,?)")
            .bind(g)
            .bind(hash)
            .bind(size)
            .bind(encrypted)
            .execute(&mut *tx)
            .await?;
    }
    tx.commit().await?;
    Ok(StatusCode::NO_CONTENT)
}

pub async fn download(
    State(app): State<App>,
    Extension(d): Extension<Device>,
    Path((g, hash)): Path<(i64, String)>,
) -> Result<([(&'static str, &'static str); 1], Vec<u8>)> {
    if !valid_hash(&hash) {
        return Err(INVALID);
    }
    let mut db = app.db.acquire().await?;
    member(&mut db, d, g, false).await?;
    let encrypted: Vec<u8> =
        sqlx::query_scalar("SELECT ciphertext FROM sync_blocks WHERE group_id=? AND hash=?")
            .bind(g)
            .bind(&hash)
            .fetch_optional(&mut *db)
            .await?
            .ok_or(Error(StatusCode::NOT_FOUND))?;
    drop(db);
    if encrypted.len() < 40 {
        return Err(INTERNAL);
    }
    let raw = tokio::task::spawn_blocking(move || {
        let (nonce, body) = encrypted.split_at(24);
        app.cipher
            .decrypt(
                XNonce::from_slice(nonce),
                Payload {
                    msg: body,
                    aad: format!("{g}/{hash}").as_bytes(),
                },
            )
            .map_err(|_| INTERNAL)
    })
    .await
    .map_err(|_| INTERNAL)??;
    Ok(([("content-type", "application/zstd")], raw))
}

pub async fn collect(db: MySqlPool) {
    loop {
        // Lock the group exactly as commit does. Never remove a block referenced by a current entry.
        if let Err(e) = sweep(&db).await {
            eprintln!("sync cleanup: {e}");
        }
        tokio::time::sleep(Duration::from_secs(3600)).await;
    }
}

async fn sweep(db: &MySqlPool) -> sqlx::Result<()> {
    let groups = sqlx::query_scalar::<_, i64>("SELECT id FROM sync_groups")
        .fetch_all(db)
        .await?;
    for g in groups {
        loop {
            let mut tx = db.begin().await?;
            sqlx::query("SELECT id FROM sync_groups WHERE id=? FOR UPDATE")
                .bind(g)
                .fetch_optional(&mut *tx)
                .await?;
            let n=sqlx::query("DELETE FROM sync_blocks WHERE group_id=? AND touched_at<CURRENT_TIMESTAMP-INTERVAL 24 HOUR
                AND NOT EXISTS(SELECT 1 FROM sync_refs r WHERE r.group_id=sync_blocks.group_id AND r.hash=sync_blocks.hash)
                LIMIT 32").bind(g).execute(&mut *tx).await?.rows_affected();
            tx.commit().await?;
            if n < 32 {
                break;
            }
        }
    }
    Ok(())
}
