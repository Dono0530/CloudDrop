#![cfg_attr(all(windows, feature = "native"), windows_subsystem = "windows")]
mod api;
#[cfg(all(windows, feature = "native"))]
mod desktop;
mod files;
mod progress;
mod state;
mod transfer;

use anyhow::{bail, ensure, Context, Result};
use api::Api;
use clap::{Parser, Subcommand};
use commun::Group;
use files::{ignored, relative, scan};
use fs2::FileExt;
use notify::{Event, EventKind, RecursiveMode, Watcher};
use serde::Deserialize;
use state::State;
use std::{
    collections::BTreeSet,
    path::PathBuf,
    sync::{
        atomic::{AtomicBool, Ordering},
        Arc,
    },
    time::Duration,
};
use tokio::{fs, sync::mpsc, time::sleep};
use transfer::Folder;

#[derive(Parser)]
#[command(version, about = "CloudDrop Sync")]
struct Args {
    #[arg(long)]
    config: PathBuf,
    #[command(subcommand)]
    command: Command,
}
#[derive(Subcommand)]
enum Command {
    /// Lister les groupes accessibles à ce PC
    Groups,
    /// Réconcilier une fois puis quitter
    Once,
    /// Surveiller les dossiers et relever la file distante
    Run,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Config {
    #[serde(default)]
    upload_kib: u32,
    #[serde(default)]
    download_kib: u32,
    server: String,
    token_file: PathBuf,
    state_dir: PathBuf,
    folders: Vec<Mapping>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Mapping {
    group_id: i64,
    root: PathBuf,
}

async fn reconcile(
    folder: &Folder,
    group: &Group,
    full: bool,
    changes: &BTreeSet<PathBuf>,
) -> Result<()> {
    // Drain queued revisions first. receive() compares them with the SQLite baseline
    // and current local bytes before touching the destination.
    let mut failed = false;
    loop {
        let page = folder.api.pending(folder.id).await?;
        if page.is_empty() {
            break;
        }
        for entry in page {
            ensure!(
                group.file_name.as_ref().is_none_or(|s| s == &entry.path),
                "fichier hors sélection"
            );
            if let Err(e) = folder.receive(&entry).await {
                failed = true;
                eprintln!("Réception {} : {e:#}", entry.path);
            }
        }
        if failed {
            break;
        }
    }
    let mut names = BTreeSet::new();
    let mut all = full;
    for path in changes {
        let Ok(rel) = path.strip_prefix(&folder.root) else {
            continue;
        };
        if ignored(rel) {
            continue;
        }
        if rel.as_os_str().is_empty() {
            all = true;
            continue;
        }
        if let Some(file) = &group.file_name {
            if rel == std::path::Path::new(file) {
                names.insert(file.clone());
            }
            continue;
        }
        let Ok(name) = relative(&folder.root, path) else {
            continue;
        };
        match fs::symlink_metadata(path).await {
            Ok(m) if m.is_dir() => all = true,
            Err(e)
                if e.kind() == std::io::ErrorKind::NotFound
                    && folder.state.get(&name).await?.is_none() =>
            {
                all = true
            }
            _ => {
                names.insert(name);
            }
        }
    }
    if all {
        if let Some(name) = &group.file_name {
            names.insert(name.clone());
        } else {
            names = scan(folder.root.clone()).await?;
            names.extend(folder.state.paths().await?);
        }
    }
    for name in names {
        if let Err(e) = folder
            .local(
                &name,
                changes.contains(&folder.root.join(&name)),
                group.read_only,
            )
            .await
        {
            eprintln!("Envoi {name} : {e:#}");
            failed = true;
        }
    }
    ensure!(!failed, "synchronisation incomplète");
    Ok(())
}

async fn cycle(
    api: &Api,
    folders: &[Folder],
    full: bool,
    changes: &BTreeSet<PathBuf>,
) -> Result<()> {
    let groups = api.groups().await?;
    let mut failed = false;
    for (index, folder) in folders.iter().enumerate() {
        for other in &folders[..index] {
            if other.root != folder.root {
                continue;
            }
            let filename = |id| {
                groups
                    .iter()
                    .find(|g| g.id == id)
                    .and_then(|g| g.file_name.as_ref())
                    .map(|s| s.to_lowercase())
            };
            if let (Some(a), Some(b)) = (filename(folder.id), filename(other.id)) {
                ensure!(a != b, "fichier configuré dans deux groupes");
            } else {
                bail!("un même dossier requiert des groupes de fichiers uniques et distincts");
            }
        }
    }
    for folder in folders {
        let Some(group) = groups.iter().find(|g| g.id == folder.id) else {
            failed = true;
            eprintln!("Groupe {} non autorisé", folder.id);
            continue;
        };
        let outcome = reconcile(folder, group, full, changes).await;
        api.status(group.id, outcome.is_ok()).await?;
        if let Err(e) = outcome {
            failed = true;
            eprintln!("Groupe {} : {e:#}", folder.id);
        }
    }
    ensure!(!failed, "un ou plusieurs groupes en erreur");
    Ok(())
}

#[tokio::main(worker_threads = 2)]
async fn main() -> Result<()> {
    #[cfg(all(windows, feature = "native"))]
    if std::env::args_os().len() == 1
        || std::env::args_os()
            .nth(1)
            .is_some_and(|s| s == "--background")
    {
        return desktop::open();
    }
    let args = Args::parse();
    let config_file = fs::canonicalize(args.config).await?;
    let text = fs::read_to_string(&config_file).await?;
    let config: Config = serde_json::from_str(text.trim_start_matches('\u{feff}'))?;
    ensure!(
        (config.token_file.is_absolute() || config.token_file == PathBuf::from("-"))
            && config.state_dir.is_absolute(),
        "chemins absolus requis"
    );
    let (token_file, secret) = if config.token_file == PathBuf::from("-") {
        use tokio::io::AsyncReadExt;
        let mut secret = String::new();
        tokio::io::stdin()
            .take(128)
            .read_to_string(&mut secret)
            .await?;
        (config_file.clone(), secret)
    } else {
        let path = fs::canonicalize(&config.token_file).await?;
        let secret = fs::read_to_string(&path).await?;
        (path, secret)
    };
    let token = secret.trim().trim_start_matches('\u{feff}');
    let api = Api::new(&config.server, token)?.limits(config.upload_kib, config.download_kib);
    if matches!(args.command, Command::Groups) {
        for group in api.groups().await? {
            println!(
                "{}\t{}\t{}",
                group.id,
                group.name,
                group.file_name.as_deref().unwrap_or("Dossier")
            );
        }
        return Ok(());
    }
    ensure!(!config.folders.is_empty(), "aucune racine configurée");
    fs::create_dir_all(&config.state_dir).await?;
    let dir = fs::canonicalize(&config.state_dir).await?;
    let lock = std::fs::OpenOptions::new()
        .create(true)
        .truncate(false)
        .write(true)
        .open(dir.join("agent.lock"))?;
    lock.try_lock_exclusive().context("agent déjà actif")?;
    let mut folders: Vec<Folder> = vec![];
    for mapping in config.folders {
        ensure!(mapping.root.is_absolute(), "racine absolue requise");
        let root = fs::canonicalize(&mapping.root).await?;
        ensure!(
            root.parent().is_some() && fs::metadata(&root).await?.is_dir(),
            "dossier dédié requis"
        );
        ensure!(
            !dir.starts_with(&root)
                && !root.starts_with(&dir)
                && !token_file.starts_with(&root)
                && !config_file.starts_with(&root),
            "la configuration, la clé et SQLite doivent rester hors des dossiers synchronisés"
        );
        let id = mapping.group_id;
        ensure!(
            id > 0
                && folders.iter().all(|f| f.id != id
                    && (root == f.root
                        || (!root.starts_with(&f.root) && !f.root.starts_with(&root)))),
            "groupes ou dossiers en doublon ou imbriqués"
        );
        let identity = format!(
            "{}:{}:{}:{}",
            config.server,
            commun::hash(token.as_bytes()),
            id,
            root.display()
        );
        let state = State::open(dir.join(format!("{id}.sqlite")), identity).await?;
        folders.push(Folder {
            id,
            root,
            state,
            api: api.clone(),
            cache: dir.join(format!("cache-{id}")),
        });
    }
    if matches!(args.command, Command::Once) {
        return cycle(&api, &folders, true, &BTreeSet::new()).await;
    }
    let (tx, mut rx) = mpsc::channel::<Event>(1024);
    let overflow = Arc::new(AtomicBool::new(false));
    let lost = overflow.clone();
    let mut watcher =
        notify::recommended_watcher(move |result: notify::Result<Event>| match result {
            Ok(event) if event.need_rescan() => lost.store(true, Ordering::Release),
            Ok(event) if !matches!(event.kind, EventKind::Access(_)) => {
                if tx.try_send(event).is_err() {
                    lost.store(true, Ordering::Release)
                }
            }
            Err(e) => {
                eprintln!("Surveillance : {e}");
                lost.store(true, Ordering::Release)
            }
            _ => {}
        })?;
    for root in folders.iter().map(|f| &f.root).collect::<BTreeSet<_>>() {
        watcher.watch(root, RecursiveMode::Recursive)?;
    }
    let ids = folders
        .iter()
        .map(|f| f.id.to_string())
        .collect::<Vec<_>>()
        .join(",");
    let mut last_scan = std::time::Instant::now();
    let mut full = true;
    let mut changes = BTreeSet::new();
    let mut backoff = 2;
    loop {
        if overflow.swap(false, Ordering::AcqRel) || last_scan.elapsed() >= Duration::from_secs(900)
        {
            for folder in &folders {
                let _ = watcher.unwatch(&folder.root);
                watcher.watch(&folder.root, RecursiveMode::Recursive)?;
            }
            full = true;
            last_scan = std::time::Instant::now();
        }
        match cycle(&api, &folders, full, &changes).await {
            Err(e) => {
                journal(&dir, "error", "cycle_failed");
                eprintln!("{e:#} · nouvel essai dans {backoff} s");
                tokio::select! {
                    _=tokio::signal::ctrl_c()=>return Ok(()),
                    _=sleep(Duration::from_secs(backoff))=>{}
                }
                for _ in 0..1024 {
                    let Ok(event) = rx.try_recv() else { break };
                    if changes.len() < 4096 {
                        changes.extend(event.paths);
                    } else {
                        full = true;
                    }
                }
                backoff = next_delay(backoff);
                continue;
            }
            Ok(()) => {
                #[cfg(feature = "native")]
                eprintln!("SYNC_OK");
                if backoff > 2 || full {
                    journal(&dir, "info", "sync_ok");
                }
                backoff = 2;
                full = false;
                changes.clear();
            }
        }
        tokio::select! {
            _=tokio::signal::ctrl_c()=>return Ok(()),
            _=api.changes(&ids)=>{},
            event=rx.recv()=>{
                let Some(event)=event else {bail!("surveillance interrompue")};
                changes.extend(event.paths);
                sleep(Duration::from_millis(100)).await;
            }
        }
        for _ in 0..1024 {
            let Ok(event) = rx.try_recv() else { break };
            if changes.len() < 4096 {
                changes.extend(event.paths)
            } else {
                full = true;
            }
        }
    }
}

fn next_delay(seconds: u64) -> u64 {
    (seconds * 2).min(120)
}
fn journal(dir: &std::path::Path, level: &str, event: &str) {
    use std::io::Write;
    let log = dir.join("sync.log");
    if log.metadata().is_ok_and(|m| m.len() >= 1024 * 1024) {
        let _ = std::fs::rename(&log, dir.join("sync.log.1"));
    }
    if let Ok(mut file) = std::fs::OpenOptions::new()
        .create(true)
        .append(true)
        .open(log)
    {
        let now = std::time::SystemTime::now()
            .duration_since(std::time::UNIX_EPOCH)
            .unwrap_or_default()
            .as_secs();
        let _ = writeln!(
            file,
            "{}",
            serde_json::json!({"utc":now,"level":level,"event":event})
        );
    }
}
#[test]
fn simulated_outages() {
    let mut delay = 2;
    for second in 0..21600 {
        if second % 3600 < 1800 {
            delay = next_delay(delay);
            assert!(delay <= 120);
        } else {
            delay = 2;
        }
    }
    assert_eq!(delay, 2);
}
