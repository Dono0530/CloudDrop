//! Durable baseline for one local mapping. A deletion keeps its revision so
//! that a new file at the same path can be published against the right base.
use anyhow::{ensure, Context, Result};
use commun::Manifest;
use rusqlite::{params, Connection, OptionalExtension, TransactionBehavior};
use std::{path::PathBuf, sync::Arc, time::Duration};
use tokio::{sync::Mutex, task::spawn_blocking};

#[derive(Clone)]
pub struct State(Arc<Mutex<Connection>>);

#[derive(Clone, Debug)]
pub struct Record {
    pub revision: i64,
    pub manifest: Manifest,
    pub stamp: Option<String>,
}

impl State {
    pub async fn open(path: PathBuf, identity: String) -> Result<Self> {
        spawn_blocking(move || {
            ensure!(!identity.is_empty(), "missing sync mapping identity");
            if let Some(parent) = path.parent() {
                std::fs::create_dir_all(parent)?;
            }
            let mut db = Connection::open(&path)
                .with_context(|| format!("opening sync state {}", path.display()))?;
            db.busy_timeout(Duration::from_secs(5))?;
            let mode: String = db.query_row("PRAGMA journal_mode=WAL", [], |row| row.get(0))?;
            ensure!(mode == "wal", "sync state requires SQLite WAL");
            db.pragma_update(None, "synchronous", "FULL")?;
            // Serialize the first binding even if two processes race to open.
            let tx = db.transaction_with_behavior(TransactionBehavior::Immediate)?;
            tx.execute_batch(
                "CREATE TABLE IF NOT EXISTS mapping (
                    singleton INTEGER PRIMARY KEY CHECK(singleton = 1),
                    identity TEXT NOT NULL
                 );
                 CREATE TABLE IF NOT EXISTS files (
                    path TEXT PRIMARY KEY,
                    revision INTEGER NOT NULL,
                    manifest TEXT NOT NULL,
                    stamp TEXT,
                    deleted INTEGER NOT NULL
                 ) WITHOUT ROWID;
                 CREATE INDEX IF NOT EXISTS live_paths ON files(path) WHERE deleted = 0;",
            )?;
            tx.execute(
                "INSERT INTO mapping VALUES (1, ?1) ON CONFLICT(singleton) DO NOTHING",
                [&identity],
            )?;
            let bound: String =
                tx.query_row("SELECT identity FROM mapping WHERE singleton=1", [], |r| {
                    r.get(0)
                })?;
            ensure!(identity == bound, "state belongs to another sync mapping");
            tx.commit()?;
            Ok(Self(Arc::new(Mutex::new(db))))
        })
        .await?
    }

    // Queue asynchronously before reserving a blocking thread. Clones share a
    // single connection and its prepared statement cache.
    async fn run<T: Send + 'static>(
        &self,
        work: impl FnOnce(&Connection) -> Result<T> + Send + 'static,
    ) -> Result<T> {
        let db = self.0.clone().lock_owned().await;
        spawn_blocking(move || work(&db)).await?
    }

    pub async fn get(&self, path: &str) -> Result<Option<Record>> {
        let path = path.to_owned();
        self.run(move |db| {
            let mut stmt =
                db.prepare_cached("SELECT revision, manifest, stamp FROM files WHERE path=?1")?;
            let row = stmt
                .query_row([path], |row| {
                    Ok((row.get(0)?, row.get::<_, String>(1)?, row.get(2)?))
                })
                .optional()?;
            let Some((revision, json, stamp)) = row else {
                return Ok(None);
            };
            let manifest: Manifest = serde_json::from_str(&json)?;
            manifest.validate()?;
            Ok(Some(Record {
                revision,
                manifest,
                stamp,
            }))
        })
        .await
    }

    pub async fn set(&self, path: &str, record: Record) -> Result<()> {
        let path = path.to_owned();
        self.run(move |db| {
            record.manifest.validate()?;
            let mut stmt = db.prepare_cached(
                "INSERT INTO files(path, revision, manifest, stamp, deleted)
                 VALUES (?1, ?2, ?3, ?4, ?5)
                 ON CONFLICT(path) DO UPDATE SET
                    revision=excluded.revision, manifest=excluded.manifest,
                    stamp=excluded.stamp, deleted=excluded.deleted
                 WHERE excluded.revision >= files.revision",
            )?;
            let written = stmt.execute(params![
                path,
                record.revision,
                serde_json::to_string(&record.manifest)?,
                record.stamp,
                record.manifest.deleted
            ])?;
            ensure!(written == 1, "stale sync revision");
            Ok(())
        })
        .await
    }

    pub async fn paths(&self) -> Result<Vec<String>> {
        self.run(|db| {
            let mut stmt =
                db.prepare_cached("SELECT path FROM files WHERE deleted=0 ORDER BY path")?;
            let paths = stmt.query_map([], |row| row.get(0))?;
            Ok(paths.collect::<rusqlite::Result<Vec<String>>>()?)
        })
        .await
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn example(revision: i64) -> Record {
        Record {
            revision,
            manifest: Manifest {
                size: 3,
                deleted: false,
                blocks: vec![commun::hash(b"abc")],
            },
            stamp: Some("3:1234".into()),
        }
    }

    #[tokio::test]
    async fn persists_and_refuses_rebinding() -> Result<()> {
        let dir = tempfile::tempdir()?;
        let path = dir.path().join("group/state.db");
        let state = State::open(path.clone(), "a".into()).await?;
        let file = "Paris/l'été.dat";
        assert!(state.get(file).await?.is_none());
        state.set(file, example(5)).await?;
        drop(state);
        assert!(State::open(path.clone(), "b".into()).await.is_err());
        let state = State::open(path, "a".into()).await?;
        let record = state.get(file).await?.unwrap();
        assert_eq!(record.revision, 5);
        assert_eq!(record.stamp, example(5).stamp);
        assert_eq!(record.manifest, example(5).manifest);
        Ok(())
    }

    #[tokio::test]
    async fn remembers_deletions_and_lists_only_live_files() -> Result<()> {
        let dir = tempfile::tempdir()?;
        let state = State::open(dir.path().join("state.db"), "x".into()).await?;
        let other = state.clone();
        tokio::try_join!(state.set("a", example(1)), other.set("b", example(1)))?;
        assert_eq!(state.paths().await?, ["a", "b"]);
        state
            .set(
                "a",
                Record {
                    revision: 2,
                    stamp: None,
                    manifest: Manifest::tombstone(),
                },
            )
            .await?;
        assert!(other.set("a", example(1)).await.is_err());
        assert_eq!(other.paths().await?, ["b"]);
        let deletion = other.get("a").await?.unwrap();
        assert!(deletion.manifest.deleted);
        assert!(deletion.stamp.is_none());
        assert_eq!(deletion.revision, 2);
        state.set("a", example(3)).await?;
        assert_eq!(state.paths().await?, ["a", "b"]);
        Ok(())
    }
}
