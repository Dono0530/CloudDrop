use anyhow::{bail, ensure, Context, Result};
use commun::{hash, valid_path, Manifest, BLOCK, MAX_BLOCKS};
use std::{
    collections::BTreeSet,
    fs::Metadata,
    io::ErrorKind,
    path::{Path, PathBuf},
    time::UNIX_EPOCH,
};
use tokio::{
    fs,
    io::{AsyncReadExt, AsyncSeekExt},
    task::spawn_blocking,
};
use walkdir::WalkDir;

pub(crate) fn safe(meta: &Metadata) -> bool {
    #[cfg(windows)]
    {
        use std::os::windows::fs::MetadataExt;
        if meta.file_attributes() & 0x400 != 0 {
            return false;
        }
    }
    !meta.is_symlink() && (meta.is_file() || meta.is_dir())
}

pub fn ignored(relative: &Path) -> bool {
    relative.components().any(|c| {
        let s = c.as_os_str().to_string_lossy().to_lowercase();
        s.starts_with(".clouddrop-") || s == ".git"
    })
}

pub fn relative(root: &Path, path: &Path) -> Result<String> {
    let s = path.strip_prefix(root)?.to_str().context("nom non UTF-8")?;
    let name = s.replace(std::path::MAIN_SEPARATOR, "/");
    ensure!(valid_path(&name), "chemin non portable {name}");
    Ok(name)
}

// Check every existing component. Missing parents are created one at a time
// only after an authorized download. Never follow junctions or symlinks.
pub async fn resolve(root: &Path, rel: &str, create: bool) -> Result<PathBuf> {
    ensure!(valid_path(rel), "chemin invalide");
    let mut path = root.to_path_buf();
    for piece in rel.split('/') {
        match fs::symlink_metadata(&path).await {
            Ok(m) => ensure!(safe(&m) && m.is_dir(), "dossier non sûr {}", path.display()),
            Err(e) if e.kind() == ErrorKind::NotFound && path != root => {
                if create {
                    fs::create_dir(&path).await?
                }
            }
            Err(e) => return Err(e.into()),
        }
        path.push(piece);
    }
    stamp(&path).await?;
    Ok(path)
}

pub async fn stamp(path: &Path) -> Result<Option<String>> {
    match fs::symlink_metadata(path).await {
        Ok(m) => {
            ensure!(
                safe(&m) && m.is_file(),
                "fichier spécial ou dossier {}",
                path.display()
            );
            Ok(Some(format!(
                "{}-{}",
                m.len(),
                m.modified()?.duration_since(UNIX_EPOCH)?.as_nanos()
            )))
        }
        Err(e) if e.kind() == ErrorKind::NotFound => Ok(None),
        Err(e) => Err(e.into()),
    }
}

pub async fn scan(root: PathBuf) -> Result<BTreeSet<String>> {
    spawn_blocking(move || {
        let mut files = BTreeSet::new();
        let it = WalkDir::new(&root)
            .follow_links(false)
            .follow_root_links(false)
            .into_iter()
            .filter_entry(|e| {
                e.depth() == 0
                    || (!ignored(Path::new(e.file_name()))
                        && e.metadata().map_or(true, |m| safe(&m)))
            });
        for e in it {
            let item = e?;
            if !item.file_type().is_file() {
                continue;
            }
            match relative(&root, item.path()) {
                Ok(name) => {
                    files.insert(name);
                }
                Err(e) => eprintln!("Ignoré : {e}"),
            }
        }
        Ok(files)
    })
    .await?
}

pub async fn block(path: &Path, index: usize, len: usize) -> Result<Vec<u8>> {
    let mut file = fs::File::open(path).await?;
    file.seek(std::io::SeekFrom::Start(index as u64 * BLOCK as u64))
        .await?;
    let mut data = vec![0; len];
    file.read_exact(&mut data).await?;
    Ok(data)
}

pub async fn inspect(path: &Path) -> Result<(Manifest, Option<String>)> {
    let before = stamp(path).await?;
    if before.is_none() {
        return Ok((Manifest::tombstone(), None));
    }
    let mut file = fs::File::open(path).await?;
    let size = file.metadata().await?.len();
    ensure!(
        size <= MAX_BLOCKS as u64 * BLOCK as u64,
        "fichier de plus de 64 Gio"
    );
    let mut remaining = size;
    let mut blocks = Vec::new();
    let mut buffer = vec![0; size.min(BLOCK as u64) as usize];
    while remaining > 0 {
        let len = remaining.min(BLOCK as u64) as usize;
        file.read_exact(&mut buffer[..len]).await?;
        let (b, digest) = spawn_blocking(move || {
            let digest = hash(&buffer[..len]);
            (buffer, digest)
        })
        .await?;
        buffer = b;
        blocks.push(digest);
        remaining -= len as u64;
    }
    if before != stamp(path).await? {
        bail!("modification pendant la lecture")
    }
    Ok((
        Manifest {
            size,
            deleted: false,
            blocks,
        },
        before,
    ))
}

#[cfg(test)]
mod tests {
    use super::*;
    #[tokio::test]
    async fn filesystem() {
        let dir = tempfile::tempdir().unwrap();
        let root = dir.path();
        assert!(resolve(root, "../escape", true).await.is_err());
        let target = resolve(root, "a/été.txt", true).await.unwrap();
        fs::write(&target, b"abc").await.unwrap();
        fs::write(root.join(".clouddrop-test"), b"private")
            .await
            .unwrap();
        assert_eq!(scan(root.into()).await.unwrap().len(), 1);
        assert_eq!(inspect(&target).await.unwrap().0.blocks, vec![hash(b"abc")]);
        #[cfg(unix)]
        {
            std::os::unix::fs::symlink(root, root.join("link")).unwrap();
            assert!(resolve(root, "link/out", true).await.is_err());
        }
    }
}
