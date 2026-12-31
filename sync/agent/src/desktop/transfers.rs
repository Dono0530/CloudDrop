use super::*;
use crate::progress::Sample;
use cloud::size;
use std::time::Instant;

#[derive(Default)]
pub(super) struct Inventory {
    pub group: i64,
    query: String,
    offset: usize,
    rows: Vec<Value>,
    more: bool,
    loaded: bool,
}
impl Inventory {
    pub fn accept(&mut self, v: Value) {
        if v["group"] != self.group {
            return;
        }
        self.offset = v["offset"].as_u64().unwrap_or_default() as usize;
        self.more = v["more"] == true;
        self.rows = v["files"].as_array().cloned().unwrap_or_default();
        self.loaded = true;
    }
}

pub(super) struct Live {
    sample: Sample,
    seen: Instant,
    speed: f64,
    logical_speed: f64,
}
fn duration(seconds: f64) -> String {
    let secs = seconds.ceil() as u64;
    match secs {
        0..=59 => format!("{secs} s"),
        60..=3599 => format!("{} min {:02} s", secs / 60, secs % 60),
        _ => format!("{} h {:02} min", secs / 3600, secs / 60 % 60),
    }
}
fn number(v: &Value) -> i64 {
    v.as_i64()
        .or_else(|| v.as_str()?.parse().ok())
        .unwrap_or_default()
}
pub(super) fn group_size(group: &Value) -> String {
    if group["bytes"].is_null() {
        return "Taille indisponible".to_string();
    }
    let files = number(&group["files"]);
    format!(
        "{files} fichier{}  ·  {}",
        if files > 1 { "s" } else { "" },
        size(number(&group["bytes"]))
    )
}
impl Live {
    fn new(sample: Sample, old: Option<&Self>) -> Self {
        let mut speed = 0.;
        let mut logical_speed = 0.;
        if let Some(old) = old {
            let dt = sample.seconds - old.sample.seconds;
            if dt > 0.001 {
                let weight = if old.speed == 0. {
                    1.
                } else {
                    1. - (-dt / 1.8).exp()
                };
                let smooth = |rate: f64, n: u64| rate * (1. - weight) + weight * n as f64 / dt;
                speed = smooth(old.speed, sample.wire.saturating_sub(old.sample.wire));
                logical_speed = smooth(
                    old.logical_speed,
                    sample.done.saturating_sub(old.sample.done),
                );
            } else {
                speed = old.speed;
                logical_speed = old.logical_speed;
            }
        }
        Self {
            sample,
            seen: Instant::now(),
            speed,
            logical_speed,
        }
    }
    fn fraction(&self) -> f32 {
        (self.sample.done as f64 / self.sample.total.max(1) as f64).min(1.) as f32
    }
    fn elapsed(&self) -> f64 {
        self.sample.seconds
            + if self.sample.finished {
                0.
            } else {
                self.seen.elapsed().as_secs_f64()
            }
    }
    fn rate(&self) -> String {
        let n = if self.sample.finished {
            self.sample.wire as f64 / self.sample.seconds.max(0.001)
        } else if self.seen.elapsed().as_secs() >= 4 {
            0.
        } else if self.speed <= 0. {
            return "Calcul du débit…".into();
        } else {
            self.speed
        };
        format!("{}/s", size(n.round() as i64))
    }
    fn remaining(&self) -> String {
        if self.sample.finished {
            return format!("Durée {}", duration(self.sample.seconds));
        }
        if self.sample.done >= self.sample.total {
            return "Vérification…".into();
        }
        if self.seen.elapsed().as_secs() >= 4 {
            return "En attente de données".into();
        }
        if self.logical_speed <= 0. || self.sample.seconds < 0.5 {
            return "Estimation en cours…".into();
        }
        format!(
            "Reste ≈ {}",
            duration((self.sample.total - self.sample.done) as f64 / self.logical_speed)
        )
    }
    fn direction(&self) -> &'static str {
        if self.sample.upload {
            "↑ Vers le serveur"
        } else {
            "↓ Vers ce PC"
        }
    }
    fn lines(&self, count: usize) -> [String; 3] {
        let prefix = if self.sample.finished {
            "Dernier transfert"
        } else {
            "CloudDrop"
        };
        let more = if count > 1 {
            format!("  (+{})", count - 1)
        } else {
            String::new()
        };
        [
            format!(
                "{prefix}  ·  {}  ·  {} %{more}",
                self.direction(),
                (self.fraction() * 100.).floor() as u32
            ),
            format!(
                "{}   ·   {} / {}",
                self.sample.name,
                size(self.sample.done as i64),
                size(self.sample.total as i64)
            ),
            format!("{}   ·   {}", self.rate(), self.remaining()),
        ]
    }
}
fn short(s: &str, limit: usize) -> String {
    let mut out = String::new();
    let mut n = 0;
    for c in s.chars().filter(|c| !c.is_control()) {
        n += c.len_utf16();
        if n > limit - 1 {
            out.push('…');
            break;
        }
        out.push(c);
    }
    out
}
impl Desktop {
    pub(super) fn transfer_event(&mut self, event: &str) {
        let Ok(sample) = serde_json::from_str::<Sample>(event) else {
            return;
        };
        let id = sample.id;
        let item = Live::new(sample, self.active_files.get(&id));
        if item.sample.finished {
            self.active_files.remove(&id);
            self.recent_file = Some(item);
            self.refresh_sync = true;
        } else {
            self.active_files.insert(id, item);
        }
    }
    pub(super) fn update_tray(&mut self, state: &str) {
        let recent = self.recent_file.as_ref().filter(|f| {
            f.seen.elapsed().as_secs() < 12
                && matches!(state, "À jour" | "Synchronisation en cours…")
        });
        let lines = if let Some(item) = self.active_files.values().next().or(recent) {
            item.lines(self.active_files.len())
        } else {
            [
                "CloudDrop  ·  Synchronisation".into(),
                state.to_string(),
                self.storage_summary(),
            ]
        };
        let key = lines.join("\n");
        if self.last_tip == key {
            return;
        }
        if let Some(tray) = &self.tray {
            let tip = format!(
                "{}\n{}\n{}",
                short(&lines[0], 42),
                short(&lines[1], 37),
                short(&lines[2], 44)
            );
            let _ = tray.set_tooltip(Some(tip));
        }
        if let Some(rows) = &self.tray_status {
            for (row, line) in rows.iter().zip(&lines) {
                row.set_text(short(line, 78).replace('&', "&&"));
            }
        }
        self.last_tip = key;
    }
    fn storage_summary(&self) -> String {
        if self.groups.iter().any(|g| g["bytes"].is_null()) {
            return "Taille indisponible".into();
        }
        let sum = |k: &str| self.groups.iter().map(|g| number(&g[k])).sum::<i64>();
        format!(
            "{}  ·  {} fichier(s)  ·  {} dossier(s)",
            size(sum("bytes")),
            sum("files"),
            self.groups.len()
        )
    }
    pub(super) fn sync_overview(&self, ui: &mut egui::Ui) {
        let accent = theme::primary(ui);
        ui.horizontal_wrapped(|ui|{
            let label=if self.active_files.is_empty(){self.status.clone()}else{format!("{} en cours",self.active_files.len())};
            egui::Frame::new().fill(accent.gamma_multiply(0.11)).corner_radius(15.).inner_margin(8).show(ui,|ui|{
                ui.label(theme::title(label,13.).color(accent));
            });
            ui.label(R::new(self.storage_summary()).color(theme::muted(ui))).on_hover_text("Taille des fichiers sur le serveur avant compression, dossiers partagés inclus. Chaque groupe est compté une seule fois.");
        });
    }
    pub(super) fn live_panel(&self, ui: &mut egui::Ui) {
        let recent = self
            .recent_file
            .as_ref()
            .filter(|v| self.active_files.is_empty() && v.seen.elapsed().as_secs() < 30);
        for item in self.active_files.values().chain(recent) {
            let s = &item.sample;
            let accent = if s.upload {
                theme::primary(ui)
            } else if ui.visuals().dark_mode {
                C::from_rgb(99, 222, 187)
            } else {
                C::from_rgb(0, 116, 94)
            };
            let muted = theme::muted(ui);
            let name = self
                .groups
                .iter()
                .find(|g| g["id"] == s.group)
                .and_then(|g| g["name"].as_str())
                .unwrap_or_default();
            card(ui).inner_margin(18).show(ui, |ui| {
                ui.set_width(ui.available_width());
                ui.horizontal_wrapped(|ui| {
                    ui.label(theme::title(item.direction(), 14.).color(accent));
                    ui.label(R::new(name).color(muted));
                    if s.finished {
                        ui.label(R::new("Dernier transfert").color(muted));
                    }
                });
                ui.horizontal(|ui| {
                    let width = (ui.available_width() - 88.).max(80.);
                    ui.add_sized(
                        [width, 26.],
                        egui::Label::new(theme::title(&s.name, 18.)).truncate(),
                    )
                    .on_hover_text(&s.name);
                    ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                        ui.label(
                            theme::title(
                                format!("{} %", (item.fraction() * 100.).floor() as u32),
                                19.,
                            )
                            .color(accent),
                        );
                    });
                });
                ui.add(
                    egui::ProgressBar::new(item.fraction())
                        .desired_height(8.)
                        .fill(accent),
                );
                ui.add_space(5.);
                let metrics = [
                    (
                        "Progression",
                        format!("{} / {}", size(s.done as i64), size(s.total as i64)),
                    ),
                    (
                        if s.finished {
                            "Débit moyen"
                        } else {
                            "Débit réseau"
                        },
                        item.rate(),
                    ),
                    ("Temps", item.remaining()),
                    ("Données réseau", size(s.wire as i64)),
                ];
                let cols = if ui.available_width() > 760. { 4 } else { 2 };
                for pair in metrics.chunks(cols) {
                    ui.columns(cols, |cells| {
                        for (cell, (label, value)) in cells.iter_mut().zip(pair) {
                            cell.label(R::new(*label).color(muted).size(12.));
                            cell.label(theme::title(value, 14.));
                        }
                    });
                }
                if !s.finished {
                    ui.label(
                        R::new(format!("Temps écoulé · {}", duration(item.elapsed())))
                            .size(12.)
                            .color(muted),
                    );
                }
            });
            ui.add_space(8.);
        }
    }
    pub(super) fn query_files(&mut self, offset: usize) {
        self.inventory.loaded = false;
        self.inventory.rows.clear();
        self.request(
            "syncFiles",
            json!({"id":self.inventory.group,"offset":offset,"name":self.inventory.query.trim()}),
        );
    }
    pub(super) fn inventory_ui(&mut self, ui: &mut egui::Ui) {
        let Some(g) = self.groups.iter().find(|g| g["id"] == self.inventory.group) else {
            self.inventory = Default::default();
            return;
        };
        let title = g["name"].as_str().unwrap_or_default().to_owned();
        let stats = group_size(g);
        card(ui).inner_margin(18).show(ui, |ui| {
            ui.set_width(ui.available_width());
            ui.horizontal_wrapped(|ui| {
                if button(ui, "← Dossiers", false) {
                    self.inventory = Default::default();
                }
                ui.label(theme::title(&title, 19.));
                ui.label(R::new(stats).color(theme::muted(ui)));
            });
            if self.inventory.group == 0 {
                return;
            }
            ui.horizontal_wrapped(|ui| {
                let input = ui.add(
                    egui::TextEdit::singleline(&mut self.inventory.query)
                        .hint_text("Rechercher un fichier ou un sous-dossier…")
                        .char_limit(125)
                        .margin(10.)
                        .desired_width((ui.available_width() - 180.).max(140.)),
                );
                if button(ui, "Rechercher", true)
                    || (input.lost_focus() && ui.input(|i| i.key_pressed(egui::Key::Enter)))
                {
                    self.query_files(0);
                }
            });
            if !self.inventory.loaded {
                if self.busy {
                    ui.spinner();
                } else if button(ui, "Réessayer", false) {
                    self.query_files(0);
                }
                return;
            }
            if self.inventory.rows.is_empty() {
                ui.label("Aucun fichier à afficher.");
            }
            for f in &self.inventory.rows {
                let path = f["path"].as_str().unwrap_or_default();
                let (folder, file) = path.rsplit_once('/').unwrap_or(("", path));
                ui.separator();
                ui.horizontal(|ui| {
                    ui.label(R::new("\u{f38a}").size(21.).color(theme::primary(ui)));
                    let width = (ui.available_width() - 245.).max(100.);
                    ui.vertical(|ui| {
                        ui.set_width(width);
                        ui.add(egui::Label::new(theme::title(file, 14.)).truncate())
                            .on_hover_text(path);
                        if !folder.is_empty() {
                            ui.add(
                                egui::Label::new(R::new(folder).size(12.).color(theme::muted(ui)))
                                    .truncate(),
                            )
                            .on_hover_text(folder);
                        }
                    });
                    ui.add_sized([90., 30.], egui::Label::new(size(number(&f["bytes"]))));
                    ui.label(
                        R::new(f["date"].as_str().unwrap_or_default())
                            .color(theme::muted(ui))
                            .size(12.),
                    );
                });
            }
            ui.horizontal_wrapped(|ui| {
                let offset = self.inventory.offset;
                if offset > 0 && button(ui, "Précédent", false) {
                    self.query_files(offset.saturating_sub(50));
                }
                if self.inventory.more && button(ui, "Suivant", false) {
                    self.query_files(offset + 50);
                }
            });
        });
    }
}
#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn bounded_windows_tooltip() {
        assert!(short(&"📂".repeat(90), 37).encode_utf16().count() <= 37);
        assert_eq!(duration(65.), "1 min 05 s");
    }
}
