use super::*;
pub(super) fn summary(active: &BTreeMap<u64, String>, status: &str) -> String {
    let count = active.len();
    let value = active.values().next().map_or(status, String::as_str);
    let more = if count > 1 {
        format!("  (+{})", count - 1)
    } else {
        String::new()
    };
    let mut tip = String::from("CloudDrop • ");
    for ch in value.chars().filter(|ch| !ch.is_control()) {
        if tip.encode_utf16().count() + more.len() + ch.len_utf16() > 124 {
            tip.push('…');
            break;
        }
        tip.push(ch);
    }
    tip + &more
}
impl Desktop {
    pub(super) fn photo_ui(&self, ui: &mut egui::Ui, w: f32) {
        if let Some(tex) = &self.photo {
            ui.add(
                egui::Image::new(tex)
                    .fit_to_exact_size(egui::vec2(w, w))
                    .corner_radius(w / 2.),
            );
        } else {
            theme::avatar(ui, &self.account, w);
        }
    }
    pub(super) fn load_photo(&mut self, v: &Value) {
        let Some(key) = v["photo"].as_str() else {
            return;
        };
        if key == self.photo_key {
            return;
        }
        self.photo_key = key.to_owned();
        self.photo = None;
        if key.is_empty() {
            return;
        }
        let key = self.photo_key.clone();
        let tx = self.tx.clone();
        let req = self
            .client
            .post(format!("{SITE}/php/desktop.php"))
            .json(&json!({"op":"profilePhoto","secret":self.profile.secret}));
        self.rt.spawn(async move {
            let result = async {
                let mut response = req.send().await.ok()?.error_for_status().ok()?;
                let mut bytes = Vec::new();
                while let Some(chunk) = response.chunk().await.ok()? {
                    if bytes.len() + chunk.len() > 3 * 1024 * 1024 {
                        return None;
                    }
                    bytes.extend_from_slice(&chunk);
                }
                tokio::task::spawn_blocking(move || {
                    let mut reader = image::ImageReader::new(std::io::Cursor::new(bytes))
                        .with_guessed_format()
                        .ok()?;
                    let mut limits = image::Limits::default();
                    limits.max_image_width = Some(8192);
                    limits.max_image_height = Some(8192);
                    limits.max_alloc = Some(96 * 1024 * 1024);
                    reader.limits(limits);
                    let img = reader
                        .decode()
                        .ok()?
                        .resize_to_fill(192, 192, image::imageops::FilterType::Triangle)
                        .into_rgba8();
                    Some(egui::ColorImage::from_rgba_unmultiplied(
                        [192, 192],
                        img.as_raw(),
                    ))
                })
                .await
                .ok()?
            }
            .await;
            let _ = tx.send(Event::Photo(key, result));
        });
    }
}

// Never point an existing baseline at an empty directory: missing files are deletions.
fn copy_tree(source: &std::path::Path, dest: &std::path::Path) -> Result<()> {
    use std::fs;
    ensure!(
        crate::files::safe(&fs::symlink_metadata(source)?),
        "Lien ou jonction : {}",
        source.display()
    );
    ensure!(fs::read_dir(dest)?.next().is_none(), "Destination non vide");
    for item in fs::read_dir(source)? {
        let item = item?;
        let path = item.path();
        let target = dest.join(item.file_name());
        let meta = fs::symlink_metadata(&path)?;
        ensure!(
            crate::files::safe(&meta),
            "Lien ou fichier spécial : {}",
            path.display()
        );
        if meta.is_dir() {
            fs::create_dir(&target)?;
            copy_tree(&path, &target)?;
        } else {
            use std::os::windows::fs::OpenOptionsExt;
            let mut input = fs::OpenOptions::new()
                .read(true)
                .share_mode(1)
                .open(&path)?;
            let mut out = fs::OpenOptions::new()
                .write(true)
                .create_new(true)
                .open(&target)?;
            ensure!(
                std::io::copy(&mut input, &mut out)? == meta.len(),
                "Copie incomplète"
            );
            out.sync_all()?;
        }
    }
    Ok(())
}
impl Desktop {
    pub(super) fn copy_folder(&mut self, id: i64, old: PathBuf, new: PathBuf) {
        self.stop();
        self.busy = true;
        self.notice = "Copie vers le nouveau dossier en cours…".into();
        let home = self.home.clone();
        let others = self.profile.folders.clone();
        let tx = self.tx.clone();
        self.rt.spawn_blocking(move || {
            let result = (|| -> Result<()> {
                let target = new.canonicalize()?;
                for dir in others.values().chain([&home]) {
                    let root = dir.canonicalize()?;
                    ensure!(
                        !target.starts_with(&root) && !root.starts_with(&target),
                        "Dossiers imbriqués"
                    );
                }
                copy_tree(&old, &target)?;
                ensure!(
                    crate::files::safe(&std::fs::symlink_metadata(&new)?)
                        && new.canonicalize()? == target,
                    "Destination modifiée"
                );
                Ok(())
            })();
            let _ = tx.send(Event::Copied(id, old, new, result));
        });
    }
    pub(super) fn bind_copy(&mut self, id: i64, old: PathBuf, new: PathBuf) -> Result<()> {
        use rusqlite::Connection;
        let dir = self.home.join(format!("index-{}", self.device));
        let path = dir.join(format!("{id}.sqlite"));
        let mut db = if path.try_exists()? {
            Some(Connection::open(path)?)
        } else {
            None
        };
        let tx = db.as_mut().map(Connection::transaction).transpose()?;
        if let Some(t) = &tx {
            let key = format!("cds_{:x}", Sha256::digest(self.profile.secret.as_bytes()));
            let identity = |root: &PathBuf| -> Result<String> {
                Ok(format!(
                    "{}:{}:{}:{}",
                    SITE,
                    commun::hash(key.as_bytes()),
                    id,
                    root.canonicalize()?.display()
                ))
            };
            ensure!(
                t.execute(
                    "UPDATE mapping SET identity=? WHERE singleton=1 AND identity=?",
                    [identity(&new)?, identity(&old)?]
                )? == 1,
                "Index différent de la source"
            );
            t.execute("UPDATE files SET stamp=NULL", [])?;
        }
        self.profile.folders.insert(id, new);
        if let Err(e) = self.save().and_then(|_| {
            if let Some(t) = tx {
                t.commit()?;
            }
            Ok(())
        }) {
            self.profile.folders.insert(id, old);
            self.save()?;
            return Err(e);
        }
        Ok(())
    }
}
#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn safe_location_change() -> Result<()> {
        let source = tempfile::tempdir()?;
        let dest = tempfile::tempdir()?;
        std::fs::create_dir(source.path().join("Photos"))?;
        std::fs::write(source.path().join("Photos/test.txt"), "original")?;
        copy_tree(source.path(), dest.path())?;
        assert_eq!(
            std::fs::read_to_string(dest.path().join("Photos/test.txt"))?,
            "original"
        );
        assert!(copy_tree(source.path(), dest.path()).is_err());
        assert!(source.path().join("Photos/test.txt").exists());
        Ok(())
    }
    #[test]
    fn tray_summary() {
        let mut active = BTreeMap::new();
        active.insert(1, format!("↑ Envoi • {}", "📂".repeat(90)));
        active.insert(2, "↓ Vers ce PC".into());
        let tip = summary(&active, "À jour");
        assert!(tip.encode_utf16().count() < 128 && tip.ends_with("(+1)"));
    }
}
