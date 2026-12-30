use super::*;
use commun::{Ack, Commit, Entry};
use sqlx::{MySql, QueryBuilder};

type Stored = (i64, String, i64, String);

fn decode((id, path, revision, json): Stored) -> Result<Entry> {
    let manifest = serde_json::from_str(&json).map_err(|_| INTERNAL)?;
    Ok(Entry {
        id,
        path,
        revision,
        manifest,
    })
}

pub async fn commit(
    State(app): State<App>,
    Extension(d): Extension<Device>,
    Path(g): Path<i64>,
    Json(change): Json<Commit>,
) -> Result<(StatusCode, Json<Entry>)> {
    let Commit {
        path,
        base,
        manifest,
    } = change;
    if !commun::valid_path(&path) || base < 0 || manifest.validate().is_err() {
        return Err(INVALID);
    }
    let mut tx = app.db.begin().await?;
    if member(&mut tx, d, g, true)
        .await?
        .is_some_and(|name| name != path)
    {
        return Err(DENIED);
    }
    let key = commun::hash(path.to_lowercase().as_bytes());
    let current=sqlx::query_as::<_,Stored>(
        "SELECT id,relative_path,revision,manifest FROM sync_entries WHERE group_id=? AND path_hash=? FOR UPDATE")
        .bind(g).bind(&key).fetch_optional(&mut *tx).await?.map(decode).transpose()?;
    if let Some(old) = &current {
        if old.path != path {
            return Err(INVALID);
        }
        if old.manifest == manifest {
            // The previous response may have been lost. Only this device's own pending task is redundant.
            sqlx::query("DELETE FROM pending_sync WHERE device_id=? AND entry_id=? AND group_id=? AND revision=?")
                .bind(d.id).bind(old.id).bind(g).bind(old.revision).execute(&mut *tx).await?;
            sqlx::query("DELETE FROM pending_guest WHERE device_id=? AND entry_id=? AND group_id=? AND revision=?")
                .bind(d.id).bind(old.id).bind(g).bind(old.revision).execute(&mut *tx).await?;
            tx.commit().await?;
            return Ok((StatusCode::OK, Json(old.clone())));
        }
        if old.revision != base {
            return Ok((StatusCode::CONFLICT, Json(old.clone())));
        }
    } else if base != 0 || manifest.deleted {
        return Err(INVALID);
    }

    let lengths = blocks::lengths(&mut tx, g, &manifest.blocks, true).await?;
    for (i, h) in manifest.blocks.iter().enumerate() {
        if lengths.get(h).copied() != Some(manifest.block_len(i) as i32) {
            return Err(INVALID);
        }
    }
    let json = serde_json::to_string(&manifest).map_err(|_| INTERNAL)?;
    let revision = base + 1;
    let id = if let Some(old) = current {
        sqlx::query("UPDATE sync_entries SET revision=?,fingerprint=?,manifest=?,size_bytes=?,deleted=? WHERE id=?")
            .bind(revision).bind(manifest.fingerprint()).bind(json).bind(manifest.size as i64)
            .bind(manifest.deleted).bind(old.id).execute(&mut *tx).await?;
        sqlx::query("DELETE FROM sync_refs WHERE group_id=? AND entry_id=?")
            .bind(g)
            .bind(old.id)
            .execute(&mut *tx)
            .await?;
        old.id
    } else {
        sqlx::query("INSERT INTO sync_entries(group_id,path_hash,relative_path,revision,fingerprint,manifest,size_bytes,deleted)
            VALUES(?,?,?,?,?,?,?,?)").bind(g).bind(key).bind(&path).bind(revision).bind(manifest.fingerprint())
            .bind(json).bind(manifest.size as i64).bind(manifest.deleted).execute(&mut *tx).await?.last_insert_id() as i64
    };
    let hashes: Vec<_> = lengths.keys().collect();
    for batch in hashes.chunks(512) {
        let mut query =
            QueryBuilder::<MySql>::new("INSERT INTO sync_refs(group_id,entry_id,hash) ");
        query.push_values(batch, |mut b, h| {
            b.push_bind(g).push_bind(id).push_bind(*h);
        });
        query.build().execute(&mut *tx).await?;
    }
    sqlx::query("DELETE FROM pending_sync WHERE group_id=? AND entry_id=?")
        .bind(g)
        .bind(id)
        .execute(&mut *tx)
        .await?;
    sqlx::query(
        "INSERT INTO pending_sync(group_id,device_id,entry_id,revision)
        SELECT group_id,device_id,?,? FROM sync_members WHERE group_id=? AND device_id<>?",
    )
    .bind(id)
    .bind(revision)
    .bind(g)
    .bind(d.id)
    .execute(&mut *tx)
    .await?;
    sqlx::query("DELETE FROM pending_guest WHERE group_id=? AND entry_id=?")
        .bind(g)
        .bind(id)
        .execute(&mut *tx)
        .await?;
    sqlx::query(
        "INSERT INTO pending_guest(group_id,device_id,entry_id,revision)
        SELECT group_id,device_id,?,? FROM sync_guests WHERE group_id=? AND device_id<>?",
    )
    .bind(id)
    .bind(revision)
    .bind(g)
    .bind(d.id)
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;
    let _ = app.changes.send(g);
    Ok((
        StatusCode::OK,
        Json(Entry {
            id,
            path,
            revision,
            manifest,
        }),
    ))
}

pub async fn pending(
    State(app): State<App>,
    Extension(d): Extension<Device>,
    Path(g): Path<i64>,
) -> Result<Json<Vec<Entry>>> {
    let mut db = app.db.acquire().await?;
    member(&mut db, d, g, false).await?;
    let rows = sqlx::query_as::<_, Stored>(
        "SELECT e.id,e.relative_path,e.revision,e.manifest
        FROM (SELECT * FROM pending_sync WHERE group_id=? AND device_id=?
        UNION ALL SELECT * FROM pending_guest WHERE group_id=? AND device_id=?) p JOIN sync_entries e ON e.id=p.entry_id AND e.group_id=p.group_id
        ORDER BY p.queued_at,p.entry_id LIMIT 8",
    )
    .bind(g)
    .bind(d.id).bind(g).bind(d.id)
    .fetch_all(&mut *db)
    .await?;
    Ok(Json(rows.into_iter().map(decode).collect::<Result<_>>()?))
}

pub async fn ack(
    State(app): State<App>,
    Extension(d): Extension<Device>,
    Path(g): Path<i64>,
    Json(ack): Json<Ack>,
) -> Result<StatusCode> {
    let mut db = app.db.acquire().await?;
    member(&mut db, d, g, false).await?;
    sqlx::query(
        "DELETE FROM pending_sync WHERE group_id=? AND device_id=? AND entry_id=? AND revision=?",
    )
    .bind(g)
    .bind(d.id)
    .bind(ack.id)
    .bind(ack.revision)
    .execute(&mut *db)
    .await?;
    sqlx::query(
        "DELETE FROM pending_guest WHERE group_id=? AND device_id=? AND entry_id=? AND revision=?",
    )
    .bind(g)
    .bind(d.id)
    .bind(ack.id)
    .bind(ack.revision)
    .execute(&mut *db)
    .await?;
    Ok(StatusCode::NO_CONTENT)
}
