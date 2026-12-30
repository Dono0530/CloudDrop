use super::*;

#[derive(Default)]
pub(super) struct Picker {
    pub name: String,
    choices: Vec<String>,
    cursor: Option<usize>,
    message: Option<&'static str>,
    pending: Option<(
        tokio::task::JoinHandle<()>,
        mpsc::Receiver<Option<Vec<String>>>,
    )>,
}
impl Drop for Picker {
    fn drop(&mut self) {
        self.dismiss();
    }
}
impl Picker {
    fn dismiss(&mut self) {
        if let Some((task, _)) = self.pending.take() {
            task.abort();
        }
        self.choices.clear();
        self.cursor = None;
        self.message = None;
    }
    fn choose(&mut self, i: usize) {
        if let Some(name) = self.choices.get(i) {
            self.name = name.clone();
            self.dismiss();
        }
    }
    fn search(&mut self, app: &Desktop, ctx: egui::Context) {
        self.dismiss();
        let q = self.name.trim().to_owned();
        if q.chars().count() < 2 || q.contains('@') {
            return;
        }
        let req = app
            .client
            .post(format!("{SITE}/php/desktop.php"))
            .json(&json!({"op":"suggest","name":q,"secret":app.profile.secret}))
            .timeout(Duration::from_secs(8));
        // A fresh channel per query prevents late replies overwriting a newer selection.
        let (tx, rx) = mpsc::channel();
        let task = app.rt.spawn(async move {
            tokio::time::sleep(Duration::from_millis(250)).await;
            let response = async {
                let data = req
                    .send()
                    .await
                    .ok()?
                    .error_for_status()
                    .ok()?
                    .json::<Value>()
                    .await
                    .ok()?;
                serde_json::from_value::<Vec<String>>(data["names"].clone()).ok()
            }
            .await;
            let _ = tx.send(response);
            ctx.request_repaint();
        });
        self.pending = Some((task, rx));
    }
    pub fn show(&mut self, app: &Desktop, ui: &mut egui::Ui, mail: bool) {
        let w = ui.available_width().min(440.);
        let input = ui.add(
            egui::TextEdit::singleline(&mut self.name)
                .hint_text(if mail {
                    "Pseudo ou e-mail"
                } else {
                    "Rechercher un pseudo…"
                })
                .desired_width((w - 24.).max(80.))
                .margin(11.),
        );
        if input.changed() {
            self.search(app, ui.ctx().clone());
        }
        if let Some((_, rx)) = &self.pending {
            if let Ok(result) = rx.try_recv() {
                self.pending = None;
                match result {
                    Some(names) if names.is_empty() => self.message = Some("Aucun compte trouvé."),
                    Some(names) => self.choices = names,
                    None => {
                        self.message = Some("Recherche indisponible. Saisissez le pseudo complet.")
                    }
                }
            }
        }
        let count = self.choices.len();
        if input.has_focus() || input.lost_focus() {
            if ui.input(|i| i.key_pressed(egui::Key::Escape)) {
                self.dismiss();
            } else if count > 0 {
                if ui.input(|i| i.key_pressed(egui::Key::ArrowDown)) {
                    self.cursor = Some(self.cursor.map_or(0, |i| (i + 1) % count));
                }
                if ui.input(|i| i.key_pressed(egui::Key::ArrowUp)) {
                    self.cursor = Some(self.cursor.map_or(count - 1, |i| (i + count - 1) % count));
                }
                if ui.input(|i| i.key_pressed(egui::Key::Enter)) {
                    self.choose(self.cursor.unwrap_or(0));
                }
            }
        }
        if self.pending.is_some() {
            ui.horizontal(|ui| {
                ui.spinner();
                ui.label("Recherche…");
            });
        } else if let Some(message) = self.message {
            ui.label(R::new(message).color(theme::muted(ui)));
        } else if (!mail || !self.name.is_empty()) && self.name.trim().chars().count() < 2 {
            ui.label(
                R::new("Saisissez au moins deux caractères.")
                    .size(13.)
                    .color(theme::muted(ui)),
            );
        }
        if !self.choices.is_empty() {
            egui::Frame::new()
                .fill(theme::nav_fill(ui.ctx()))
                .stroke(ui.visuals().window_stroke)
                .corner_radius(12.)
                .inner_margin(5)
                .show(ui, |ui| {
                    ui.set_width(w - 12.);
                    ui.spacing_mut().item_spacing.y = 2.;
                    for i in 0..self.choices.len() {
                        let r = ui.add_sized(
                            [w - 12., 34.],
                            egui::Button::new(format!("\u{f4d7}    {}", self.choices[i]))
                                .selected(self.cursor == Some(i)),
                        );
                        if r.clicked() {
                            self.choose(i);
                            break;
                        }
                    }
                });
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn choosing_a_person_dismisses_remaining_results() {
        let mut picker = Picker::default();
        picker.choices = vec!["Alice".into(), "Alix".into()];
        picker.cursor = Some(1);
        picker.choose(1);
        assert_eq!(picker.name, "Alix");
        assert!(picker.choices.is_empty() && picker.cursor.is_none());
    }
}
