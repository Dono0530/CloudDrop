use super::*;
mod media;
use tokio::io::{AsyncReadExt, AsyncWriteExt};

#[derive(Default)]
pub(super) struct Cloud {
    media: media::Media,
    pub tab: usize,
    admin_page: usize,
    duration: i32,
    controls: Value,
    selected: i64,
    data: Value,
    key: String,
    scope: String,
    days: i32,
    path: Vec<(i64, String)>,
    offset: usize,
    search: String,
    sort: usize,
    kind: usize,
    shared: bool,
    filter: usize,
    anchor: Option<&'static str>,
    browse: bool,
    action: String,
    target: i64,
    recipient: people::Picker,
    label: String,
    name: String,
    write: bool,
    password: String,
    next: String,
    repeat: String,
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
pub(super) fn size(n: i64) -> String {
    if n < 1024 {
        format!("{n} o")
    } else if n < 1048576 {
        format!("{:.1} Kio", n as f64 / 1024.)
    } else if n < 1073741824 {
        format!("{:.2} Mo", n as f64 / 1048576.)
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
            1|6|7|8 => self.request(
                "cloud",
                json!({"folder":self.folder(),"name":self.cloud.search,"offset":self.cloud.offset,"sort":self.cloud.sort,"kind":self.cloud.kind,"recent":self.cloud.tab==7,"home":self.cloud.tab==6}),
            ),
            2 => self.request("shares", json!({})),
            9=>self.request("admin",json!({})),
            3 => self.request("account", json!({})),
            4|5 => {}
            _ => self.request("list", json!({})),
        }
    }
    pub(super) fn cloud_response(&mut self, op: &str, v: Value) {
        if op == "account" {
            self.load_photo(&v);
        }
        self.cloud.action.clear();
        self.cloud.password.clear();
        self.cloud.next.clear();
        self.cloud.repeat.clear();
        match op {
            "cloud" | "shares" | "account" | "admin" => {
                if op == "account" {
                    self.appearance = text(&v["profile"], "ui_style").to_owned();
                }
                if op == "cloud" {
                    self.cloud.media = Default::default();
                    self.usage = (num(&v["stats"], "total_size"), num(&v, "quota"));
                }
                if op == "admin" {
                    self.cloud.controls = v["controls"].clone();
                }
                self.cloud.data = v;
                if op == "cloud" && std::mem::take(&mut self.import_after_list) {
                    self.upload();
                }
            }
            "changeEmail" => {
                self.action("confirmEmail", 0, "");
            }
            "logs" => {
                self.cloud.logs = v;
                self.cloud.action = "history".into();
            }
            "preview" => {
                self.notice.clear();
                self.cloud.preview = text(&v, "text").into();
            }
            "deleteGroup" | "leaveGroup" => {
                self.cloud.tab = 0;
                self.request("list", json!({}));
            }
            "download" => self.notice = "Fichier enregistré".into(),
            "newKey" => self.cloud.key = text(&v, "key").into(),
            "pseudo" => {
                self.account = text(&v, "pseudo").into();
                self.refresh();
            }
            "share" => {
                self.cloud.link = link(text(&v, "token"));
            }
            _ => {
                self.refresh();
                self.notice = "Opération terminée".into();
            }
        }
    }
    pub(super) fn storage(&self, ui: &mut egui::Ui) {
        let (used, max) = self.usage;
        ui.label(theme::title(
            if ui.available_width() > 350. {
                "\u{f412}  Stockage de votre compte"
            } else {
                "\u{f412}  Stockage"
            },
            13.,
        ));
        ui.add(
            egui::ProgressBar::new(used as f32 / max.max(1) as f32)
                .desired_width(ui.available_width())
                .desired_height(6.)
                .fill(theme::primary(ui)),
        );
        ui.label(
            R::new(format!(
                "{} sur {}",
                size(used),
                if max > 0 {
                    size(max)
                } else {
                    "illimité".into()
                }
            ))
            .size(12.)
            .color(theme::muted(ui)),
        );
    }
    pub(super) fn switch(&mut self, i: usize) {
        self.cloud = Cloud {
            tab: i,
            ..Default::default()
        };
        self.notice.clear();
        self.refresh();
    }
    pub(super) fn nav_item(&self, ui: &mut egui::Ui, i: usize, icon: &str, label: &str) -> bool {
        let narrow = ui.ctx().screen_rect().width() < 950.;
        let active = self.cloud.tab == i;
        let width = if narrow {
            42.
        } else if i == 99 {
            144.
        } else {
            200.
        };
        let (r, response) = ui.allocate_exact_size(egui::vec2(width, 40.), egui::Sense::click());
        let accent = theme::primary(ui);
        if active || response.hovered() || response.has_focus() {
            ui.painter().rect_filled(
                r,
                10.,
                if active {
                    accent
                } else {
                    accent.gamma_multiply(0.12)
                },
            );
        }
        let color = if active {
            theme::nav_fill(ui.ctx())
        } else {
            ui.visuals().text_color()
        };
        if let Some(texture) = self.photo.as_ref().filter(|_| i == 3) {
            let rect = egui::Rect::from_center_size(
                r.left_center() + egui::vec2(22., 0.),
                egui::vec2(26., 26.),
            );
            egui::Image::new(texture)
                .corner_radius(13.)
                .paint_at(ui, rect);
        } else {
            ui.painter().text(
                r.left_center() + egui::vec2(22., 0.),
                egui::Align2::CENTER_CENTER,
                icon,
                egui::FontId::proportional(16.),
                color,
            );
        }
        if !narrow {
            ui.painter().text(
                r.left_center() + egui::vec2(47., 0.),
                egui::Align2::LEFT_CENTER,
                label,
                egui::FontId::proportional(14.5),
                color,
            );
        }
        response.on_hover_text(label).clicked()
    }
    pub(super) fn navigation(&mut self, ui: &mut egui::Ui) {
        for (i, glyph, label) in [
            (6, "\u{f425}", "Accueil"),
            (7, "\u{f580}", "Tableau de bord"),
            (1, "\u{f3d8}", "Mes fichiers"),
            (2, "\u{f470}", "Partages"),
            (8, "\u{f297}", "Importer"),
            (4, "\u{f1d6}", "P2P"),
            (0, "\u{f130}", "Synchronisation"),
            (5, "\u{f3e5}", "Paramètres"),
        ] {
            if self.nav_item(ui, i, glyph, label) {
                self.switch(i);
            }
        }
        if self.admin && self.nav_item(ui, 9, "\u{f52e}", "Administration") {
            self.switch(9);
        }
    }
    pub(super) fn action(&mut self, op: &str, id: i64, name: &str) {
        self.cloud.next.clear();
        self.cloud.repeat.clear();
        self.cloud.recipient = Default::default();
        self.cloud.action = op.into();
        self.cloud.target = id;
        self.cloud.label = name.into();
        self.cloud.name = if op == "rename" {
            name.into()
        } else {
            String::new()
        };
        self.cloud.duration = 86400;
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
    pub(super) fn cloud_modal(&mut self, ctx: &egui::Context) {
        if !self.cloud.media.expanded.is_null() {
            self.viewer(ctx);
            return;
        }
        let key = !self.cloud.key.is_empty();
        let link = !self.cloud.link.is_empty();
        if self.cloud.action.is_empty() && !key && !link {
            return;
        }
        let mut close = false;
        let modal=egui::Modal::new(egui::Id::new(("cloud-dialog",&self.cloud.action,key,link))).frame(egui::Frame::window(&ctx.style()).fill(ctx.style().visuals.window_fill).inner_margin(24).corner_radius(14.)).show(ctx,|ui|{
            ui.set_width((ctx.screen_rect().width()-80.).min(480.));
            ui.spacing_mut().item_spacing.y=12.;
            ui.spacing_mut().text_edit_width=(ui.available_width()-32.).max(60.);
            ui.horizontal(|ui|{
                ui.label(theme::title(if key{"Clés API"}else if link||self.cloud.tab==2{"Partage"}else if self.cloud.tab==9{"Administration"}else{"CloudDrop"},14.).color(theme::primary(ui)));
                ui.with_layout(egui::Layout::right_to_left(egui::Align::Center),|ui|{
                    close=theme::icon(ui,"\u{f62a}","Fermer",false);
                });
            });
            egui::ScrollArea::vertical().id_salt((&self.cloud.action,key,link)).auto_shrink([false,true]).max_height((ctx.screen_rect().height()-190.).max(150.)).show(ui,|ui|{
                ui.add_enabled_ui(!self.busy,|ui|{
                    if key||link{
                        ui.label(theme::title(if key{"Clé API créée"}else{"Partager le lien"},24.));
                        ui.label(if key{"Copiez cette clé maintenant. Elle ne sera plus visible après fermeture."}else{&self.cloud.label});
                        let value=if key{&self.cloud.key}else{&self.cloud.link};
                        if link{ui.add(egui::TextEdit::multiline(&mut value.as_str()).desired_rows(3).margin(10.));}
                        if button(ui,if key{"Copier la clé et fermer"}else{"\u{f290}   Copier le lien"},true){
                            ui.ctx().copy_text(value.clone());close=key;
                            self.notice=if key{"Clé copiée"}else{"Lien copié"}.into();
                        }
                    }else{self.dialog(ui);}
                    #[cfg(test)]
                    assert!(ui.min_rect().width()<=481.,"{} {:?}",self.cloud.action,ui.min_rect());
                });
                if self.busy{ui.spinner();}
                if !self.notice.is_empty(){ui.label(R::new(&self.notice).color(theme::primary(ui)));}
            });
        });
        if (close || modal.should_close()) && !self.busy {
            self.action("", 0, "");
            self.cloud.key.clear();
            if key {
                self.refresh();
            }
        }
    }
    fn dialog(&mut self, ui: &mut egui::Ui) {
        let op = self.cloud.action.clone();
        let title = match op.as_str() {
            "confirmEmail" => "Valider mon adresse",
            "deleteAccount" => "Supprimer mon compte",
            "unlinkGoogle" => "Dissocier Google",
            "controls" => "Enregistrer la disponibilité",
            "quota" => "Quota de stockage",
            "role" => "Modifier le rôle",
            "ban" => "Bannir ce compte",
            "unban" => "Lever le bannissement",
            "deleteUser" => "Supprimer ce compte",
            "changeEmail" => "Modifier mon adresse e-mail",
            "changePassword" => "Modifier mon mot de passe",
            "manage" => "Gérer le lien",
            "history" => "Historique des accès",
            "removeAvatar" => "Supprimer la photo du profil ?",
            "deleteGroup" => "Supprimer cette synchronisation sur tous les PC ?",
            "leaveGroup" => "Quitter cette synchronisation sur tous vos PC ?",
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
        ui.label(theme::title(title, 24.));
        if !self.cloud.label.is_empty() {
            ui.label(R::new(&self.cloud.label).color(theme::muted(ui)));
        }
        ui.separator();
        if op == "manage" {
            for (key, label, hint) in [
                ("settings", "Protection", "Mot de passe et téléchargements"),
                ("expiry", "Durée", "Prolonger la validité"),
                ("logs", "Historique", "Consulter les accès"),
                ("revoke", "Révoquer", "Désactiver ce lien"),
            ] {
                ui.horizontal_wrapped(|ui| {
                    if button(ui, label, false) {
                        if key == "logs" {
                            self.request("logs", json!({"id":self.cloud.target}));
                        } else {
                            self.cloud.action = key.into();
                        }
                    }
                    ui.add_space((110. - ui.min_rect().width()).max(0.));
                    ui.label(R::new(hint).color(theme::muted(ui)));
                });
            }
            return;
        }
        if op == "history" {
            let logs = rows(&self.cloud.logs, "logs");
            if logs.is_empty() {
                ui.label("Aucun accès enregistré.");
            }
            for l in logs {
                ui.strong(text(&l, "access_type"));
                ui.label(format!(
                    "{}    ·    {}",
                    text(&l, "accessed_at"),
                    text(&l, "ip_address")
                ));
                ui.separator();
            }
            if button(ui, "Retour", false) {
                self.cloud.action = "manage".into();
            }
            return;
        }
        let administrative = matches!(
            op.as_str(),
            "controls" | "quota" | "role" | "ban" | "unban" | "deleteUser"
        );
        if administrative
            || matches!(
                op.as_str(),
                "unlinkGoogle" | "deleteAccount" | "confirmEmail"
            )
        {
            let c = &mut self.cloud;
            match op.as_str() {
                "confirmEmail" => {
                    ui.label("Copiez le lien de confirmation reçu par e-mail et collez-le ici sans l’ouvrir.");
                    ui.add(
                        egui::TextEdit::singleline(&mut c.name)
                            .password(true)
                            .margin(10.)
                            .hint_text("Lien de confirmation"),
                    );
                }
                "quota" => {
                    ui.label("Quota en Go. Laissez vide pour rétablir le quota global.");
                    ui.add(
                        egui::TextEdit::singleline(&mut c.name)
                            .margin(10.)
                            .hint_text("Exemple : 25"),
                    );
                }
                "role" => {
                    ui.horizontal(|ui| {
                        ui.radio_value(&mut c.name, "admin".into(), "Administrateur");
                        ui.radio_value(&mut c.name, "user".into(), "Utilisateur");
                    });
                    ui.label("La modification révoque ses sessions.");
                }
                "ban" => {
                    ui.horizontal_wrapped(|ui| {
                        for (v, label) in [
                            (3600, "1 h"),
                            (86400, "1 jour"),
                            (604800, "7 jours"),
                            (2592000, "30 jours"),
                            (0, "Permanent"),
                        ] {
                            ui.radio_value(&mut c.duration, v, label);
                        }
                    });
                    ui.add(
                        egui::TextEdit::singleline(&mut c.name)
                            .margin(10.)
                            .hint_text("Motif du bannissement"),
                    );
                }
                "deleteAccount" | "deleteUser" => {
                    ui.label("Cette suppression définitive inclut les fichiers et les partages.");
                    ui.label(if op == "deleteUser" {
                        "Retapez le pseudo du compte."
                    } else {
                        "Tapez SUPPRIMER MON COMPTE pour confirmer."
                    });
                    ui.add(egui::TextEdit::singleline(&mut c.name).margin(10.));
                }
                "unlinkGoogle" => {
                    ui.label(
                        "La connexion Google sera supprimée et vos appareils seront déconnectés.",
                    );
                }
                "controls" => {
                    ui.label("Ces réglages s’appliqueront à tous les utilisateurs du site.");
                }
                _ => {}
            }
            if op != "confirmEmail" {
                ui.add(
                    egui::TextEdit::singleline(&mut c.password)
                        .margin(10.)
                        .password(true)
                        .hint_text("Votre mot de passe CloudDrop"),
                );
            }
        }
        if matches!(op.as_str(), "changePassword" | "changeEmail") {
            let c = &mut self.cloud;
            ui.add(
                egui::TextEdit::singleline(&mut c.password)
                    .password(true)
                    .margin(10.)
                    .hint_text("Mot de passe actuel"),
            );
            if op == "changePassword" {
                ui.add(
                    egui::TextEdit::singleline(&mut c.next)
                        .password(true)
                        .margin(10.)
                        .hint_text("Nouveau mot de passe"),
                );
                ui.add(
                    egui::TextEdit::singleline(&mut c.repeat)
                        .password(true)
                        .margin(10.)
                        .hint_text("Confirmer le mot de passe"),
                );
                ui.label("12 caractères minimum, 72 octets maximum. Vous devrez reconnecter vos appareils après modification.");
            } else {
                ui.add(
                    egui::TextEdit::singleline(&mut c.name)
                        .margin(10.)
                        .hint_text("Nouvelle adresse e-mail"),
                );
                ui.label(
                    "Un lien vous sera envoyé. Vous pourrez le coller directement dans CloudDrop.",
                );
            }
        }
        if matches!(op.as_str(), "deleteGroup" | "leaveGroup") {
            ui.label(
                "Les fichiers locaux seront conservés. Les transferts en attente seront annulés.",
            );
        }
        if op == "shareFolder" {
            let mut picker = std::mem::take(&mut self.cloud.recipient);
            picker.show(self, ui, false);
            self.cloud.name = picker.name.trim().to_string();
            self.cloud.recipient = picker;
        }
        let c = &mut self.cloud;
        match op.as_str() {
            "newKey" | "pseudo" | "rename" | "folder" => {
                ui.label(match op.as_str() {
                    "pseudo" => "Nouveau pseudo",
                    "newKey" => "Nom de la clé",
                    "folder" => "Nom du dossier",
                    _ => "Nom",
                });
                ui.add(
                    egui::TextEdit::singleline(&mut c.name)
                        .margin(10.)
                        .hint_text("Nom"),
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
            ui.label("Autorisations et validité");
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
                    .margin(10.)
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
        ui.add_space(6.);
        ui.separator();
        let label = match op.as_str() {
            "share" => "Créer le lien",
            "folder" => "Créer le dossier",
            "shareFolder" => "Inviter",
            "newKey" => "Créer la clé",
            "changeEmail" => "Envoyer le lien",
            "confirmEmail" => "Valider l’adresse",
            "delete" | "deleteFolder" | "deleteUser" | "deleteAccount" | "deleteGroup" => {
                "Supprimer définitivement"
            }
            "revoke" | "revokeKey" | "forget" => "Révoquer",
            "ban" => "Bannir",
            "unban" => "Lever le bannissement",
            "move" => "Déplacer",
            "download" => "Enregistrer",
            "unlinkGoogle" => "Dissocier",
            "rename" => "Renommer",
            "leave" | "leaveGroup" => "Quitter",
            "unshare" => "Retirer l’accès",
            _ => "Enregistrer",
        };
        let enabled = (!matches!(
            op.as_str(),
            "rename"
                | "pseudo"
                | "newKey"
                | "folder"
                | "shareFolder"
                | "changeEmail"
                | "confirmEmail"
        ) || !c.name.trim().is_empty())
            && (op != "deleteUser" || c.name == c.label)
            && (op != "deleteAccount" || c.name == "SUPPRIMER MON COMPTE")
            && (!(administrative
                || matches!(
                    op.as_str(),
                    "deleteAccount" | "unlinkGoogle" | "changeEmail" | "changePassword"
                ))
                || !c.password.is_empty());
        let submenu = matches!(op.as_str(), "settings" | "expiry" | "revoke");
        let (submit, cancel) = ui
            .with_layout(
                egui::Layout::right_to_left(egui::Align::Center).with_main_wrap(true),
                |ui| {
                    let confirm = ui
                        .add_enabled_ui(enabled, |ui| button(ui, label, true))
                        .inner;
                    (
                        confirm,
                        button(ui, if submenu { "Retour" } else { "Annuler" }, false),
                    )
                },
            )
            .inner;
        if submit {
            if administrative {
                let body = json!({"kind":op,"id":c.target,"target":c.label,"name":c.name,"duration":c.duration,"controls":c.controls,"password":c.password});
                self.request("adminChange", body);
                return;
            }
            if op == "confirmEmail" {
                let token = c
                    .name
                    .trim()
                    .rsplit('#')
                    .next()
                    .unwrap_or_default()
                    .to_owned();
                self.request("confirmEmail", json!({"token":token}));
                return;
            }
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
            if op == "changePassword"
                && (c.next != c.repeat || c.next.chars().count() < 12 || c.next.len() > 72)
            {
                self.notice =
                    "Vérifiez la longueur et la confirmation du nouveau mot de passe.".into();
                return;
            }
            let body = json!({"next":c.next,"scope":c.scope,"days":c.days,"name":c.name,"id":c.target,"hours":c.hours,"password":c.password,"remove":c.remove,"limit":c.limit,"write":c.write,
 "folder":if op=="move"{c.dest}else{self.folder()}});
            self.request(&op, body);
        } else if cancel {
            if submenu {
                c.action = "manage".into();
                c.remove = false;
                c.limit = 0;
                c.hours = 24;
            } else {
                c.action.clear();
            }
            self.notice.clear();
            c.repeat.clear();
            c.next.clear();
            c.recipient = Default::default();
            c.password.clear();
        }
    }
    pub(super) fn settings(&mut self, ui: &mut egui::Ui) {
        egui::ScrollArea::vertical().show(ui, |ui| {
            ui.spacing_mut().item_spacing.y = 12.;
            ui.label(theme::title("Paramètres", 34.));
            ui.label(R::new("Préférences de ce PC").color(theme::muted(ui)));
            ui.add_space(12.);
            card(ui).show(ui, |ui| {
                ui.set_width(ui.available_width());
                ui.label(theme::title("\u{f3e5}   Application", 19.));
                ui.separator();
                let mut enabled = !self.profile.manual_start;
                if preference(
                    ui,
                    &mut enabled,
                    "Démarrage automatique",
                    "Ouvrir CloudDrop au démarrage de Windows.",
                ) {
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

                ui.separator();
                if preference(
                    ui,
                    &mut self.profile.quit_on_close,
                    "Quitter à la fermeture",
                    "Désactivez cette option pour synchroniser en arrière-plan.",
                ) {
                    let _ = self.save();
                }
                ui.separator();
                if preference(
                    ui,
                    &mut self.profile.light,
                    "Mode clair",
                    "Le style du compte se choisit dans Profil.",
                ) {
                    let _ = self.save();
                }
            });
            card(ui).show(ui, |ui| {
                ui.set_width(ui.available_width());
                ui.label(theme::title("\u{f130}   Débit de synchronisation", 19.));
                ui.separator();
                ui.label(
                    R::new("Limites cumulées sur ce PC. Réglez sur 0 pour un débit illimité.")
                        .color(theme::muted(ui)),
                );
                for (label, val) in [
                    ("Envoi", &mut self.profile.upload_kib),
                    ("Réception", &mut self.profile.download_kib),
                ] {
                    ui.horizontal(|ui| {
                        ui.add_sized([120., 36.], egui::Label::new(label));
                        ui.add(
                            egui::DragValue::new(val)
                                .range(0..=1048576)
                                .speed(16.)
                                .suffix(" Kio/s"),
                        );
                    });
                }
                if button(ui, "Appliquer les débits", true) {
                    for n in [&mut self.profile.upload_kib, &mut self.profile.download_kib] {
                        if *n > 0 {
                            *n = (*n).max(64);
                        }
                    }
                    self.notice = match self.start() {
                        Ok(()) => "Débits appliqués • minimum 64 Kio/s".into(),
                        Err(e) => e.to_string(),
                    };
                }
                ui.label(
                    R::new("Les suppressions reçues sont envoyées dans la Corbeille Windows.")
                        .color(theme::muted(ui)),
                );
            });
            card(ui).show(ui, |ui| {
                ui.set_width(ui.available_width());
                ui.label(theme::title("\u{f116}   Mises à jour", 19.));
                ui.separator();
                ui.horizontal_wrapped(|ui| {
                    ui.label(R::new(&self.release).color(theme::primary(ui)));
                    if self.prompt.version.is_some() {
                        if button(ui, "Redémarrer pour mettre à jour", true) {
                            self.prompt.visible = true;
                        }
                    } else if update::installed()
                        && ui
                            .add_enabled_ui(!self.release.contains("Recherche"), |ui| {
                                button(ui, "Rechercher une mise à jour", false)
                            })
                            .inner
                    {
                        self.release = format!("Version {} • Recherche en cours…", update::VERSION);
                        self.check_update.notify_one();
                    }
                });
                ui.label(
                    R::new(format!("Synchronisation   ·   {}", self.status))
                        .color(theme::muted(ui)),
                );
            });
        });
    }
    pub(super) fn cloud_ui(&mut self, ui: &mut egui::Ui) {
        egui::ScrollArea::vertical()
            .id_salt(self.cloud.tab)
            .max_height(
                (ui.available_height()
                    - if self.notice.is_empty() && !self.busy {
                        0.
                    } else {
                        66.
                    })
                .max(120.),
            )
            .show(ui, |ui| {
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
                if self.cloud.data.is_null() {
                    if self.busy {
                        ui.spinner();
                    } else if ui.button("Réessayer").clicked() {
                        self.refresh();
                    }
                    return;
                }
                match self.cloud.tab {
                    9 => self.admin_ui(ui),
                    1 | 7 => self.files(ui),
                    6 => self.home_ui(ui),
                    8 => self.import_ui(ui),
                    2 => self.shares(ui),
                    _ => {
                        ui.label(
                            R::new("ESPACE PERSONNEL")
                                .color(theme::primary(ui))
                                .size(12.),
                        );
                        ui.horizontal_wrapped(|ui| {
                            ui.label(theme::title("Mon profil", 34.));
                            ui.with_layout(
                                egui::Layout::right_to_left(egui::Align::Center),
                                |ui| {
                                    if button(ui, "\u{f470}   Mes liens", false) {
                                        self.switch(2);
                                    }
                                },
                            );
                        });
                        ui.label(
                            "Gérez votre identité, votre stockage et la sécurité de votre compte.",
                        );
                        ui.add_space(12.);
                        ui.horizontal_wrapped(|ui| {
                            for label in [
                                "Clés API",
                                "Apparence",
                                "Compte",
                                "Sécurité",
                                "Stockage",
                                "Appareils",
                                "Activité récente",
                            ] {
                                if button(ui, label, false) {
                                    self.cloud.anchor = Some(label);
                                }
                            }
                        });
                        ui.add_space(10.);
                        self.account_ui(ui);
                    }
                }
            });
    }
    fn home_ui(&mut self, ui: &mut egui::Ui) {
        card(ui).inner_margin(32).show(ui,|ui|{
            ui.set_width(ui.available_width());
            ui.horizontal(|ui|{
                let w=ui.available_width();
                ui.allocate_ui_with_layout(egui::vec2(if w>620.{w*0.63}else{w},210.),egui::Layout::top_down(egui::Align::Min),|ui|{
                    ui.label(theme::title("Partagez vos fichiers,\nen toute simplicité",if w>850.{42.}else{28.}));
                    ui.label(R::new("Gardez vos fichiers privés, organisez vos dossiers et choisissez avec qui les partager.").size(17.).color(theme::muted(ui)));
                    ui.add_space(15.);
                    ui.horizontal_wrapped(|ui|{
                        if button(ui,"\u{f297}  Importer un fichier",true){self.switch(8);}
                        if button(ui,"\u{f3d8}  Parcourir les fichiers",false){self.switch(1);}
                    });
                });
                if w>620.{theme::art(ui,true,(w*0.31).min(310.));}
            });
        });
        ui.add_space(12.);
        let global = &self.cloud.data["global"];
        ui.add_space(16.);
        let stats = [
            (
                "\u{f3d8}",
                "Fichiers",
                num(global, "files").to_string(),
                theme::primary(ui),
            ),
            (
                "\u{f412}",
                "Stockage utilisé",
                text(global, "size").to_owned(),
                C::from_rgb(182, 151, 255),
            ),
            (
                "\u{f4d0}",
                "Utilisateurs",
                num(global, "users").to_string(),
                C::from_rgb(70, 208, 182),
            ),
            (
                "\u{f52f}",
                "Chiffrement",
                "AES-256".into(),
                C::from_rgb(224, 175, 73),
            ),
        ];
        let n = if ui.available_width() > 710. { 4 } else { 2 };
        for row in stats.chunks(n) {
            ui.columns(n, |cols| {
                for (ui, (icon, label, value, tint)) in cols.iter_mut().zip(row) {
                    card(ui).inner_margin(20).show(ui, |ui| {
                        ui.set_width(ui.available_width());
                        badge(ui, icon, *tint, 48.);
                        ui.add_space(7.);
                        ui.label(theme::title(value, 26.));
                        ui.label(R::new(*label).color(theme::muted(ui)));
                    });
                }
            });
        }
    }
    fn import_ui(&mut self, ui: &mut egui::Ui) {
        ui.horizontal_wrapped(|ui| {
            ui.label(theme::title("\u{f297}  Importer des fichiers", 32.));
            if ui.available_width() > 330. {
                ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                    ui.label(
                        R::new("Choisissez un dossier, puis ajoutez vos fichiers.")
                            .color(theme::muted(ui)),
                    );
                });
            }
        });
        ui.add_space(14.);
        card(ui).show(ui, |ui| {
            ui.set_width(ui.available_width());
            self.storage(ui);
            if self.usage.1 > 0 {
                ui.label(
                    R::new(format!(
                        "Espace restant : {}",
                        size((self.usage.1 - self.usage.0).max(0))
                    ))
                    .color(theme::muted(ui)),
                );
            }
        });
        ui.add_space(9.);
        card(ui).show(ui, |ui| {
            ui.set_width(ui.available_width());
            ui.label(theme::title("\u{f3d8}   Destination", 16.));
            ui.horizontal_wrapped(|ui| {
                let title = self
                    .cloud
                    .path
                    .last()
                    .map(|p| p.1.as_str())
                    .unwrap_or("Répertoire principal");
                egui::ComboBox::from_id_salt("dest")
                    .width((ui.available_width()-186.).max(190.))
                    .selected_text(title)
                    .show_ui(ui, |ui| {
                        if ui
                            .selectable_label(self.folder() == 0, "Répertoire principal")
                            .clicked()
                        {
                            self.cloud.path.clear();
                        }
                        for folder in rows(&self.cloud.data, "targets") {
                            let id = num(&folder, "id");
                            let name = text(&folder, "name");
                            if ui.selectable_label(self.folder() == id, name).clicked() {
                                self.cloud.path = vec![(id, name.into())];
                            }
                        }
                    });
                if button(ui, "\u{f3d3}  Nouveau dossier", false) {
                    self.action("folder", 0, "");
                }
            });
            ui.label(
                R::new("Les fichiers restent privés. Vous pourrez les partager ensuite à une personne ou par lien sécurisé.")
                    .color(theme::muted(ui)),
            );
            if theme::drop_area(ui, "Glissez vos fichiers ici", "Parcourir mes fichiers") {
                self.upload();
            }
            let paths = ui.input(|i| {
                i.raw
                    .dropped_files
                    .iter()
                    .filter_map(|f| f.path.clone())
                    .filter(|p| p.is_file())
                    .collect::<Vec<_>>()
            });
            if self.cloud.action.is_empty() && !self.busy && !paths.is_empty() {
                self.upload_paths(paths);
            }
        });
    }
    fn files(&mut self, ui: &mut egui::Ui) {
        let dashboard = self.cloud.tab == 7;
        if dashboard {
            ui.label("Tableau de bord");
        }
        ui.horizontal_wrapped(|ui| {
            if dashboard {
                self.photo_ui(ui, 42.);
            }
            ui.label(theme::title(
                if dashboard {
                    format!("Bonjour, {}", self.account)
                } else {
                    "Mes fichiers".into()
                },
                if ui.available_width() > 760. {
                    36.
                } else {
                    25.
                },
            ));
            ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                if !dashboard && button(ui, "\u{f3d3}  Nouveau dossier", false) {
                    self.action("folder", 0, "");
                }
                if button(ui, "\u{f297}  Importer", true) {
                    self.upload();
                }
            });
        });
        ui.add_space(10.);
        if !dashboard {
            ui.horizontal_wrapped(|ui| {
                if button(ui, "\u{f2ec}   Parcourir les dossiers", false) {
                    self.cloud.browse = !self.cloud.browse;
                }
                if !self.cloud.path.is_empty() {
                    if theme::action(ui, "Mes fichiers").clicked() {
                        self.switch(1);
                    }
                    for (i, (_, name)) in self.cloud.path.clone().iter().enumerate() {
                        ui.label("/");
                        if theme::action(ui, name).clicked() {
                            self.cloud.path.truncate(i + 1);
                            self.cloud.offset = 0;
                            self.cloud.search.clear();
                            self.refresh();
                        }
                    }
                }
            });
            if self.cloud.browse {
                card(ui).show(ui, |ui| {
                    ui.set_width(ui.available_width());
                    if ui.button("Répertoire principal").clicked() {
                        self.switch(1);
                    }
                    for f in rows(&self.cloud.data, "targets") {
                        let name = text(&f, "name");
                        if theme::action(ui, name).clicked() {
                            self.cloud.path = vec![(num(&f, "id"), name.into())];
                            self.cloud.offset = 0;
                            self.cloud.search.clear();
                            self.refresh();
                        }
                    }
                });
            }
        }
        if dashboard {
            self.dashboard(ui);
            return;
        }
        let mut submit = false;
        egui::Frame::new()
            .fill(theme::nav_fill(ui.ctx()))
            .stroke(ui.visuals().window_stroke)
            .corner_radius(18.)
            .inner_margin(9)
            .show(ui, |ui| {
                ui.set_width(ui.available_width());
                ui.horizontal_wrapped(|ui| {
                    let w = ui.available_width();
                    let select = if w > 1020. { 175. } else { 134. };
                    let field = (w - 2. * select - 122.).max(100.);
                    egui::Frame::new()
                        .fill(ui.visuals().widgets.inactive.weak_bg_fill)
                        .corner_radius(9.)
                        .inner_margin(6)
                        .show(ui, |ui| {
                            ui.horizontal(|ui| {
                                ui.label(R::new("\u{f52a}").color(theme::muted(ui)));
                                let r = ui.add(
                                    egui::TextEdit::singleline(&mut self.cloud.search)
                                        .frame(false)
                                        .desired_width(field)
                                        .hint_text("Rechercher dans ce dossier…"),
                                );
                                if r.has_focus() {
                                    ui.painter().hline(
                                        r.rect.x_range(),
                                        r.rect.bottom() + 2.,
                                        egui::Stroke::new(1_f32, theme::primary(ui)),
                                    );
                                }
                                submit |=
                                    r.lost_focus() && ui.input(|i| i.key_pressed(egui::Key::Enter));
                            });
                        });
                    ui.spacing_mut().interact_size.y = 42.;
                    for (id, idx, values) in [
                        (
                            "sort",
                            &mut self.cloud.sort,
                            &[
                                "Plus récent",
                                "Plus ancien",
                                "Taille croissante",
                                "Taille décroissante",
                            ][..],
                        ),
                        (
                            "type",
                            &mut self.cloud.kind,
                            &[
                                "Tous les types",
                                "Images",
                                "Vidéos",
                                "Audio",
                                "Documents",
                                "Archives",
                            ][..],
                        ),
                    ] {
                        egui::ComboBox::from_id_salt(id)
                            .width(select)
                            .selected_text(values[*idx])
                            .show_ui(ui, |ui| {
                                for (i, label) in values.iter().enumerate() {
                                    submit |= ui.selectable_value(idx, i, *label).changed();
                                }
                            });
                    }
                    submit |= ui
                        .add(
                            egui::Button::new(R::new("\u{f138}").color(
                                if ui.visuals().dark_mode {
                                    C::BLACK
                                } else {
                                    C::WHITE
                                },
                            ))
                            .fill(theme::primary(ui))
                            .min_size(egui::vec2(42., 42.)),
                        )
                        .on_hover_text("Rechercher ou actualiser")
                        .clicked();
                });
            });
        if submit {
            self.cloud.offset = 0;
            self.refresh();
        }
        ui.add_space(5.);
        let folders = if !self.cloud.search.is_empty() {
            vec![]
        } else {
            rows(&self.cloud.data, "folders")
        };
        let files = rows(&self.cloud.data, "files");
        let inspector = ui.available_width() > 850. && !files.is_empty() && !self.profile.grid;
        if inspector {
            let file = files
                .iter()
                .take(100)
                .find(|v| num(v, "id") == self.cloud.selected)
                .unwrap_or(&files[0]);
            self.cloud.selected = num(file, "id");
            let width = ui.available_width();
            ui.horizontal_top(|ui| {
                ui.vertical(|ui| {
                    ui.set_width(width - 292.);
                    egui::ScrollArea::vertical()
                        .id_salt(("file-list", self.folder(), self.cloud.offset))
                        .max_height(ui.available_height().max(300.))
                        .auto_shrink([false, true])
                        .show(ui, |ui| self.library(ui, &folders, &files, true));
                });
                ui.add_space(4.);
                ui.vertical(|ui| {
                    ui.set_width(268.);
                    ui.spacing_mut().item_spacing.y = 5.;
                    card(ui).inner_margin(16).show(ui, |ui| {
                        ui.set_width(ui.available_width());
                        let name = text(file, "original_name");
                        if self.cloud.media.expanded.is_null() {
                            self.studio_preview(ui, file, false);
                        } else {
                            ui.add_space(ui.available_width() * 0.59);
                        }
                        ui.add_space(6.);
                        ui.add(egui::Label::new(theme::title(name, 16.)).wrap());
                        ui.separator();
                        for (label, value) in [
                            ("Taille", size(num(file, "file_size"))),
                            ("Ajouté par", text(file, "uploader_name").to_string()),
                            (
                                "Ajouté le",
                                file["local_date"]
                                    .as_str()
                                    .unwrap_or_else(|| text(file, "uploaded_at"))
                                    .to_string(),
                            ),
                            (
                                "Emplacement",
                                self.cloud
                                    .path
                                    .last()
                                    .map(|(_, v)| v.clone())
                                    .unwrap_or_else(|| "Mes fichiers".into()),
                            ),
                        ] {
                            ui.horizontal(|ui| {
                                ui.label(R::new(label).size(12.).color(theme::muted(ui)));
                                ui.with_layout(
                                    egui::Layout::right_to_left(egui::Align::Center),
                                    |ui| {
                                        ui.add(
                                            egui::Label::new(R::new(&value).size(13.)).truncate(),
                                        )
                                        .on_hover_text(value);
                                    },
                                );
                            });
                        }
                        if file["risk_level"] == "elevated" {
                            ui.colored_label(C::from_rgb(240, 110, 100), "Fichier à risque");
                        }
                        ui.separator();
                        ui.horizontal_wrapped(|ui| self.file_actions(ui, file));
                        if let Some(hash) = file["sha256"].as_str() {
                            if theme::action(ui, "Copier SHA-256").clicked() {
                                ui.ctx().copy_text(hash.into());
                                self.notice = "Empreinte copiée".into();
                            }
                        }
                    });
                    ui.add_space(8.);
                    self.history.chart(ui);
                });
            });
        } else {
            self.library(ui, &folders, &files, false);
        }
    }
    fn library(&mut self, ui: &mut egui::Ui, folders: &[Value], files: &[Value], inspector: bool) {
        card(ui).inner_margin(14).show(ui, |ui| {
            ui.set_width(ui.available_width());
            ui.horizontal(|ui| {
                ui.label(
                    R::new(format!(
                        "{} dossiers  ·  {} fichiers",
                        folders.len(),
                        files.len().min(100)
                    ))
                    .size(13.)
                    .color(theme::muted(ui)),
                );
                ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                    ui.spacing_mut().button_padding = egui::vec2(6., 4.);
                    for (grid, glyph, label) in
                        [(true, "\u{f3fc}", "Grille"), (false, "\u{f478}", "Liste")]
                    {
                        if theme::icon(ui, glyph, label, self.profile.grid == grid) {
                            self.profile.grid = grid;
                            let _ = self.save();
                        }
                    }
                    if theme::icon(ui, "\u{f116}", "Actualiser", false) {
                        self.refresh();
                    }
                });
            });
            ui.separator();
            if !folders.is_empty() {
                ui.label(theme::title("Dossiers", 15.));
                ui.add_space(4.);
                let n = if self.profile.grid {
                    (ui.available_width() / 300.).floor().max(1.) as usize
                } else {
                    1
                };
                for row in folders.chunks(n) {
                    ui.columns(n, |cols| {
                        for (ui, folder) in cols.iter_mut().zip(row) {
                            let id = num(folder, "id");
                            let name = text(folder, "name");
                            ui.push_id(id, |ui| {
                                let mut open = false;
                                let tile = card(ui)
                                    .fill(theme::primary(ui).gamma_multiply(0.055))
                                    .corner_radius(14.)
                                    .inner_margin(10)
                                    .show(ui, |ui| {
                                        ui.set_width(ui.available_width());
                                        ui.horizontal(|ui| {
                                            badge(ui, "\u{f3d8}", theme::primary(ui), 38.);
                                            open = ui
                                                .add_sized(
                                                    [(ui.available_width() - 105.).max(60.), 38.],
                                                    egui::Label::new(theme::title(name, 15.))
                                                        .truncate()
                                                        .sense(egui::Sense::click()),
                                                )
                                                .on_hover_text(name)
                                                .clicked();
                                            ui.with_layout(
                                                egui::Layout::right_to_left(egui::Align::Center),
                                                |ui| {
                                                    if theme::icon(
                                                        ui,
                                                        "\u{f5de}",
                                                        "Supprimer",
                                                        false,
                                                    ) {
                                                        self.action("deleteFolder", id, name);
                                                    }
                                                    if theme::icon(ui, "\u{f52e}", "Inviter", false)
                                                    {
                                                        self.action("shareFolder", id, name);
                                                    }
                                                },
                                            );
                                        });
                                    });
                                let r = tile
                                    .response
                                    .interact(egui::Sense::click())
                                    .on_hover_cursor(egui::CursorIcon::PointingHand);
                                if r.hovered() {
                                    ui.painter().rect_stroke(
                                        r.rect,
                                        14.,
                                        egui::Stroke::new(1_f32, theme::primary(ui)),
                                        egui::StrokeKind::Inside,
                                    );
                                }
                                if open || r.clicked() {
                                    self.cloud.path.push((id, name.into()));
                                    self.cloud.offset = 0;
                                    self.refresh();
                                }
                            });
                        }
                    });
                }
                ui.add_space(8.);
            }
            ui.add_space(5.);
            let dated = ui.available_width() > 570.;
            let date_space = if dated { 145. } else { 0. };
            if inspector {
                let (r, _) = ui.allocate_exact_size(
                    egui::vec2(ui.available_width(), 23.),
                    egui::Sense::hover(),
                );
                for (offset, label, align) in [
                    (43., "Nom", egui::Align2::LEFT_CENTER),
                    (
                        r.width() - 10. - date_space,
                        "Taille",
                        egui::Align2::RIGHT_CENTER,
                    ),
                    (r.width() - 10., "Ajouté le", egui::Align2::RIGHT_CENTER),
                ] {
                    if dated || label != "Ajouté le" {
                        ui.painter().text(
                            r.left_center() + egui::vec2(offset, 0.),
                            align,
                            label,
                            egui::FontId::proportional(13.),
                            theme::muted(ui),
                        );
                    }
                }
            } else {
                ui.label(theme::title("Fichiers", 15.));
            }
            ui.add_space(6.);
            if files.is_empty() {
                ui.label(R::new("Aucun fichier à afficher.").color(theme::muted(ui)));
            }
            if self.profile.grid {
                let cols = (ui.available_width() / 285.).floor().max(1.) as usize;
                for chunk in files[..files.len().min(100)].chunks(cols) {
                    ui.columns(cols, |col| {
                        for (ui, f) in col.iter_mut().zip(chunk) {
                            card(ui).inner_margin(10).show(ui, |ui| {
                                ui.set_width(ui.available_width());
                                self.file_row(ui, f, true);
                            });
                        }
                    });
                }
            } else {
                for (i, f) in files.iter().take(100).enumerate() {
                    if i > 0 {
                        ui.separator();
                    }
                    if inspector {
                        let id = num(f, "id");
                        let selected = self.cloud.selected == id;
                        let name = text(f, "original_name");
                        let (r, hit) = ui.allocate_exact_size(
                            egui::vec2(ui.available_width(), 51.),
                            egui::Sense::click(),
                        );
                        let p = ui.painter();
                        if selected || hit.hovered() {
                            p.rect_filled(
                                r,
                                8.,
                                theme::primary(ui).gamma_multiply(if selected {
                                    0.16
                                } else {
                                    0.08
                                }),
                            );
                        }
                        if selected {
                            p.rect_stroke(
                                r,
                                8.,
                                egui::Stroke::new(1_f32, theme::primary(ui)),
                                egui::StrokeKind::Inside,
                            );
                        }
                        let ext = name.rsplit('.').next().unwrap_or("").to_lowercase();
                        let (glyph, tint) = match ext.as_str() {
                            "jpg" | "jpeg" | "png" | "webp" => {
                                ("\u{f36c}", C::from_rgb(51, 168, 132))
                            }
                            "mp4" | "mov" | "mkv" => ("\u{f37a}", C::from_rgb(154, 125, 232)),
                            "pdf" => ("\u{f38a}", C::from_rgb(227, 90, 84)),
                            _ => ("\u{f38a}", theme::primary(ui)),
                        };
                        p.text(
                            r.left_center() + egui::vec2(20., 0.),
                            egui::Align2::CENTER_CENTER,
                            glyph,
                            egui::FontId::proportional(21.),
                            tint,
                        );
                        self.miniature(
                            ui,
                            f,
                            egui::Rect::from_center_size(
                                r.left_center() + egui::vec2(21., 0.),
                                egui::vec2(36., 36.),
                            ),
                        );
                        let mut clip = r.shrink2(egui::vec2(0., 2.));
                        clip.max.x -= 105. + date_space;
                        p.with_clip_rect(clip.intersect(ui.clip_rect())).text(
                            r.left_center() + egui::vec2(43., 0.),
                            egui::Align2::LEFT_CENTER,
                            name,
                            egui::FontId::proportional(15.),
                            ui.visuals().text_color(),
                        );
                        if dated {
                            p.text(
                                r.right_center() - egui::vec2(10., 0.),
                                egui::Align2::RIGHT_CENTER,
                                f["local_date"]
                                    .as_str()
                                    .unwrap_or_else(|| text(f, "uploaded_at")),
                                egui::FontId::proportional(13.),
                                theme::muted(ui),
                            );
                        }
                        p.text(
                            r.right_center() - egui::vec2(10. + date_space, 0.),
                            egui::Align2::RIGHT_CENTER,
                            size(num(f, "file_size")),
                            egui::FontId::proportional(13.),
                            theme::muted(ui),
                        );
                        if hit
                            .on_hover_cursor(egui::CursorIcon::PointingHand)
                            .on_hover_text(name)
                            .clicked()
                        {
                            self.cloud.selected = id;
                        }
                    } else {
                        self.file_row(ui, f, false);
                    }
                }
            }
            ui.horizontal(|ui| {
                if self.cloud.offset > 0 && ui.button("Précédent").clicked() {
                    self.cloud.offset -= 100;
                    self.refresh();
                }
                if files.len() > 100 && ui.button("Suivant").clicked() {
                    self.cloud.offset += 100;
                    self.refresh();
                }
            });
        });
    }
    fn admin_ui(&mut self, ui: &mut egui::Ui) {
        if !self.admin {
            return;
        }
        let elevated = self.cloud.data["super"] == true;
        ui.horizontal_wrapped(|ui| {
            ui.label(theme::title("Administration", 30.));
            if theme::icon(ui, "\u{f116}", "Actualiser", false) {
                self.refresh();
            }
        });
        ui.horizontal_wrapped(|ui| {
            for (page, name) in [
                "Vue générale",
                "Stockage",
                "Utilisateurs",
                "Administrateurs",
                "Bannissements",
                "Journal",
                "Disponibilité",
            ]
            .iter()
            .enumerate()
            {
                if page == 3 && !elevated {
                    continue;
                }
                if ui
                    .selectable_value(&mut self.cloud.admin_page, page, *name)
                    .changed()
                {
                    self.cloud.search.clear();
                }
            }
        });
        ui.add_space(14.);
        let page = self.cloud.admin_page;
        let data = &self.cloud.data;
        if page == 0 {
            metrics(
                ui,
                [
                    ("Utilisateurs", num(data, "users").to_string()),
                    ("Fichiers", num(data, "files").to_string()),
                    ("Stockage", size(num(data, "bytes"))),
                ],
            );
        }
        if matches!(page, 0 | 5) {
            journal(ui, data);
            return;
        }
        if page == 6 {
            card(ui).show(ui, |ui| {
                ui.set_width(ui.available_width());
                ui.label(theme::title("Disponibilité du service", 20.));
                for (key, label, hint) in [
                    (
                        "maintenance_mode",
                        "Maintenance",
                        "Restreindre le service aux administrateurs.",
                    ),
                    (
                        "uploads_disabled",
                        "Suspendre les imports",
                        "Bloquer les nouveaux envois.",
                    ),
                    (
                        "downloads_disabled",
                        "Suspendre les téléchargements",
                        "Bloquer les téléchargements et aperçus.",
                    ),
                    (
                        "block_elevated_share_links",
                        "Bloquer les liens à risque",
                        "Empêcher le partage des fichiers signalés.",
                    ),
                ] {
                    ui.separator();
                    let mut value = self.cloud.controls[key] == "1";
                    if preference(ui, &mut value, label, hint) {
                        self.cloud.controls[key] = json!(if value { "1" } else { "0" });
                    }
                }
                let mut message = text(&self.cloud.controls, "maintenance_message").to_owned();
                ui.label("Message de maintenance");
                if ui
                    .add(
                        egui::TextEdit::multiline(&mut message)
                            .desired_rows(2)
                            .desired_width(ui.available_width() - 26.)
                            .margin(10.),
                    )
                    .changed()
                {
                    self.cloud.controls["maintenance_message"] = json!(message);
                }
                if button(ui, "Enregistrer les réglages", true) {
                    self.action("controls", 0, "");
                }
            });
            return;
        }
        let mut accounts = rows(data, "accounts");
        let quota = num(data, "quota");
        if page == 1 {
            accounts.sort_by_key(|u| std::cmp::Reverse(num(u, "bytes")));
            let audit = data["audit"].clone();
            ui.horizontal_wrapped(|ui| {
                ui.label(format!("Quota global   {}", size(quota)));
                if button(ui, "Vérifier le stockage", false) {
                    self.request("admin", json!({"audit":true}));
                }
                if !audit.is_null() {
                    ui.label(format!(
                        "{} vérifiés, {} manquants",
                        num(&audit, "checked"),
                        rows(&audit, "missing").len()
                    ));
                }
            });
            for file in rows(&audit, "missing") {
                ui.label(format!(
                    "Fichier #{} absent • compte #{} • {}",
                    num(&file, "id"),
                    num(&file, "user_id"),
                    size(num(&file, "file_size"))
                ));
            }
        }
        ui.add(
            egui::TextEdit::singleline(&mut self.cloud.search)
                .margin(10.)
                .hint_text("Rechercher par pseudo"),
        );
        let query = self.cloud.search.trim().to_lowercase();
        let mut count = 0;
        card(ui).inner_margin(14).show(ui, |ui| {
            ui.set_width(ui.available_width());
            for user in accounts {
                let id = num(&user, "id");
                let name = text(&user, "pseudo");
                let role = text(&user, "role");
                let banned = num(&user, "banned") == 1;
                if !name.to_lowercase().contains(&query)
                    || (page == 3 && role == "user")
                    || (page == 4 && !banned)
                {
                    continue;
                }
                if count > 0 {
                    ui.separator();
                }
                count += 1;
                ui.push_id(id, |ui| {
                    ui.horizontal_wrapped(|ui| {
                        theme::avatar(ui, name, 30.);
                        ui.label(theme::title(name, 16.));
                        ui.label(
                            R::new(match role {
                                "admin" => "Administrateur",
                                "super_admin" => "Super administrateur",
                                _ => "Utilisateur",
                            })
                            .color(theme::muted(ui)),
                        );
                        if page == 1 {
                            let cap = if user["storage_quota_bytes"].is_null() {
                                quota
                            } else {
                                num(&user, "storage_quota_bytes")
                            };
                            ui.label(format!(
                                "{} fichiers   {} sur {}",
                                num(&user, "files"),
                                size(num(&user, "bytes")),
                                size(cap)
                            ));
                            if button(ui, "Quota", false) {
                                self.action("quota", id, name);
                                if !user["storage_quota_bytes"].is_null() {
                                    self.cloud.name = format!("{:.2}", cap as f64 / 1073741824.);
                                }
                            }
                        } else if user["protected"] == false && (role == "user" || elevated) {
                            if button(
                                ui,
                                if banned {
                                    "Modifier la durée"
                                } else {
                                    "Bannir"
                                },
                                false,
                            ) {
                                self.action("ban", id, name);
                                self.cloud.name = text(&user, "ban_reason").into();
                            }
                            if banned && button(ui, "Réintégrer", false) {
                                self.action("unban", id, name);
                            }
                            if elevated && page != 4 {
                                if button(ui, "Rôle", false) {
                                    self.action("role", id, name);
                                    self.cloud.name = role.into();
                                }
                                if theme::action(ui, "Supprimer").clicked() {
                                    self.action("deleteUser", id, name);
                                }
                            }
                        }
                    });
                    if banned {
                        ui.label(format!(
                            "Banni • {} • {}",
                            user["banned_until"].as_str().unwrap_or("Permanent"),
                            text(&user, "ban_reason")
                        ));
                    }
                });
            }
            if count == 0 {
                ui.label("Aucun compte à afficher.");
            }
        });
    }
    fn dashboard(&mut self, ui: &mut egui::Ui) {
        metrics(
            ui,
            [
                (
                    "Mes fichiers",
                    num(&self.cloud.data["stats"], "total_uploads").to_string(),
                ),
                ("Stockage utilisé", size(self.usage.0)),
                (
                    "Dossiers synchronisés",
                    self.profile.folders.len().to_string(),
                ),
            ],
        );
        card(ui).inner_margin(20).show(ui, |ui| {
            ui.set_width(ui.available_width());
            ui.horizontal_wrapped(|ui| {
                ui.label(theme::title("\u{f3d8}   Fichiers récents", 18.));
                ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                    if button(ui, "Tout voir", false) {
                        self.switch(1);
                    }
                    let width = ui.available_width().min(300.);
                    let r = ui.add(
                        egui::TextEdit::singleline(&mut self.cloud.search)
                            .margin(11.)
                            .desired_width((width - 24.).max(80.))
                            .hint_text("\u{f52a}   Rechercher un fichier…"),
                    );
                    if r.lost_focus() && ui.input(|i| i.key_pressed(egui::Key::Enter)) {
                        self.refresh();
                    }
                });
            });
            ui.separator();
            let files = rows(&self.cloud.data, "files");
            if files.is_empty() {
                ui.label("Aucun fichier");
            }
            for (index, f) in files.iter().take(6).enumerate() {
                if index > 0 {
                    ui.separator();
                }
                self.file_row(ui, f, false);
            }
        });
        ui.add_space(12.);
        ui.columns(2, |cols| {
            let ui = &mut cols[0];
            card(ui).show(ui, |ui| {
                ui.set_width(ui.available_width());
                ui.label(theme::title("Espace disponible", 17.));
                ui.label(
                    theme::title(size((self.usage.1 - self.usage.0).max(0)), 24.)
                        .color(theme::primary(ui)),
                );
                ui.separator();
                self.storage(ui);
                if button(ui, "Gérer mes partages", false) {
                    self.switch(2);
                }
            });
            let ui = &mut cols[1];
            card(ui).show(ui, |ui| {
                ui.set_width(ui.available_width());
                ui.label(theme::title("Activité récente", 17.));
                ui.separator();
                let events = rows(&self.cloud.data, "activity");
                if events.is_empty() {
                    ui.label("Aucune activité.");
                }
                for e in events {
                    ui.label(activity(text(&e, "action")));
                    ui.label(
                        R::new(text(&e, "created_at"))
                            .color(theme::muted(ui))
                            .size(12.),
                    );
                }
            });
        });
    }
    fn file_row(&mut self, ui: &mut egui::Ui, f: &Value, grid: bool) {
        let name = text(f, "original_name");
        let id = num(f, "id");
        let owner = text(f, "uploader_name");
        let bytes = num(f, "file_size");
        let ts = f["local_date"]
            .as_str()
            .unwrap_or_else(|| text(f, "uploaded_at"));
        let ext = name.rsplit('.').next().unwrap_or("").to_ascii_lowercase();
        let (glyph, tint) = match ext.as_str() {
            "jpg" | "png" | "jpeg" | "gif" | "webp" => ("\u{f36c}", C::from_rgb(156, 109, 255)),
            "mp4" | "mkv" | "avi" | "mov" | "webm" => ("\u{f37a}", C::from_rgb(17, 177, 240)),
            _ => ("\u{f38a}", theme::primary(ui)),
        };
        let w = ui.available_width();
        let compact = grid || w < 615.;
        let dash = self.cloud.tab == 7;
        let wide = (w > 940. || dash) && !grid;
        ui.push_id(id, |ui| {
            ui.horizontal(|ui| {
                let (r, _) = ui.allocate_exact_size(egui::vec2(38., 38.), egui::Sense::hover());
                ui.painter()
                    .rect_filled(r, 9., ui.visuals().widgets.inactive.weak_bg_fill);
                ui.painter().rect_stroke(
                    r,
                    9.,
                    ui.visuals().window_stroke,
                    egui::StrokeKind::Inside,
                );
                ui.painter().text(
                    r.center(),
                    egui::Align2::CENTER_CENTER,
                    glyph,
                    egui::FontId::proportional(19.),
                    tint,
                );
                self.miniature(ui, f, r);
                let area = w - if compact {
                    48.
                } else if dash {
                    455.
                } else if wide {
                    630.
                } else {
                    410.
                };
                ui.allocate_ui_with_layout(
                    egui::vec2(area.max(105.), 68.),
                    egui::Layout::top_down(egui::Align::Min),
                    |ui| {
                        ui.set_width(area.max(105.));
                        ui.spacing_mut().item_spacing.y = 3.;
                        ui.add(egui::Label::new(theme::title(name, 14.)).truncate())
                            .on_hover_text(name);
                        ui.add(
                            egui::Label::new(
                                R::new(format!(
                                    "Ajouté le {} · {}",
                                    ts,
                                    if f["risk_level"] == "elevated" {
                                        "Risque élevé"
                                    } else {
                                        "Non analysé"
                                    }
                                ))
                                .size(12.)
                                .color(theme::muted(ui)),
                            )
                            .truncate(),
                        );
                        if let Some(hash) = f["sha256"].as_str() {
                            if ui
                                .add(
                                    egui::Label::new(
                                        R::new("\u{f285}  SHA-256")
                                            .size(12.)
                                            .color(theme::muted(ui)),
                                    )
                                    .sense(egui::Sense::click()),
                                )
                                .on_hover_text(format!("{hash}\nCliquer pour copier"))
                                .clicked()
                            {
                                ui.ctx().copy_text(hash.into());
                                self.notice = "SHA-256 copié".into();
                            }
                        }
                    },
                );
                if !compact {
                    ui.add_sized([80., 30.], egui::Label::new(R::new(size(bytes)).size(13.)));
                    if !dash {
                        if owner == self.account {
                            self.photo_ui(ui, 28.);
                        } else {
                            theme::avatar(ui, owner, 28.);
                        }
                        ui.add_sized(
                            [if wide { 130. } else { 60. }, 30.],
                            egui::Label::new(R::new(owner).size(13.).color(theme::muted(ui)))
                                .truncate(),
                        );
                    }
                    if wide {
                        ui.add_sized(
                            [118., 45.],
                            egui::Label::new(R::new(ts.replace(' ', "\n")).size(13.)),
                        );
                    }
                    ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                        ui.allocate_ui_with_layout(
                            egui::vec2(if wide { 155. } else { 112. }, 32.),
                            egui::Layout::left_to_right(egui::Align::Center).with_main_wrap(true),
                            |ui| self.file_actions(ui, f),
                        );
                    });
                }
            });
            if compact {
                ui.label(R::new(format!("{}   ·   {owner}", size(bytes))).color(theme::muted(ui)));
                ui.horizontal_wrapped(|ui| self.file_actions(ui, f));
            }
        });
    }
    fn file_actions(&mut self, ui: &mut egui::Ui, f: &Value) {
        ui.spacing_mut().item_spacing = egui::vec2(5., 2.);
        ui.spacing_mut().button_padding = egui::vec2(4., 4.);
        let id = num(f, "id");
        let name = text(f, "original_name");
        let safe = f["risk_level"] != "elevated";
        let media = media::kind(f).is_some();
        ui.add_enabled_ui(safe && (media || num(f, "file_size") <= 8388608), |ui| {
            if theme::icon(ui, "\u{f341}", "Aperçu", false) {
                if media {
                    self.cloud.media.expanded = f.clone()
                } else {
                    self.download(f, true);
                }
            }
        });
        if theme::icon(ui, "\u{f30a}", "Télécharger", false) {
            if safe {
                self.download(f, false)
            } else {
                self.action("download", id, name)
            }
        }
        for (op, label, glyph) in [
            ("share", "Partager", "\u{f52e}"),
            ("rename", "Renommer", "\u{f4cb}"),
            ("move", "Déplacer", "\u{f3d5}"),
            ("delete", "Supprimer", "\u{f5de}"),
        ] {
            if self.cloud.tab == 7 && matches!(op, "rename" | "move") {
                continue;
            }
            if theme::icon(ui, glyph, label, false) {
                self.action(op, id, name);
            }
        }
    }
    fn shares(&mut self, ui: &mut egui::Ui) {
        ui.horizontal(|ui| {
            ui.label(theme::title("Partages", 34.));
            ui.with_layout(egui::Layout::right_to_left(egui::Align::Center), |ui| {
                if button(ui, "\u{f3d8}  Mes fichiers", true) {
                    self.switch(1);
                }
            });
        });
        ui.add_space(13.);
        ui.horizontal(|ui| {
            for (b, k, label) in [
                (false, "links", "\u{f470}   Liens"),
                (true, "shared", "\u{f3d8}   Dossiers"),
            ] {
                let r = ui.selectable_label(
                    self.cloud.shared == b,
                    format!("{label}    {}", rows(&self.cloud.data, k).len()),
                );
                if r.clicked() {
                    self.cloud.shared = b;
                    self.cloud.filter = 0;
                    self.cloud.search.clear();
                }
                if self.cloud.shared == b {
                    ui.painter().hline(
                        r.rect.x_range(),
                        r.rect.bottom() + 2.,
                        egui::Stroke::new(3_f32, theme::primary(ui)),
                    );
                }
            }
        });
        ui.separator();
        let folders = self.cloud.shared;
        let entries = rows(&self.cloud.data, if folders { "shared" } else { "links" });
        ui.add_space(10.);
        if entries.is_empty() {
            card(ui).fill(theme::nav_fill(ui.ctx())).inner_margin(32).show(ui,|ui|{
                ui.set_width(ui.available_width());
                ui.vertical_centered(|ui|{
                    badge(ui,if folders{"\u{f3d8}"}else{"\u{f470}"},theme::primary(ui),58.);
                    ui.add_space(8.);
                    ui.label(theme::title(if folders{"Aucun dossier partagé"}else{"Aucun lien de partage"},17.));
                    ui.label(R::new(if folders{"Partagez un dossier depuis la page Fichiers pour accorder un accès en lecture ou en écriture."}else{"Créez un lien depuis la page Fichiers pour partager un fichier."}).color(theme::muted(ui)));
                    ui.add_space(10.);
                    if button(ui,"\u{f3d8}   Parcourir mes fichiers",false){self.switch(1);}
                });
            });
            return;
        }
        let filters: &[&str] = if folders {
            &["Tous les accès", "Accès accordés", "Accès reçus"]
        } else {
            &[
                "Tous les liens",
                "Actifs",
                "Expirés",
                "Limite atteinte",
                "Indisponibles",
            ]
        };
        ui.horizontal(|ui| {
            ui.add(
                egui::TextEdit::singleline(&mut self.cloud.search)
                    .margin(12.)
                    .desired_width((ui.available_width() - 226.).max(95.))
                    .hint_text(if folders {
                        "Dossier ou personne…"
                    } else {
                        "Rechercher un fichier…"
                    }),
            );
            ui.spacing_mut().interact_size.y = 41.;
            egui::ComboBox::from_id_salt("filter")
                .width(183.)
                .selected_text(filters[self.cloud.filter])
                .show_ui(ui, |ui| {
                    for (i, f) in filters.iter().enumerate() {
                        ui.selectable_value(&mut self.cloud.filter, i, *f);
                    }
                });
        });
        ui.add_space(8.);
        let q = self.cloud.search.to_lowercase();
        let mut found = false;
        if !self.cloud.shared {
            for l in rows(&self.cloud.data, "links") {
                let id = num(&l, "id");
                let name = text(&l, "original_name");
                let state = share_state(&l);
                if (self.cloud.filter != 0 && self.cloud.filter != state)
                    || !name.to_lowercase().contains(&q)
                {
                    continue;
                }
                found = true;
                card(ui).inner_margin(18).show(ui, |ui| {
                    ui.set_width(ui.available_width());
                    ui.horizontal_wrapped(|ui| {
                        ui.label(R::new("\u{f38a}").size(26.).color(theme::primary(ui)));
                        ui.allocate_ui_with_layout(
                            egui::vec2((ui.available_width() - 345.).max(180.), 48.),
                            egui::Layout::top_down(egui::Align::Min),
                            |ui| {
                                ui.set_width(ui.available_width());
                                ui.add(egui::Label::new(theme::title(name, 15.)).truncate())
                                    .on_hover_text(name);
                                let date = l["local_date"]
                                    .as_str()
                                    .unwrap_or_else(|| text(&l, "expires_at"));
                                ui.label(
                                    R::new(format!(
                                        "{}    ·    {}",
                                        ["", "Actif", "Expiré", "Limite atteinte", "Indisponible"]
                                            [state],
                                        date
                                    ))
                                    .size(12.)
                                    .color(theme::muted(ui)),
                                );
                            },
                        );
                        ui.label(format!("\u{f30a}   {}", num(&l, "download_count")))
                            .on_hover_text("Téléchargements");
                        if num(&l, "password_protected") == 1 {
                            ui.label("Protégé");
                        }
                        if state == 1 && button(ui, "\u{f290}  Copier le lien", true) {
                            self.action("", id, name);
                            self.cloud.link = link(text(&l, "token"));
                        }
                        if button(ui, "Gérer", false) {
                            self.action("manage", id, name);
                            self.cloud.limit = num(&l, "download_limit") as i32;
                        }
                    });
                });
            }
            if !found {
                ui.label("Aucun résultat");
            }
            return;
        }
        for f in entries {
            let name = text(&f, "folder_name");
            let scope = if f["owner_name"] == self.account {
                1
            } else {
                2
            };
            if (self.cloud.filter != 0 && self.cloud.filter != scope)
                || !["folder_name", "owner_name", "recipient_name"]
                    .iter()
                    .any(|k| text(&f, k).to_lowercase().contains(&q))
            {
                continue;
            }
            found = true;
            card(ui).inner_margin(18).show(ui, |ui| {
                ui.set_width(ui.available_width());
                ui.horizontal_wrapped(|ui| {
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
                });
            });
        }
        if !found {
            ui.label("Aucun résultat");
        }
    }
    fn anchor(&mut self, ui: &mut egui::Ui, title: &str) {
        if self.cloud.anchor == Some(title) {
            ui.scroll_to_cursor(Some(egui::Align::Min));
            self.cloud.anchor = None;
        }
    }
    fn account_ui(&mut self, ui: &mut egui::Ui) {
        card(ui).show(ui, |ui| {
            ui.set_width(ui.available_width());
            ui.horizontal_wrapped(|ui| {
                self.photo_ui(ui, 96.);
                ui.vertical(|ui| {
                    ui.set_width(220.);
                    ui.label(theme::title(&self.account, 24.));
                    ui.label(
                        R::new(format!(
                            "Membre depuis le {}",
                            text(&self.cloud.data["profile"], "created_at")
                                .split(' ')
                                .next()
                                .unwrap_or_default()
                        ))
                        .color(theme::muted(ui)),
                    );
                    ui.label(format!("{} utilisés", size(self.usage.0)));
                });
                ui.vertical(|ui| {
                    ui.horizontal_wrapped(|ui| {
                        if button(ui, "\u{f220}  Choisir une photo", false) {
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
                    });
                    ui.label(
                        R::new("JPEG, PNG ou WebP · 2 Mo maximum")
                            .size(12.)
                            .color(theme::muted(ui)),
                    );
                });
            });
        });
        ui.add_space(12.);
        self.anchor(ui, "Apparence");
        card(ui).show(ui, |ui| {
            ui.set_width(ui.available_width());
            ui.label(theme::title("Apparence", 19.));
            ui.label(R::new("Studio   •   Affichage sur ce PC").color(theme::muted(ui)));
            ui.columns(2, |cols| {
                for (ui, light) in cols.iter_mut().zip([false, true]) {
                    let active = self.profile.light == light;
                    let (r, response) = ui.allocate_exact_size(
                        egui::vec2(ui.available_width(), 102.),
                        egui::Sense::click(),
                    );
                    let bg = if light {
                        C::from_rgb(237, 244, 250)
                    } else {
                        C::from_rgb(9, 20, 33)
                    };
                    let ink = if light {
                        C::from_rgb(18, 44, 66)
                    } else {
                        C::WHITE
                    };
                    let accent = if light {
                        C::from_rgb(0, 106, 131)
                    } else {
                        C::from_rgb(88, 230, 245)
                    };
                    let p = ui.painter();
                    p.rect_filled(r, 10., bg);
                    for i in 0..4 {
                        let y = r.top() + 13. + i as f32 * 13.;
                        for (x, w) in [(0.05, 0.17), (0.3, 0.39), (0.78, 0.16)] {
                            p.rect_filled(
                                egui::Rect::from_min_size(
                                    egui::pos2(r.left() + x * r.width(), y),
                                    egui::vec2(r.width() * w, 5.),
                                ),
                                3.,
                                if i == 1 {
                                    accent
                                } else {
                                    ink.gamma_multiply(0.18)
                                },
                            );
                        }
                    }
                    p.text(
                        r.left_bottom() + egui::vec2(14., -19.),
                        egui::Align2::LEFT_CENTER,
                        if light {
                            "Studio clair"
                        } else {
                            "Studio sombre"
                        },
                        egui::FontId::proportional(15.),
                        ink,
                    );
                    if active || response.hovered() {
                        p.rect_stroke(
                            r,
                            10.,
                            egui::Stroke::new(
                                if active { 2_f32 } else { 1_f32 },
                                theme::primary(ui),
                            ),
                            egui::StrokeKind::Inside,
                        );
                    }
                    if response
                        .on_hover_cursor(egui::CursorIcon::PointingHand)
                        .clicked()
                    {
                        self.profile.light = light;
                        let _ = self.save();
                    }
                }
            });
        });
        ui.add_space(12.);
        self.anchor(ui, "Compte");
        card(ui).show(ui, |ui| {
            ui.set_width(ui.available_width());
            ui.label(theme::title("Informations du compte", 19.));
            ui.label(text(&self.cloud.data["profile"], "email"));
            ui.horizontal_wrapped(|ui| {
                if button(ui, "\u{f4cb}   Modifier le pseudo", false) {
                    self.action("pseudo", 0, "");
                    self.cloud.name = self.account.clone();
                }
                if button(ui, "\u{f44f}   Créer une clé API", true) {
                    self.action("newKey", 0, "");
                    self.cloud.scope = "upload".into();
                    self.cloud.days = 30;
                }
            });
        });
        ui.add_space(12.);
        self.anchor(ui, "Sécurité");
        card(ui).show(ui,|ui|{
            ui.set_width(ui.available_width());
            ui.label(theme::title("\u{f52e}   Sécurité",19.));
            ui.label(R::new("Les changements d’adresse et de mot de passe déconnectent vos appareils.").color(theme::muted(ui)));
            let has_pass=num(&self.cloud.data["profile"],"password_auth_enabled")==1;
            if has_pass{
                ui.horizontal_wrapped(|ui|{
                    if button(ui,"Modifier le mot de passe",false){self.action("changePassword",0,"");}
                    if button(ui,"Changer d’adresse",false){self.action("changeEmail",0,"");}
                    if button(ui,"Confirmer l’adresse",false){self.action("confirmEmail",0,"");}
                });
            }
            ui.separator();
            if self.cloud.data["google"]==true{
                ui.label("Google est associé à ce compte.");
                if has_pass && button(ui,"Dissocier Google",false){self.action("unlinkGoogle",0,"");}
                if !has_pass {ui.label("Une réauthentification Google est nécessaire pour créer un mot de passe ou supprimer ce compte.");}
            }else{ui.label("Aucun compte Google associé.");}
            if has_pass && self.cloud.data["protected"]==false && theme::action(ui,"Supprimer mon compte").clicked(){self.action("deleteAccount",0,"");}
        });
        ui.add_space(12.);
        self.anchor(ui, "Stockage");
        card(ui).show(ui, |ui| {
            ui.set_width(ui.available_width());
            self.storage(ui);
        });
        ui.add_space(12.);
        card(ui).show(ui, |ui| {
            ui.set_width(ui.available_width());
            for (key, title, field, op) in [
                ("devices", "Appareils", "name", "forget"),
                ("keys", "Clés API", "label", "revokeKey"),
            ] {
                ui.separator();
                self.anchor(ui, title);
                ui.label(theme::title(title, 19.));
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
            ui.label(theme::title("Groupes de synchronisation", 19.));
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
        });
        ui.add_space(12.);
        self.anchor(ui, "Activité récente");
        journal(ui, &self.cloud.data);
    }
    fn upload(&mut self) {
        let Some(paths) = rfd::FileDialog::new().pick_files() else {
            return;
        };
        self.upload_paths(paths);
    }
    fn upload_paths(&mut self, paths: Vec<PathBuf>) {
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

fn share_state(link: &Value) -> usize {
    let now = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .unwrap_or_default()
        .as_secs() as i64;
    match text(link, "status") {
        "deleted" => 4,
        "expired" => 2,
        _ if num(link, "end") > 0 && num(link, "end") <= now => 2,
        "limited" => 3,
        _ => 1,
    }
}
#[test]
fn link_status_priority() {
    assert_eq!(share_state(&json!({"status":"deleted","end":1})), 4);
    assert_eq!(share_state(&json!({"status":"active","end":1})), 2);
    assert_eq!(share_state(&json!({"status":"limited"})), 3);
    assert_eq!(share_state(&json!({"status":"active"})), 1);
}

#[cfg(test)]
#[tokio::test]
async fn native_screens_and_modals() -> Result<()> {
    let dir = tempfile::tempdir()?;
    let (tx, rx) = mpsc::channel();
    let mut app = desktop_state(
        dir.path().into(),
        Profile::default(),
        tx,
        rx,
        Default::default(),
    )?;
    app.admin = true;
    app.account = "Test".into();
    let ctx = egui::Context::default();
    theme::fonts(&ctx);
    for (width, dark) in [(540., true), (720., false), (1250., true), (1250., false)] {
        for (tab, actions) in [
            (7, &[""][..]),
            (6, &[""]),
            (
                1,
                &[
                    "",
                    "share",
                    "shareFolder",
                    "permission",
                    "rename",
                    "delete",
                    "move",
                    "deleteFolder",
                    "download",
                    "leave",
                    "unshare",
                    "deleteGroup",
                    "refreshGroup",
                    "leaveGroup",
                ],
            ),
            (
                2,
                &["", "manage", "settings", "expiry", "history", "revoke"],
            ),
            (
                3,
                &[
                    "",
                    "newKey",
                    "removeAvatar",
                    "revokeKey",
                    "forget",
                    "pseudo",
                    "changeEmail",
                    "changePassword",
                    "confirmEmail",
                    "unlinkGoogle",
                    "deleteAccount",
                ],
            ),
            (4, &[""]),
            (5, &[""]),
            (8, &["", "folder"]),
            (
                9,
                &[
                    "",
                    "quota",
                    "role",
                    "deleteUser",
                    "ban",
                    "unban",
                    "controls",
                ],
            ),
        ] {
            app.cloud.tab = tab;
            app.cloud.data = json!({"folders":[{"id":1,"name":"Documents de travail"}],"files":[{"id":2,"original_name":"rapport.pdf"}],"links":[{"id":3,"original_name":"rapport.pdf"}],"profile":{"password_auth_enabled":1},"activity":[{"action":"upload","pseudo":"Test","details":"rapport.pdf"}]});
            app.cloud.data["accounts"] =
                json!([{"id":2,"pseudo":"Exemple","role":"user","protected":false,"banned":1}]);
            app.cloud.data["super"] = json!(true);
            app.cloud.controls = json!({"maintenance_mode":"0","maintenance_message":"Exemple"});
            for (index, action) in actions.iter().enumerate() {
                if tab == 9 {
                    app.cloud.admin_page = index;
                }
                app.action(action, 1, &"Documents".repeat(12));
                for _ in 0..2 {
                    let output = ctx.run(
                        egui::RawInput {
                            screen_rect: Some(egui::Rect::from_min_size(
                                egui::Pos2::ZERO,
                                egui::vec2(width, 650.),
                            )),
                            ..Default::default()
                        },
                        |ctx| {
                            theme::setup(ctx, "liquid", dark);
                            egui::CentralPanel::default().show(ctx, |ui| match tab {
                                4 => app.direct_ui(ui),
                                5 => app.settings(ui),
                                _ => app.cloud_ui(ui),
                            });
                            app.cloud_modal(ctx);
                        },
                    );
                    assert!(!output.shapes.is_empty());
                    assert!(!app.busy);
                }
            }
        }
    }
    Ok(())
}

fn preference(ui: &mut egui::Ui, value: &mut bool, label: &str, hint: &str) -> bool {
    ui.horizontal(|ui| {
        ui.vertical(|ui| {
            ui.set_width((ui.available_width() - 70.).max(120.));
            ui.label(theme::title(label, 16.));
            ui.label(R::new(hint).color(theme::muted(ui)).size(13.));
        });
        let (r, response) = ui.allocate_exact_size(egui::vec2(48., 26.), egui::Sense::click());
        let response = response
            .on_hover_cursor(egui::CursorIcon::PointingHand)
            .on_hover_text(label);
        if response.clicked() {
            *value = !*value;
        }
        let accent = theme::primary(ui);
        ui.painter().rect_filled(
            r,
            13.,
            if *value {
                accent
            } else {
                theme::muted(ui).gamma_multiply(0.35)
            },
        );
        let center = egui::pos2(
            if *value {
                r.right() - 13.
            } else {
                r.left() + 13.
            },
            r.center().y,
        );
        ui.painter().circle_filled(
            center,
            9.,
            if *value {
                theme::nav_fill(ui.ctx())
            } else {
                C::WHITE
            },
        );
        if response.hovered() || response.has_focus() {
            ui.painter().rect_stroke(
                r.expand(2.),
                15.,
                egui::Stroke::new(1_f32, accent),
                egui::StrokeKind::Inside,
            );
        }
        response.clicked()
    })
    .inner
}
fn metrics(ui: &mut egui::Ui, items: [(&str, String); 3]) {
    ui.columns(3, |cols| {
        for ((ui, (label, value)), icon) in cols
            .iter_mut()
            .zip(items)
            .zip(["\u{f3d8}", "\u{f412}", "\u{f130}"])
        {
            card(ui).inner_margin(16).show(ui, |ui| {
                ui.set_width(ui.available_width());
                ui.horizontal(|ui| {
                    if ui.available_width() > 224. {
                        badge(ui, icon, theme::primary(ui), 46.);
                    }
                    ui.vertical(|ui| {
                        ui.label(R::new(label).size(13.).color(theme::muted(ui)));
                        ui.label(theme::title(value, 23.));
                    });
                });
            });
        }
    });
    ui.add_space(12.);
}
fn journal(ui: &mut egui::Ui, data: &Value) {
    card(ui).show(ui, |ui| {
        ui.set_width(ui.available_width());
        ui.label(theme::title("Activité récente", 21.));
        let events = rows(data, "activity");
        if events.is_empty() {
            ui.label("Aucune activité enregistrée.");
        }
        for e in events {
            ui.separator();
            ui.horizontal(|ui| {
                let icon = match text(&e, "action") {
                    "upload" => "\u{f297}",
                    "share" => "\u{f470}",
                    "delete" => "\u{f5de}",
                    _ => "\u{f4d7}",
                };
                badge(ui, icon, theme::primary(ui), 38.);
                ui.vertical(|ui| {
                    ui.horizontal_wrapped(|ui| {
                        ui.label(theme::title(activity(text(&e, "action")), 15.));
                        ui.label(R::new(text(&e, "pseudo")).color(theme::primary(ui)));
                        ui.label(
                            R::new(text(&e, "created_at"))
                                .color(theme::muted(ui))
                                .size(12.),
                        );
                    });
                    if !text(&e, "ip_address").is_empty() {
                        ui.label(
                            R::new(text(&e, "ip_address"))
                                .color(theme::muted(ui))
                                .size(12.),
                        );
                    }
                    if !text(&e, "details").is_empty() {
                        ui.add(
                            egui::Label::new(
                                R::new(text(&e, "details"))
                                    .size(13.)
                                    .color(theme::muted(ui)),
                            )
                            .wrap(),
                        );
                    }
                });
            });
        }
    });
}
fn badge(ui: &mut egui::Ui, icon: &str, tint: C, side: f32) {
    let (r, _) = ui.allocate_exact_size(egui::vec2(side, side), egui::Sense::hover());
    ui.painter().rect_filled(r, 13., tint.gamma_multiply(0.13));
    ui.painter().text(
        r.center(),
        egui::Align2::CENTER_CENTER,
        icon,
        egui::FontId::proportional(24.),
        tint,
    );
}
fn activity(value: &str) -> &str {
    match value {
        "admin_controls" => "Disponibilité du service",
        "admin_ban" => "Bannissement",
        "admin_unban" => "Fin du bannissement",
        "admin_role" => "Changement de rôle",
        "admin_quota" => "Quota de stockage",
        "admin_deleteUser" => "Compte supprimé",
        "login" => "Connexion",
        "logout" => "Déconnexion",
        "upload" => "Import de fichier",
        "download" => "Téléchargement",
        "delete" => "Suppression",
        "share" => "Partage",
        _ => value,
    }
}
