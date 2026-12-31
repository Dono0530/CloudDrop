use crate::{
    api::{Api, Outcome},
    files::*,
    state::{Record, State},
};
use anyhow::{ensure, Context, Result};
use commun::{hash, Commit, Entry, Manifest};
use futures::{stream, StreamExt, TryStreamExt};
use std::{
    collections::HashMap,
    path::{Path, PathBuf},
};
use tokio::{fs, io::AsyncWriteExt, task::spawn_blocking};

pub struct Folder {
    pub id: i64,
    pub root: PathBuf,
    pub state: State,
    pub cache: PathBuf,
    pub api: Api,
}

// One guard per file, shared by its parallel block requests.
#[derive(Default)]
struct Activity(Option<u64>);
impl Activity {
    fn begin(&mut self, direction: &str, path: &Path) {
        if self.0.is_some() || !cfg!(feature = "native") {
            return;
        }
        static NEXT: std::sync::atomic::AtomicU64 = std::sync::atomic::AtomicU64::new(1);
        let id = NEXT.fetch_add(1, std::sync::atomic::Ordering::Relaxed);
        self.0 = Some(id);
        let name = path.file_name().unwrap_or_default().to_string_lossy();
        eprintln!(
            "SYNC_FILE {}",
            serde_json::json!([id, format!("{direction} • {name}")])
        );
    }
}
impl Drop for Activity {
    fn drop(&mut self) {
        if let Some(id) = self.0 {
            eprintln!("SYNC_FILE {}", serde_json::json!([id, ""]));
        }
    }
}
impl Folder {
    async fn publish(&self, path: &Path, m: &Manifest) -> Result<()> {
        if m.blocks.is_empty() {
            return Ok(());
        }
        let offsets: HashMap<_, _> = m
            .blocks
            .iter()
            .enumerate()
            .map(|(i, h)| (h.as_str(), i))
            .collect();
        let missing = self.api.missing(self.id, &m.blocks).await?;
        let mut activity = Activity::default();
        if !missing.is_empty() {
            activity.begin("↑ Vers le serveur", path);
        }
        stream::iter(missing)
            .map(|expected| {
                let index = offsets[expected.as_str()];
                async move {
                    let raw = block(path, index, m.block_len(index)).await?;
                    let (digest, wire) = spawn_blocking(move || {
                        Ok::<_, anyhow::Error>((hash(&raw), commun::compress(&raw)?))
                    })
                    .await??;
                    ensure!(digest == expected, "modification pendant le transfert");
                    self.api.upload(self.id, &digest, wire).await
                }
            })
            .buffer_unordered(3)
            .try_collect::<Vec<_>>()
            .await?;
        Ok(())
    }

    pub async fn local(&self, name: &str, force: bool, read_only: bool) -> Result<()> {
        let path = resolve(&self.root, name, false).await?;
        let known = self.state.get(name).await?;
        if !force {
            if let Some(record) = &known {
                if stamp(&path).await? == record.stamp {
                    return Ok(());
                }
            }
        }
        let (manifest, signature) = inspect(&path).await?;
        if let Some(mut old) = known.clone() {
            if old.manifest == manifest {
                if old.stamp != signature {
                    old.stamp = signature;
                    self.state.set(name, old).await?;
                }
                return Ok(());
            }
        } else if manifest.deleted {
            return Ok(());
        }
        if read_only {
            if let Some(record) = known {
                let entry = Entry {
                    id: 0,
                    path: name.to_owned(),
                    revision: record.revision,
                    manifest: record.manifest,
                };
                return self.receive(&entry).await;
            }
            let backup = tempfile::Builder::new()
                .prefix(".clouddrop-conflit-")
                .tempfile_in(path.parent().unwrap())?
                .into_temp_path();
            fs::rename(&path, &backup).await?;
            backup.keep()?;
            return Ok(());
        }
        self.publish(&path, &manifest).await?;
        ensure!(
            signature == stamp(&path).await?,
            "fichier en cours de modification"
        );
        let change = Commit {
            path: name.to_owned(),
            base: known.map_or(0, |r| r.revision),
            manifest,
        };
        match self.api.commit(self.id, &change).await? {
            Outcome::Applied(entry) => {
                self.state
                    .set(
                        name,
                        Record {
                            revision: entry.revision,
                            manifest: entry.manifest,
                            stamp: signature,
                        },
                    )
                    .await
            }
            Outcome::Conflict(remote) => self.receive(&remote).await,
        }
    }

    // Reuse unchanged local blocks or verified partial download blocks, even after restart.
    async fn fetch(
        &self,
        target: &Path,
        cache: &Path,
        local: &Manifest,
        remote: &Manifest,
        i: usize,
        activity: &std::sync::Mutex<Activity>,
    ) -> Result<Vec<u8>> {
        let h = &remote.blocks[i];
        let len = remote.block_len(i);
        if local.blocks.get(i) == Some(h) {
            let bytes = block(target, i, len).await?;
            let (digest, bytes) = spawn_blocking(move || (hash(&bytes), bytes)).await?;
            if digest == *h {
                return Ok(bytes);
            }
        }
        let cached = cache.join(h);
        if fs::metadata(&cached)
            .await
            .is_ok_and(|m| m.len() == len as u64)
        {
            let data = fs::read(&cached).await?;
            let (digest, data) = spawn_blocking(move || (hash(&data), data)).await?;
            if digest == *h {
                return Ok(data);
            }
        }
        activity.lock().unwrap().begin("↓ Vers ce PC", target);
        let wire = self.api.download(self.id, h).await?;
        let digest = h.clone();
        let raw = spawn_blocking(move || commun::decompress(&wire, &digest)).await??;
        ensure!(raw.len() == len, "taille de bloc incorrecte");
        fs::write(cached, &raw).await?;
        Ok(raw)
    }

    async fn assemble(
        &self,
        target: &Path,
        cache: &Path,
        local: &Manifest,
        remote: &Manifest,
    ) -> Result<tempfile::TempPath> {
        fs::create_dir_all(cache).await?;
        let parent = target.parent().context("parent absent")?.to_owned();
        let temp = spawn_blocking(move || {
            tempfile::Builder::new()
                .prefix(".clouddrop-tmp-")
                .tempfile_in(parent)
        })
        .await??;
        let (file, name) = temp.into_parts();
        let mut out = fs::File::from_std(file);
        let activity = std::sync::Mutex::new(Activity::default());
        let mut parts = stream::iter(0..remote.blocks.len())
            .map(|i| self.fetch(target, cache, local, remote, i, &activity))
            .buffered(3);
        while let Some(data) = parts.try_next().await? {
            out.write_all(&data).await?;
        }
        out.flush().await?;
        out.sync_all().await?;
        drop(out);
        Ok(name)
    }

    pub async fn receive(&self, remote: &Entry) -> Result<()> {
        let name = &remote.path;
        let path = resolve(&self.root, name, !remote.manifest.deleted).await?;
        let baseline = self.state.get(name).await?;
        // A crash between SQLite commit and ACK must not revert subsequent local edits.
        if remote.id != 0
            && baseline
                .as_ref()
                .is_some_and(|r| r.revision == remote.revision && r.manifest == remote.manifest)
        {
            return self.api.ack(self.id, remote).await;
        }
        ensure!(
            baseline
                .as_ref()
                .is_none_or(|r| r.revision <= remote.revision),
            "révision obsolète"
        );
        let (local, before) = inspect(&path).await?;
        let cache = self.cache.join(remote.id.to_string());
        if local != remote.manifest {
            let conflict = !local.deleted && baseline.as_ref().is_none_or(|r| r.manifest != local);
            let temp = if remote.manifest.deleted {
                None
            } else {
                Some(
                    self.assemble(&path, &cache, &local, &remote.manifest)
                        .await?,
                )
            };
            resolve(&self.root, name, false).await?;
            ensure!(
                stamp(&path).await? == before,
                "modification pendant la réception"
            );
            #[cfg(windows)]
            if remote.manifest.deleted && !conflict {
                let item = path.clone();
                spawn_blocking(move || recycle(&item)).await??;
            }
            if conflict || (remote.manifest.deleted && !cfg!(windows)) {
                let prefix = if conflict {
                    ".clouddrop-conflit-"
                } else {
                    ".clouddrop-corbeille-"
                };
                let original = path.clone();
                let backup = spawn_blocking(move || {
                    tempfile::Builder::new()
                        .prefix(prefix)
                        .tempfile_in(original.parent().unwrap())?
                        .into_temp_path()
                        .keep()
                        .map_err(std::io::Error::other)
                })
                .await??;
                fs::rename(&path, &backup).await?;
                eprintln!("Copie locale de {name} conservée dans {}", backup.display());
            }
            if let Some(tmp) = temp {
                let dest = path.clone();
                spawn_blocking(move || {
                    if before.is_none() || conflict {
                        tmp.persist_noclobber(dest)
                    } else {
                        tmp.persist(dest)
                    }
                })
                .await??;
            }
        }
        let signature = stamp(&path).await?;
        ensure!(
            signature.is_none() == remote.manifest.deleted,
            "changement local concurrent"
        );
        self.state
            .set(
                name,
                Record {
                    revision: remote.revision,
                    manifest: remote.manifest.clone(),
                    stamp: signature,
                },
            )
            .await?;
        // Directory belongs to this entry under our private cache, never to the watched tree.
        if fs::try_exists(&cache).await? {
            fs::remove_dir_all(&cache).await?;
        }
        if remote.id == 0 {
            return Ok(());
        }
        self.api.ack(self.id, remote).await
    }
}

#[cfg(windows)]
fn recycle(path: &std::path::Path) -> anyhow::Result<()> {
    use windows::{
        core::HSTRING,
        Win32::{System::Com::*, UI::Shell::*},
    };
    struct Apartment;
    impl Drop for Apartment {
        fn drop(&mut self) {
            unsafe { CoUninitialize() }
        }
    }
    let path = path
        .to_str()
        .ok_or_else(|| anyhow::anyhow!("Chemin non Unicode"))?;
    let path = path.strip_prefix(r"\\?\").unwrap_or(path);
    ensure!(
        path.as_bytes().get(1) == Some(&b':'),
        "Corbeille inaccessible sur ce volume"
    );
    unsafe {
        CoInitializeEx(None, COINIT_APARTMENTTHREADED).ok()?;
        let _apartment = Apartment;
        let item: IShellItem = SHCreateItemFromParsingName(&HSTRING::from(path), None)?;
        let op: IFileOperation = CoCreateInstance(&FileOperation, None, CLSCTX_INPROC_SERVER)?;
        op.SetOperationFlags(
            FOFX_RECYCLEONDELETE
                | FOFX_EARLYFAILURE
                | FOF_NOERRORUI
                | FOF_SILENT
                | FOF_NOCONFIRMATION
                | FOF_WANTNUKEWARNING,
        )?;
        op.DeleteItem(&item, None)?;
        op.PerformOperations()?;
        ensure!(
            !op.GetAnyOperationsAborted()?.as_bool(),
            "Mise à la corbeille annulée"
        );
    }
    Ok(())
}
