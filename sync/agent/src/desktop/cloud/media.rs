use super::*;
use std::sync::Arc;
mod video;
type Clip = Arc<tempfile::NamedTempFile>;
type Poster = (egui::ColorImage, Option<Clip>, u64);
const MB: i64 = 1048576;
pub(super) fn kind(f: &Value) -> Option<bool> {
    if f["risk_level"] == "elevated" || !(1..=256 * MB).contains(&num(f, "file_size")) {
        return None;
    }
    match text(f, "original_name")
        .rsplit_once('.')?
        .1
        .to_ascii_lowercase()
        .as_str()
    {
        "jpg" | "jpeg" | "png" | "webp" | "gif" => Some(false),
        "mp4" | "m4v" | "mov" | "avi" | "webm" | "mkv" => Some(true),
        _ => None,
    }
}
struct Pending(mpsc::Receiver<Result<Poster>>, tokio::task::JoinHandle<()>);
impl Drop for Pending {
    fn drop(&mut self) {
        self.1.abort()
    }
}
enum Entry {
    Loading(Pending),
    Ready(egui::TextureHandle, Option<Clip>, u64),
    Failed,
}
struct Player {
    id: i64,
    rx: mpsc::Receiver<egui::ColorImage>,
    texture: egui::TextureHandle,
}
#[derive(Default)]
pub(super) struct Media {
    entries: BTreeMap<i64, Entry>,
    player: Option<Player>,
    bytes: i64,
    pub(super) expanded: Value,
}
fn photo(file: &tempfile::NamedTempFile) -> Result<egui::ColorImage> {
    use image::ImageDecoder;
    let mut reader =
        image::ImageReader::new(std::io::BufReader::new(file.reopen()?)).with_guessed_format()?;
    let mut limits = image::Limits::default();
    limits.max_image_width = Some(12000);
    limits.max_image_height = Some(12000);
    limits.max_alloc = Some(128 * 1024 * 1024);
    reader.limits(limits);
    let mut decoder = reader.into_decoder()?;
    ensure!(decoder.total_bytes() <= 128 * 1024 * 1024);
    let orientation = decoder.orientation()?;
    let mut img = image::DynamicImage::from_decoder(decoder)?;
    img.apply_orientation(orientation);
    let img = img.thumbnail(1120, 840).to_rgba8();
    Ok(egui::ColorImage::from_rgba_unmultiplied(
        [img.width() as usize, img.height() as usize],
        img.as_raw(),
    ))
}
async fn load(req: reqwest::RequestBuilder, f: Value) -> Result<Poster> {
    let bytes = num(&f, "file_size");
    let video = kind(&f).ok_or_else(|| anyhow::anyhow!("Format"))?;
    let ext = text(&f, "original_name")
        .rsplit('.')
        .next()
        .unwrap()
        .to_ascii_lowercase();
    let mut response = req.send().await?;
    ensure!(response.status() == 200);
    let temp = Arc::new(
        tempfile::Builder::new()
            .suffix(&format!(".{ext}"))
            .tempfile()?,
    );
    let mut out = tokio::fs::File::from_std(temp.reopen()?);
    let mut hash = Sha256::new();
    let mut total = 0;
    while let Some(chunk) = response.chunk().await? {
        total += chunk.len() as i64;
        ensure!(total <= bytes);
        out.write_all(&chunk).await?;
        hash.update(&chunk);
    }
    out.flush().await?;
    drop(out);
    let expected = text(&f, "sha256");
    ensure!(
        total == bytes && (expected.len() != 64 || format!("{:x}", hash.finalize()) == expected)
    );
    tokio::task::spawn_blocking(move || {
        if video {
            let mut header = [0; 12];
            std::io::Read::read_exact(&mut temp.reopen()?, &mut header)?;
            ensure!(match ext.as_str() {
                "mkv" | "webm" => header.starts_with(&[0x1a, 0x45, 0xdf, 0xa3]),
                "avi" => &header[..4] == b"RIFF" && &header[8..] == b"AVI ",
                _ => &header[4..8] == b"ftyp",
            });
            let (poster, duration) =
                video::decode(temp.path(), None)?.ok_or_else(|| anyhow::anyhow!("Aucune image"))?;
            Ok((poster, Some(temp), duration))
        } else {
            Ok((photo(&temp)?, None, 0))
        }
    })
    .await?
}
impl Desktop {
    fn prepare(&mut self, ctx: &egui::Context, f: &Value, manual: bool) {
        let id = num(f, "id");
        let bytes = num(f, "file_size");
        if kind(f).is_none() || self.profile.secret.is_empty() {
            return;
        }
        let media = &mut self.cloud.media;
        for (&key, entry) in &mut media.entries {
            if let Entry::Loading(p) = entry {
                *entry = match p.0.try_recv() {
                    Ok(Ok((image, clip, seconds))) => Entry::Ready(
                        ctx.load_texture(format!("studio-{key}"), image, Default::default()),
                        clip,
                        seconds,
                    ),
                    Err(mpsc::TryRecvError::Empty) => continue,
                    _ => Entry::Failed,
                };
            }
        }
        if manual && matches!(media.entries.get(&id), Some(Entry::Failed)) {
            media.entries.remove(&id);
        }
        if media.entries.contains_key(&id) {
            return;
        }
        if !manual
            && (bytes > 24 * MB
                || media.entries.len() >= 16
                || media.bytes + bytes > 96 * MB
                || media
                    .entries
                    .values()
                    .filter(|e| matches!(e, Entry::Loading(_)))
                    .count()
                    >= 2)
        {
            return;
        }
        if manual && (media.entries.len() >= 18 || media.bytes + bytes > 320 * MB) {
            *media = Media {
                expanded: media.expanded.take(),
                ..Default::default()
            };
        }
        let req = self
            .client
            .post(endpoint())
            .timeout(Duration::from_secs(180))
            .json(&json!({"secret":self.profile.secret,"op":"download","id":id,"confirmed":false}));
        let (tx, rx) = mpsc::channel();
        let ctx = ctx.clone();
        let f = f.clone();
        let job = self.rt.spawn(async move {
            let _ = tx.send(load(req, f).await);
            ctx.request_repaint();
        });
        media.bytes += bytes;
        media.entries.insert(id, Entry::Loading(Pending(rx, job)));
    }
    pub(super) fn miniature(&mut self, ui: &egui::Ui, f: &Value, r: egui::Rect) {
        if !ui.is_rect_visible(r) || !self.cloud.media.expanded.is_null() {
            return;
        }
        self.prepare(ui.ctx(), f, false);
        if let Some(Entry::Ready(t, ..)) = self.cloud.media.entries.get(&num(f, "id")) {
            let s = t.size_vec2();
            let uv = r.size() / (r.width() / s.x).max(r.height() / s.y);
            let uv = egui::vec2(uv.x / s.x, uv.y / s.y);
            ui.painter().rect_filled(r, 6., ui.visuals().window_fill);
            egui::Image::new(t)
                .uv(egui::Rect::from_center_size(egui::pos2(0.5, 0.5), uv))
                .corner_radius(6.)
                .paint_at(ui, r);
        }
    }
    pub(super) fn studio_preview(&mut self, ui: &mut egui::Ui, f: &Value, large: bool) {
        let Some(video) = kind(f) else {
            ui.vertical_centered(|ui| badge(ui, "\u{f38a}", theme::primary(ui), 62.));
            return;
        };
        let id = num(f, "id");
        self.prepare(ui.ctx(), f, false);
        let w = ui.available_width();
        let h = if large {
            (ui.ctx().screen_rect().height() - 190.).clamp(120., 820.)
        } else {
            w * 0.59
        };
        let (r, hit) = ui.allocate_exact_size(egui::vec2(w, h), egui::Sense::click());
        let p = ui.painter();
        p.rect_filled(r, 10., ui.visuals().faint_bg_color);
        let m = &mut self.cloud.media;
        if let Some(player) = &mut m.player {
            if player.id != id {
                m.player = None
            } else {
                match player.rx.try_recv() {
                    Ok(frame) => player.texture.set(frame, Default::default()),
                    Err(mpsc::TryRecvError::Disconnected) => m.player = None,
                    _ => {}
                }
            }
        }
        let Some(Entry::Ready(poster, clip, duration)) = m.entries.get(&id) else {
            let label = match m.entries.get(&id) {
                Some(Entry::Loading(_)) => {
                    ui.put(r, egui::Spinner::new());
                    return;
                }
                Some(Entry::Failed) => "Aperçu indisponible · Réessayer".to_string(),
                _ => format!("Charger · {}", size(num(f, "file_size"))),
            };
            p.text(
                r.center(),
                egui::Align2::CENTER_CENTER,
                label,
                egui::FontId::proportional(14.),
                theme::primary(ui),
            );
            if hit
                .on_hover_cursor(egui::CursorIcon::PointingHand)
                .clicked()
            {
                self.prepare(ui.ctx(), f, true)
            }
            return;
        };
        let playing = m.player.is_some();
        let texture = m.player.as_ref().map(|p| &p.texture).unwrap_or(poster);
        let s = texture.size_vec2();
        let fit = s * (w / s.x).min(h / s.y);
        let bounds = egui::Rect::from_center_size(r.center(), fit);
        egui::Image::new(texture)
            .corner_radius(9.)
            .paint_at(ui, bounds);
        if video {
            let c = r.center();
            if !playing || hit.hovered() {
                p.circle_filled(c, 21., C::from_black_alpha(155));
                p.circle_stroke(c, 21., egui::Stroke::new(1.5_f32, C::WHITE));
                if playing {
                    p.rect_filled(
                        egui::Rect::from_center_size(c, egui::vec2(13., 13.)),
                        2.,
                        C::WHITE,
                    );
                } else {
                    p.add(egui::Shape::convex_polygon(
                        vec![
                            c + egui::vec2(-5., -9.),
                            c + egui::vec2(10., 0.),
                            c + egui::vec2(-5., 9.),
                        ],
                        C::WHITE,
                        egui::Stroke::NONE,
                    ));
                }
            }
            if *duration > 0 {
                let pos = r.right_bottom() - egui::vec2(35., 18.);
                p.rect_filled(
                    egui::Rect::from_center_size(pos, egui::vec2(58., 21.)),
                    5.,
                    C::from_black_alpha(180),
                );
                p.text(
                    pos,
                    egui::Align2::CENTER_CENTER,
                    format!("{}:{:02}", duration / 60, duration % 60),
                    egui::FontId::proportional(13.),
                    C::WHITE,
                );
            }
        }
        if hit
            .on_hover_cursor(egui::CursorIcon::PointingHand)
            .on_hover_text(if playing {
                "Arrêter"
            } else if video {
                "Lire un extrait sans son · 12 s maximum"
            } else if large {
                "Fermer"
            } else {
                "Agrandir"
            })
            .clicked()
        {
            if playing {
                m.player = None
            } else if let Some(clip) = clip.clone() {
                let (tx, rx) = mpsc::sync_channel(1);
                let ctx = ui.ctx().clone();
                m.player = Some(Player {
                    id,
                    rx,
                    texture: ctx.load_texture(
                        "extrait",
                        egui::ColorImage::new([1, 1], C::BLACK),
                        Default::default(),
                    ),
                });
                self.rt.spawn_blocking(move || {
                    let _ = video::decode(clip.path(), Some((tx, ctx.clone())));
                    ctx.request_repaint();
                });
            } else if large {
                m.expanded = Value::Null
            } else {
                m.expanded = f.clone()
            }
        }
    }
    pub(super) fn viewer(&mut self, ctx: &egui::Context) {
        let f = self.cloud.media.expanded.clone();
        let mut close = false;
        let dialog = egui::Modal::new("studio-viewer".into())
            .frame(
                egui::Frame::window(&ctx.style())
                    .inner_margin(16)
                    .corner_radius(14.),
            )
            .show(ctx, |ui| {
                let max = (ctx.screen_rect().width() - 90.).clamp(220., 1040.);
                let width = if let Some(Entry::Ready(t, ..)) =
                    self.cloud.media.entries.get(&num(&f, "id"))
                {
                    let s = t.size_vec2();
                    ((ctx.screen_rect().height() - 190.).clamp(120., 820.) * s.x / s.y)
                        .max(340.)
                        .min(max)
                } else {
                    max.min(520.)
                };
                ui.set_width(width);
                ui.horizontal(|ui| {
                    close = theme::icon(ui, "\u{f62a}", "Fermer", false);
                    ui.add(
                        egui::Label::new(theme::title(text(&f, "original_name"), 17.)).truncate(),
                    )
                    .on_hover_text(text(&f, "original_name"));
                });
                self.studio_preview(ui, &f, true);
            });
        if close || dialog.should_close() {
            self.cloud.media.expanded = Value::Null;
            self.cloud.media.player = None;
        }
    }
}

#[test]
fn photo_and_preview_policy() -> Result<()> {
    let file = tempfile::NamedTempFile::new()?;
    image::RgbImage::new(2048, 1024).write_to(&mut file.reopen()?, image::ImageFormat::Png)?;
    assert_eq!(photo(&file)?.size, [1120, 560]);
    let mut f = json!({"original_name":"a.JPG","file_size":128});
    assert_eq!(kind(&f), Some(false));
    f["original_name"] = json!("a.MP4");
    assert_eq!(kind(&f), Some(true));
    f["risk_level"] = json!("elevated");
    assert_eq!(kind(&f), None);
    f["risk_level"] = json!("normal");
    f["file_size"] = json!(257 * MB);
    assert_eq!(kind(&f), None);
    Ok(())
}
#[test]
fn video_preview() -> Result<()> {
    let Some(path) = std::env::var_os("STUDIO_AVI") else {
        return Ok(());
    };
    let path = std::path::Path::new(&path);
    let (img, secs) = video::decode(path, None)?.unwrap();
    assert_eq!(secs, 2);
    assert_eq!(img.size, [32, 24]);
    assert_eq!(img.pixels[0].r(), 255);
    let (tx, rx) = mpsc::sync_channel(32);
    video::decode(path, Some((tx, egui::Context::default())))?;
    assert!(rx.try_iter().count() > 10);
    Ok(())
}
