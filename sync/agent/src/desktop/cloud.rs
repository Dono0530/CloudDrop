use super::*;
use tokio::io::{AsyncReadExt, AsyncWriteExt};

#[derive(Default)]
pub(super) struct Cloud {
    pub tab: usize,
    data: Value,
    key: String,
    scope: String,
    days: i32,
    path: Vec<(i64, String)>,
    offset: usize,
    search: String,
    action: String,
    target: i64,
    label: String,
    name: String,
    write: bool,
    password: String,
    remove: bool,
    hours: i32,
    limit: i32,
    dest: i64,
    link: String,
    logs: Value,
    preview: String,
    pub picture: Option<egui::TextureHandle>,
}
fn text<'a>(v: &'a Value, k: &str) -> &'a str {
    v[k].as_str().unwrap_or("—")
}
fn rows(v: &Value, k: &str) -> Vec<Value> {
    v[k].as_array().cloned().unwrap_or_default()
}
fn num(v: &Value, k: &str) -> i64 {
    v[k].as_i64()
        .or_else(|| v[k].as_str()?.parse().ok())
        .unwrap_or_default()
}
fn size(n: i64) -> String {
    if n < 1024 {
        format!("{n} o")
    } else if n < 1048576 {
        format!("{:.1} Kio", n as f64 / 1024.)
    } else if n < 1073741824 {
        format!("{:.1} Mio", n as f64 / 1048576.)
    } else {
        format!("{:.2} Gio", n as f64 / 1073741824.)
    }
}
fn link(token: &str) -> String {
    format!("{SITE}/partage?token={token}")
}
fn random() -> String {
    format!("{:x}", Sha256::digest(rand::random::<[u8; 32]>()))
}
fn endpoint() -> String {
    format!("{SITE}/php/desktop.php")
}
async fn checked(r: reqwest::Response) -> Result<Value> {
    let status = r.status();
    let body = r.json::<Value>().await?;
    ensure!(
        status.is_success() && body["success"] != false,
        "{}",
        body["error"].as_str().unwrap_or("Transfert refusé")
    );
    Ok(body)
}
impl Desktop {
    fn folder(&self) -> i64 {
        self.cloud.path.last().map_or(0, |p| p.0)
    }
    fn refresh(&mut self) {
        match self.cloud.tab {
            1 => self.request(
                "cloud",
                json!({"folder":self.folder(),"name":self.cloud.search,"offset":self.cloud.offset}),
            ),
            2 => self.request("shares", json!({})),
            3 => self.request("account", json!({})),
            4 => {}
            _ => self.request("list", json!({})),
        }
    }
    pub(super) fn cloud_response(&mut self, op: &str, v: Value) {
        self.cloud.action.clear();
        self.cloud.password.clear();
        match op {
            "cloud" | "shares" | "account" => {
                if op == "account" {
                    self.appearance = text(&v["profile"], "ui_style").to_owned();
                }
                self.cloud.data = v;
                if op == "cloud" && std::mem::take(&mut self.import_after_list) {
                    self.upload();
                }
            }
            "logs" => self.cloud.logs = v,
            "preview" => {
                self.notice.clear();
                self.cloud.preview = text(&v, "text").into();
            }
            "deleteGroup" => {
                self.cloud.tab = 0;
                self.request("list", json!({}));
            }
            "download" => self.notice = "Fichier enregistré".into(),
            "newKey" => self.cloud.key = text(&v, "key").into(),
            "pseudo" => {
                self.account = text(&v, "pseudo").into();
                self.refresh();
            }
            "share" => self.cloud.link = link(text(&v, "token")),
            _ => {
                self.refresh();
                self.notice = "Opération terminée".into();
            }
        }
    }
    pub(super) fn navigation(&mut self, ui: &mut egui::Ui) {
        for (i, name) in [
            (1, "\u{f3d8}    Mes fichiers"),
            (2, "\u{f470}    Partages"),
            (4, "\u{f1d6}    Transfert direct"),
            (0, "\u{f130}    Synchronisation"),
            (3, "\u{f4d7}    Mon compte"),
        ] {
            let active = self.cloud.tab == i;
            let color = theme::primary(ui);
            let label = R::new(name).size(15.).color(if active {
                color
            } else {
                ui.visuals().text_color()
            });
            if ui
                .add(
                    egui::Button::new(label)
                        .wrap_mode(egui::TextWrapMode::Extend)
                        .min_size(egui::vec2(188., 44.))
                        .fill(if active {
                            color.gamma_multiply(0.14)
                        } else {
                            C::TRANSPARENT
                        })
                        .stroke(egui::Stroke::NONE)
                        .corner_radius(11.),
                )
                .clicked()
            {
                self.cloud = Cloud {
                    tab: i,
                    ..Default::default()
                };
                self.refresh();
            }
        }
        ui.separator();
        if button(ui, "\u{f297}  Importer", true) {
            self.cloud = Cloud {
                tab: 1,
                ..Default::default()
            };
            self.import_after_list = true;
            self.refresh();
        }
    }
    fn action(&mut self, op: &str, id: i64, name: &str) {
        self.cloud.action = op.into();
        self.cloud.target = id;
        self.cloud.label = name.into();
        self.cloud.name = if op == "rename" {
            name.into()
        } else {
            String::new()
        };
        self.cloud.hours = 24;
        self.cloud.limit = 0;
        self.cloud.password.clear();
        self.cloud.write = false;
        self.cloud.remove = false;
        self.cloud.dest = 0;
        self.cloud.logs = Value::Null;
        self.cloud.link.clear();
        self.notice.clear();
    }
    fn dialog(&mut self, ui: &mut egui::Ui) {
        let c = &mut self.cloud;
        let op = c.action.clone();
        let title = match op.as_str() {
            "removeAvatar" => "Supprimer la photo du profil ?",
            "deleteGroup" => "Supprimer le groupe et son historique pour tous les PC ?",
            "refreshGroup" => "Remettre tous les fichiers en attente sur les PC liés ?",
            "pseudo" => "Modifier le pseudo",
            "newKey" => "Créer une clé API",
            "rename" => "Renommer",
            "move" => "Déplacer vers",
            "share" => "Créer un lien",
            "folder" => "Nouveau dossier",
            "shareFolder" => "Inviter un utilisateur",
            "permission" => "Droits du dossier",
            "settings" => "Protection du lien",
            "expiry" => "Prolonger le lien",
            "unshare" => "Retirer cet accès ?",
            "leave" => "Quitter le dossier ?",
            "forget" => "Révoquer cet appareil ?",
            "revokeKey" => "Révoquer la clé ?",
            "revoke" => "Désactiver le lien ?",
            "download" => "Fichier à risque. Enregistrer uniquement si vous connaissez la source.",
            "deleteFolder" => "Supprimer ce dossier ?",
            "delete" => "Supprimer ce fichier ?",
            _ => "Confirmer",
        };
        ui.heading(title);
        ui.label(&c.label);
        match op.as_str() {
            "newKey" | "pseudo" | "rename" | "folder" | "shareFolder" => {
                ui.add(
                    egui::TextEdit::singleline(&mut c.name).hint_text(if op == "shareFolder" {
                        "Pseudo"
                    } else {
                        "Nom"
                    }),
                );
            }
            "move" => {
                ui.radio_value(&mut c.dest, 0, "Racine");
                for f in rows(&c.data, "targets") {
                    ui.radio_value(&mut c.dest, num(&f, "id"), text(&f, "name"));
                }
            }
            _ => {}
        }
        if op == "newKey" {
            ui.horizontal_wrapped(|ui| {
                for (k, label) in [
                    ("upload", "Envoi"),
                    ("download", "Lecture"),
                    ("both", "Les deux"),
                ] {
                    ui.radio_value(&mut c.scope, k.into(), label);
                }
            });
            ui.horizontal_wrapped(|ui| {
                for days in [7, 30, 90, 365] {
                    ui.radio_value(&mut c.days, days, format!("{days} jours"));
                }
            });
        }
        if matches!(op.as_str(), "permission" | "shareFolder") {
            ui.checkbox(&mut c.write, "Autoriser les modifications");
        }
        if matches!(op.as_str(), "share" | "expiry") {
            ui.horizontal_wrapped(|ui| {
                for (h, label) in [
                    (1, "1 heure"),
                    (24, "24 heures"),
                    (168, "7 jours"),
                    (720, "30 jours"),
                ] {
                    ui.radio_value(&mut c.hours, h, label);
                }
            });
        }
        if matches!(op.as_str(), "share" | "settings") {
            ui.add(
                egui::TextEdit::singleline(&mut c.password)
                    .password(true)
                    .hint_text("Mot de passe facultatif • 8 caractères minimum"),
            );
            if op == "settings" {
                ui.checkbox(&mut c.remove, "Retirer le mot de passe");
            }
            ui.label("Téléchargements autorisés");
            ui.horizontal_wrapped(|ui| {
                for n in [0, 1, 5, 10, 25, 50, 100] {
                    ui.radio_value(
                        &mut c.limit,
                        n,
                        if n == 0 {
                            "Illimité".into()
                        } else {
                            n.to_string()
                        },
                    );
                }
            });
        }
        if button(ui, "Confirmer", true) {
            if op == "download" {
                let file = rows(&c.data, "files")
                    .into_iter()
                    .find(|f| num(f, "id") == c.target);
                c.action.clear();
                if let Some(f) = file {
                    self.download(&f, false);
                }
                return;
            }
            let body = json!({"scope":c.scope,"days":c.days,"name":c.name,"id":c.target,"hours":c.hours,"password":c.password,"remove":c.remove,"limit":c.limit,"write":c.write,
 "folder":if op=="move"{c.dest}else{self.folder()}});
            self.request(&op, body);
        } else if theme::action(ui, "Annuler").clicked() {
            c.action.clear();
            c.password.clear();
        }
    }
    pub(super) fn cloud_ui(&mut self, ui: &mut egui::Ui) {
        egui::ScrollArea::vertical()
            .max_height((ui.available_height() - 76.).max(120.))
            .show(ui, |ui| {
                if !self.cloud.action.is_empty() {
                    card(ui).show(ui, |ui| self.dialog(ui));
                    return;
                }
                if let Some(texture) = self.cloud.picture.clone() {
                    if button(ui, "Fermer l’aperçu", false) {
                        self.cloud.picture = None;
                    }
                    ui.add(egui::Image::new(&texture).max_width(ui.available_width()));
                    return;
                }
                if !self.cloud.preview.is_empty() {
                    if button(ui, "Fermer l’aperçu", false) {
                        self.cloud.preview.clear();
                    }
                    ui.monospace(&self.cloud.preview);
                    return;
                }
                if !self.cloud.link.is_empty() {
                    ui.horizontal_wrapped(|ui| {
                        ui.label("Lien créé");
                        if button(ui, "Copier le lien", true) {
                            ui.ctx().copy_text(self.cloud.link.clone());
                            self.notice = "Lien copié".into();
                        }
                        if theme::action(ui, "Fermer").clicked() {
                            self.cloud.link.clear();
                        }
                    });
                }
                if self.cloud.data.is_null() {
                    if ui.button("Réessayer").clicked() {
                        self.refresh();
                    }
                    return;
                }
                match self.cloud.tab {
                    1 => self.files(ui),
                    2 => self.shares(ui),
                    _ => self.account_ui(ui),
                }
            });
    }
    fn files(&mut self, ui: &mut egui::Ui) {
        let stats = &self.cloud.data["stats"];
        ui.label(
            R::new(format!(
                "{} fichiers    •    {} utilisés    •    Quota {}",
                num(stats, "total_uploads"),
                size(num(stats, "total_size")),
                match num(&self.cloud.data, "quota") {
                    0 => "illimité".into(),
                    n => size(n),
                }
            ))
            .color(theme::muted(ui)),
        );
        ui.horizontal_wrapped(|ui| {
            if button(ui, "Importer", true) {
                self.upload();
            }
            if button(ui, "Nouveau dossier", false) {
                self.action("folder", 0, "");
            }
        });
        let submit = egui::Frame::new()
            .fill(ui.visuals().extreme_bg_color)
            .stroke(ui.visuals().window_stroke)
            .corner_radius(14.)
            .inner_margin(6)
            .show(ui, |ui| {
                ui.horizontal(|ui| {
                    ui.label(R::new("\u{f52a}").color(theme::primary(ui)));
                    let width = (ui.available_width() - 140.).max(80.);
                    let search = ui.add(
                        egui::TextEdit::singleline(&mut self.cloud.search)
                            .desired_width(width)
                            .margin(8.)
                            .hint_text("Rechercher partout"),
                    );
                    theme::action(ui, "Rechercher").clicked()
                        || search.lost_focus() && ui.input(|i| i.key_pressed(egui::Key::Enter))
                })
                .inner
            })
            .inner;
        ui.horizontal_wrapped(|ui| {
            if submit {
                self.cloud.offset = 0;
                self.refresh();
            }
            if theme::action(ui, "Actualiser").clicked() {
                self.refresh();
            }
        });
        ui.horizontal_wrapped(|ui| {
            if theme::action(ui, "Mes fichiers").clicked() {
                self.cloud.path.clear();
                self.cloud.search.clear();
                self.cloud.offset = 0;
                self.refresh();
            }
            for (idx, (_, name)) in self.cloud.path.clone().iter().enumerate() {
                ui.label("/");
                if theme::action(ui, name).clicked() {
                    self.cloud.path.truncate(idx + 1);
                    self.cloud.search.clear();
                    self.cloud.offset = 0;
                    self.refresh();
                }
            }
        });
        let folders = rows(&self.cloud.data, "folders");
        let files = rows(&self.cloud.data, "files");
        if files.is_empty() && (folders.is_empty() || !self.cloud.search.is_empty()) {
            ui.label("Aucun fichier à afficher.");
        }
        if self.cloud.search.is_empty() {
            for f in folders {
                let id = num(&f, "id");
                let name = text(&f, "name");
                ui.horizontal_wrapped(|ui| {
                    if ui.button(format!("Dossier   /   {name}")).clicked() {
                        self.cloud.path.push((id, name.into()));
                        self.cloud.offset = 0;
                        self.refresh();
                    }
                    if theme::action(ui, "Inviter").clicked() {
                        self.action("shareFolder", id, name);
                    }
                    if theme::action(ui, "Supprimer").clicked() {
                        self.action("deleteFolder", id, name);
                    }
                });
            }
        }
        for f in files.iter().take(100) {
            let id = num(f, "id");
            let name = text(f, "original_name");
            ui.separator();
            ui.strong(name);
            ui.label(
                R::new(format!(
                    "{}   •   {}   •   {}",
                    size(num(f, "file_size")),
                    text(f, "uploader_name"),
                    text(f, "uploaded_at")
                ))
                .color(theme::muted(ui)),
            );
            ui.horizontal_wrapped(|ui| {
                if ui.button("Télécharger").clicked() {
                    if f["risk_level"] == "elevated" {
                        self.action("download", id, name);
                    } else {
                        self.download(f, false);
                    }
                }
                if num(f, "file_size") <= 8388608
                    && f["risk_level"] != "elevated"
                    && theme::action(ui, "Aperçu").clicked()
                {
                    self.download(f, true);
                }
                for (op, label) in [
                    ("share", "Partager"),
                    ("rename", "Renommer"),
                    ("move", "Déplacer"),
                    ("delete", "Supprimer"),
                ] {
                    if theme::action(ui, label).clicked() {
                        self.action(op, id, name);
                    }
                }
                if let Some(hash) = f["sha256"].as_str() {
                    if theme::action(ui, "Copier SHA-256").clicked() {
                        ui.ctx().copy_text(hash.into());
                    }
                }
            });
        }
        if self.cloud.offset > 0 && ui.button("Précédent").clicked() {
            self.cloud.offset -= 100;
            self.refresh();
        }
        if files.len() > 100 && ui.button("Suivant").clicked() {
            self.cloud.offset += 100;
            self.refresh();
        }
    }
    fn shares(&mut self, ui: &mut egui::Ui) {
        ui.heading("Liens de partage");
        for l in rows(&self.cloud.logs, "logs") {
            ui.label(format!(
                "{}  •  {}  •  {}",
                text(&l, "accessed_at"),
                text(&l, "access_type"),
                text(&l, "ip_address")
            ));
        }
        for l in rows(&self.cloud.data, "links") {
            let id = num(&l, "id");
            let name = text(&l, "original_name");
            ui.separator();
            ui.strong(name);
            ui.label(format!(
                "Expiration {} UTC   •   {} téléchargements   •   {}",
                text(&l, "expires_at"),
                num(&l, "download_count"),
                if num(&l, "password_protected") == 1 {
                    "Protégé"
                } else {
                    "Sans mot de passe"
                }
            ));
            ui.horizontal_wrapped(|ui| {
                if ui.button("Copier le lien").clicked() {
                    ui.ctx().copy_text(link(text(&l, "token")));
                    self.notice = "Lien copié".into();
                }
                if theme::action(ui, "Historique").clicked() {
                    self.request("logs", json!({"id":id}));
                }
                for (op, label) in [
                    ("settings", "Protection"),
                    ("expiry", "Durée"),
                    ("revoke", "Révoquer"),
                ] {
                    if theme::action(ui, label).clicked() {
                        self.action(op, id, name);
                        self.cloud.limit = num(&l, "download_limit") as i32;
                    }
                }
            });
        }
        ui.add_space(18.);
        ui.heading("Dossiers partagés");
        for f in rows(&self.cloud.data, "shared") {
            let name = text(&f, "folder_name");
            let id = num(&f, "id");
            ui.label(format!(
                "{}   •   {} → {}   •   {}",
                name,
                text(&f, "owner_name"),
                text(&f, "recipient_name"),
                if f["permission"] == "write" {
                    "Écriture"
                } else {
                    "Lecture"
                }
            ));
            if f["owner_name"] == self.account {
                if theme::action(ui, "Modifier les droits").clicked() {
                    self.action("permission", id, name);
                    self.cloud.write = f["permission"] == "write";
                }
                if theme::action(ui, "Retirer l’accès").clicked() {
                    self.action("unshare", id, name);
                }
            } else if theme::action(ui, "Quitter le dossier").clicked() {
                self.action("leave", id, name);
            }
        }
    }
    fn account_ui(&mut self, ui: &mut egui::Ui) {
        ui.heading(&self.account);
        ui.horizontal_wrapped(|ui| {
            if ui.button("Photo de profil").clicked() {
                if let Some(path) = rfd::FileDialog::new()
                    .add_filter("Image", &["jpg", "jpeg", "png", "webp"])
                    .pick_file()
                {
                    let tx = self.tx.clone();
                    let req = self
                        .client
                        .post(endpoint())
                        .header("X-Desktop-Token", &self.profile.secret)
                        .header("X-Desktop-Avatar", "1");
                    self.busy = true;
                    self.rt.spawn(async move {
                        let res = async {
                            let mut bytes = Vec::new();
                            tokio::fs::File::open(path)
                                .await?
                                .take(2097153)
                                .read_to_end(&mut bytes)
                                .await?;
                            ensure!(bytes.len() <= 2097152, "La photo dépasse 2 Mio");
                            checked(req.body(bytes).send().await?).await
                        }
                        .await;
                        let _ = tx.send(Event::Response("avatar".into(), res));
                    });
                }
            }
            if theme::action(ui, "Retirer la photo").clicked() {
                self.action("removeAvatar", 0, "");
            }
            if ui
                .button("Sécurité et connexion dans le navigateur")
                .clicked()
            {
                let _ = webbrowser::open(&format!("{SITE}/profil"));
            }
        });
        ui.label(text(&self.cloud.data["profile"], "email"));
        ui.horizontal_wrapped(|ui| {
            if ui.button("Modifier le pseudo").clicked() {
                self.action("pseudo", 0, "");
                self.cloud.name = self.account.clone();
            }
            if ui.button("Créer une clé API").clicked() {
                self.action("newKey", 0, "");
                self.cloud.scope = "upload".into();
                self.cloud.days = 30;
            }
        });
        if !self.cloud.key.is_empty() {
            ui.label("Copiez cette clé avant de quitter cet écran.");
            if ui.button("Copier la clé puis la masquer").clicked() {
                ui.ctx().copy_text(std::mem::take(&mut self.cloud.key));
                self.refresh();
            }
        }
        ui.horizontal_wrapped(|ui| {
            ui.label("Apparence de CloudDrop");
            for name in ["liquid", "graphite", "minimal"] {
                if ui
                    .selectable_label(self.cloud.data["profile"]["ui_style"] == name, name)
                    .clicked()
                {
                    self.request("appearance", json!({"name":name}));
                }
            }
        });
        let mut enabled = !self.profile.manual_start;
        if ui
            .checkbox(
                &mut enabled,
                "Lancer CloudDrop à l’ouverture de ma session Windows",
            )
            .changed()
        {
            match windows::startup(enabled) {
                Ok(()) => {
                    self.profile.manual_start = !enabled;
                    if let Err(e) = self.save() {
                        self.notice = e.to_string();
                    }
                }
                Err(e) => self.notice = e.to_string(),
            }
        }
        ui.label("Fermer la fenêtre laisse la synchronisation active. Pour quitter, utilisez l’icône près de l’horloge.");
        for (key, title, field, op) in [
            ("devices", "Appareils", "name", "forget"),
            ("keys", "Clés API", "label", "revokeKey"),
        ] {
            ui.separator();
            ui.heading(title);
            for d in rows(&self.cloud.data, key) {
                ui.horizontal_wrapped(|ui| {
                    let name = text(&d, field);
                    let id = num(&d, "id");
                    ui.strong(name);
                    if key == "devices" {
                        ui.label(text(&d, "last_seen"));
                    } else {
                        ui.label(text(&d, "scope"));
                        ui.label(text(&d, "expires_at"));
                    }
                    if key == "devices" && self.device == id {
                        ui.label("Ce PC");
                    } else if theme::action(ui, "Révoquer").clicked() {
                        self.action(op, id, name);
                    }
                });
            }
        }
        ui.separator();
        ui.heading("Groupes de synchronisation");
        for group in rows(&self.cloud.data, "groups") {
            let name = text(&group, "name");
            let id = num(&group, "id");
            ui.horizontal_wrapped(|ui| {
                ui.strong(name);
                ui.label(format!("{} fichiers", num(&group, "files")));
                if theme::action(ui, "Relancer").clicked() {
                    self.action("refreshGroup", id, name);
                }
                if theme::action(ui, "Supprimer").clicked() {
                    self.action("deleteGroup", id, name);
                }
            });
        }
        ui.heading("Activité récente");
        for a in rows(&self.cloud.data, "activity") {
            ui.label(format!(
                "{}   •   {}   •   {}   {}",
                text(&a, "created_at"),
                text(&a, "pseudo"),
                text(&a, "action"),
                text(&a, "details")
            ));
        }
    }
    fn upload(&mut self) {
        let Some(paths) = rfd::FileDialog::new().pick_files() else {
            return;
        };
        let folder = self.folder();
        let chunk = num(&self.cloud.data, "chunk") as usize;
        if !(1..=32 * 1024 * 1024).contains(&chunk) {
            self.notice = "Taille de bloc incorrecte".into();
            return;
        }
        let client = self.client.clone();
        let tx = self.tx.clone();
        let secret = self.profile.secret.clone();
        self.busy = true;
        self.rt.spawn(async move {
            let res = async {
                for path in paths {
                    let name = path.file_name().unwrap().to_string_lossy();
                    let encoded: String = name.bytes().map(|b| format!("%{b:02X}")).collect();
                    let mut file = tokio::fs::File::open(&path).await?;
                    let len = file.metadata().await?.len();
                    ensure!(len > 0, "Fichier vide");
                    let count = len.div_ceil(chunk as u64);
                    let transfer = random();
                    for i in 0..count {
                        let _ = tx.send(Event::Progress(format!(
                            "{name}   •   bloc {} / {count}",
                            i + 1
                        )));
                        let mut buf = vec![0; (len - i * chunk as u64).min(chunk as u64) as usize];
                        file.read_exact(&mut buf).await?;
                        let hash = format!("{:x}", Sha256::digest(&buf));
                        let req = client
                            .post(endpoint())
                            .timeout(Duration::from_secs(180))
                            .header("X-Desktop-Token", &secret)
                            .header("X-File-Name", &encoded)
                            .header("X-File-Size", len)
                            .header("X-Transfer-Id", &transfer)
                            .header("X-Chunk-Index", i)
                            .header("X-Total-Chunks", count)
                            .header("X-Chunk-Sha256", hash)
                            .header("X-Folder-Id", folder.to_string())
                            .body(buf);
                        let r = match req.try_clone().unwrap().send().await {
                            Ok(r) => r,
                            Err(_) => req.send().await?,
                        };
                        checked(r).await?;
                        let _ = tx.send(Event::UploadProgress((i + 1) as f32 / count as f32));
                    }
                    let _ = tx.send(Event::Progress(format!("Finalisation de {name}…")));
                    for n in 0..300 {
                        tokio::time::sleep(Duration::from_secs(2)).await;
                        let result = checked(
                            client
                                .post(endpoint())
                                .json(&json!({"op":"progress","secret":secret,"transfer":transfer}))
                                .send()
                                .await?,
                        )
                        .await?;
                        if result["complete"] == true {
                            break;
                        }
                        ensure!(
                            result["state"] != "cancelled" && result["state"] != "failed",
                            "Import interrompu"
                        );
                        ensure!(
                            n < 299,
                            "Finalisation en cours sur le serveur. Actualisez plus tard."
                        );
                    }
                }
                Ok(json!({}))
            }
            .await;
            let _ = tx.send(Event::Response("upload".into(), res));
        });
    }
    fn download(&mut self, f: &Value, preview: bool) {
        let name = text(f, "original_name")
            .rsplit(['/', '\\'])
            .next()
            .unwrap_or("fichier");
        let dest = if !preview {
            let Some(path) = rfd::FileDialog::new().set_file_name(name).save_file() else {
                return;
            };
            Some(path)
        } else {
            None
        };
        let size = num(f, "file_size");
        let hash = text(f, "sha256").to_owned();
        let tx = self.tx.clone();
        let req=self.client.post(endpoint()).timeout(Duration::from_secs(3600)).json(&json!({"secret":self.profile.secret,"op":"download","id":num(f,"id"),"confirmed":!preview}));
        self.busy = true;
        self.notice = "Téléchargement…".into();
        self.rt.spawn(async move{
 let res=async{
 let mut r=req.send().await?;
 ensure!(r.status()==200,"Téléchargement indisponible");
 let mut target=if let Some(path)=&dest {Some(tempfile::NamedTempFile::new_in(path.parent().unwrap())?)}else{None};
 let mut file=target.as_mut().map(|t|t.reopen().map(tokio::fs::File::from_std)).transpose()?;
 let mut bytes=vec![];let mut digest=Sha256::new();let mut total=0;
 while let Some(block)=r.chunk().await?{
 total+=block.len() as i64;ensure!(total<=size&&(!preview||total<=8388608),"Taille inattendue");
 digest.update(&block);if let Some(file)=&mut file{file.write_all(&block).await?;}else{bytes.extend_from_slice(&block);}
 }
 ensure!(total==size&&(hash.len()!=64||format!("{:x}",digest.finalize())==hash),"Contrôle d’intégrité échoué");
 if let (Some(mut file),Some(temp),Some(path))=(file,target,dest){file.flush().await?;drop(file);temp.persist(path)?;}
 if preview&&image::guess_format(&bytes).is_ok(){
    let picture=tokio::task::spawn_blocking(move||->Result<_>{
        let mut reader=image::ImageReader::new(std::io::Cursor::new(bytes)).with_guessed_format()?;
        let mut limits=image::Limits::default();limits.max_image_width=Some(8192);limits.max_image_height=Some(8192);limits.max_alloc=Some(96*1024*1024);
        reader.limits(limits);
        let img=reader.decode()?.thumbnail(1400,1000).to_rgba8();
        Ok(egui::ColorImage::from_rgba_unmultiplied([img.width() as usize,img.height() as usize],img.as_raw()))
    }).await??;
    let _=tx.send(Event::Picture(picture));return Ok(Value::Null)
 }
 ensure!(bytes.len()<=1048576,"Aperçu texte limité à 1 Mio");
 Ok(json!({"text":String::from_utf8(bytes).map_err(|_|anyhow::anyhow!("Aperçu réservé aux images et textes UTF-8"))?}))
 }.await;
 if matches!(res,Ok(Value::Null)){return;}
 let _=tx.send(Event::Response(if preview{"preview"}else{"download"}.into(),res));
 });
    }
}
