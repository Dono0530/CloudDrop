use anyhow::{ensure, Result};
use eframe::egui::{self, Color32 as C, RichText as R};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use std::{
    collections::BTreeMap,
    io::{BufRead, Write},
    path::PathBuf,
    process::{Command, Stdio},
    sync::mpsc,
    time::Duration,
};
use windows_sys::Win32::{Foundation::LocalFree, Security::Cryptography::*};
mod cloud;
mod direct;
mod experience;
mod people;
mod transfers;
mod windows;
const SITE: &str = "https://clouddrop.dono0530.online";
use super::next_delay;
mod theme;
mod update;
#[derive(Default, Serialize, Deserialize)]
struct Profile {
    #[serde(default)]
    light: bool,
    secret: String,
    folders: BTreeMap<i64, PathBuf>,
    paused: bool,
    #[serde(default)]
    manual_start: bool,
    #[serde(default)]
    upload_kib: u32,
    #[serde(default)]
    download_kib: u32,
    #[serde(default)]
    quit_on_close: bool,
    #[serde(default)]
    grid: bool,
}
fn protect(mut bytes: Vec<u8>, encode: bool) -> Result<Vec<u8>> {
    let input = CRYPT_INTEGER_BLOB {
        cbData: bytes.len() as u32,
        pbData: bytes.as_mut_ptr(),
    };
    unsafe {
        let mut out: CRYPT_INTEGER_BLOB = std::mem::zeroed();
        let ok = if encode {
            CryptProtectData(
                &input,
                std::ptr::null(),
                std::ptr::null(),
                std::ptr::null_mut(),
                std::ptr::null(),
                1,
                &mut out,
            )
        } else {
            CryptUnprotectData(
                &input,
                std::ptr::null_mut(),
                std::ptr::null(),
                std::ptr::null_mut(),
                std::ptr::null(),
                1,
                &mut out,
            )
        };
        ensure!(ok != 0, "Windows ne peut pas ouvrir cette session");
        let v = std::slice::from_raw_parts(out.pbData, out.cbData as usize).to_vec();
        LocalFree(out.pbData.cast());
        Ok(v)
    }
}
#[derive(Debug)]
struct Revoked;
impl std::fmt::Display for Revoked {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("Accès de cet appareil révoqué. Reconnectez-vous.")
    }
}
impl std::error::Error for Revoked {}
fn revoked(status: u16, data: &Value) -> bool {
    status == 401 && data["code"] == "device_revoked"
}
#[test]
fn only_explicit_revocation_ends_session() {
    assert!(!revoked(401, &json!({})));
    assert!(!revoked(403, &json!({"code":"device_revoked"})));
    assert!(revoked(401, &json!({"code":"device_revoked"})));
}
enum Event {
    Update(Result<Option<String>>),
    Copied(i64, PathBuf, PathBuf, Result<()>),
    Photo(String, Option<egui::ColorImage>),
    Picture(egui::ColorImage),
    Direct(u64, direct::Update),
    Transfers,
    Pause,
    Quit,
    Progress(String),
    UploadProgress(f32),
    Response(String, Result<Value>),
    Log(u64, String),
}
struct Desktop {
    appearance: String,
    release: String,
    restart: std::sync::Arc<std::sync::atomic::AtomicBool>,
    prompt: update::Prompt,
    invite_group: i64,
    import_after_list: bool,
    home: PathBuf,
    profile: Profile,
    photo: Option<egui::TextureHandle>,
    photo_key: String,
    sync_action: Option<(i64, bool, String)>,
    tray_status: Option<[tray_icon::menu::MenuItem; 3]>,
    last_tip: String,
    active_files: BTreeMap<u64, transfers::Live>,
    inventory: transfers::Inventory,
    refresh_sync: bool,
    recent_file: Option<transfers::Live>,
    repaint: Option<egui::Context>,
    admin: bool,
    check_update: std::sync::Arc<tokio::sync::Notify>,
    account: String,
    tray: Option<tray_icon::TrayIcon>,
    watcher: Option<notify::RecommendedWatcher>,
    hidden_start: u8,
    reconnect: Option<std::time::Instant>,
    quitting: bool,
    cloud: cloud::Cloud,
    direct: direct::Direct,
    email: String,
    nonce: String,
    code: String,
    pass: String,
    history: transfers::History,
    groups: Vec<Value>,
    invitations: Vec<Value>,
    usage: (i64, i64),
    recipients: BTreeMap<i64, (people::Picker, bool)>,
    members: Vec<Value>,
    device: i64,
    choice: Option<(i64, PathBuf)>,
    busy: bool,
    progress: Option<f32>,
    notice: String,
    status: String,
    tx: mpsc::Sender<Event>,
    rx: mpsc::Receiver<Event>,
    child: Option<(mpsc::Sender<()>, std::thread::JoinHandle<()>)>,
    gen: u64,
    client: reqwest::Client,
    rt: tokio::runtime::Handle,
}
impl Drop for Desktop {
    fn drop(&mut self) {
        self.stop();
    }
}
impl Desktop {
    fn stop(&mut self) {
        self.active_files.clear();
        self.recent_file = None;
        self.gen += 1;
        if let Some((stop, thread)) = self.child.take() {
            let _ = stop.send(());
            let _ = thread.join();
        }
    }
    fn save(&self) -> Result<()> {
        let temp = tempfile::NamedTempFile::new_in(&self.home)?;
        std::fs::write(
            temp.path(),
            protect(serde_json::to_vec(&self.profile)?, true)?,
        )?;
        temp.persist(self.home.join("session.dat"))?;
        Ok(())
    }
    fn start(&mut self) -> Result<()> {
        self.stop();
        self.save()?;
        self.status = if self.profile.paused {
            "En pause"
        } else {
            "Aucun dossier actif"
        }
        .into();
        if self.profile.paused || self.profile.folders.is_empty() {
            return Ok(());
        }
        let cfg = self.home.join("agent.json");
        let folders: Vec<_> = self
            .profile
            .folders
            .iter()
            .map(|(id, path)| json!({"group_id":id,"root":path}))
            .collect();
        std::fs::write(
            &cfg,
            serde_json::to_vec(
                &json!({"server":SITE,"token_file":"-","state_dir":self.home.join(format!("index-{}",self.device)),"folders":folders,"upload_kib":self.profile.upload_kib,"download_kib":self.profile.download_kib}),
            )?,
        )?;
        let exe = std::env::current_exe()?;
        let key = format!("cds_{:x}", Sha256::digest(self.profile.secret.as_bytes()));
        let tx = self.tx.clone();
        let repaint = self.repaint.clone();
        let gen = self.gen;
        let (stop, rx) = mpsc::channel();
        let thread = std::thread::spawn(move || {
            let mut delay = 2;
            loop {
                let mut cmd = Command::new(&exe);
                cmd.arg("--config")
                    .arg(&cfg)
                    .arg("run")
                    .stdin(Stdio::piped())
                    .stderr(Stdio::piped());
                if let Ok(mut child) = cmd.spawn() {
                    let (send, lines) = mpsc::sync_channel(64);
                    let stderr = child.stderr.take().unwrap();
                    std::thread::spawn(move || {
                        for line in std::io::BufReader::new(stderr)
                            .lines()
                            .map_while(Result::ok)
                        {
                            if send.send(line).is_err() {
                                break;
                            }
                        }
                    });
                    if child
                        .stdin
                        .take()
                        .unwrap()
                        .write_all(key.as_bytes())
                        .is_ok()
                    {
                        let mut last = std::time::Instant::now();
                        while last.elapsed() < Duration::from_secs(900) {
                            if rx.try_recv().is_ok() {
                                let _ = child.kill();
                                let _ = child.wait();
                                return;
                            }
                            match lines.recv_timeout(Duration::from_secs(1)) {
                                Ok(line) => {
                                    last = std::time::Instant::now();
                                    if line == "SYNC_PROGRESS" {
                                        continue;
                                    }
                                    if line == "SYNC_OK" {
                                        delay = 2;
                                    }
                                    let _ = tx.send(Event::Log(gen, line));
                                    if let Some(ctx) = &repaint {
                                        ctx.request_repaint();
                                    }
                                }
                                Err(mpsc::RecvTimeoutError::Disconnected) => break,
                                Err(_) => {}
                            }
                        }
                    }
                    let _ = child.kill();
                    let _ = child.wait();
                }
                let _ = tx.send(Event::Log(
                    gen,
                    format!("Moteur interrompu • Redémarrage dans {delay} s"),
                ));
                if rx.recv_timeout(Duration::from_secs(delay)).is_ok() {
                    return;
                }
                delay = next_delay(delay);
            }
        });
        self.child = Some((stop, thread));
        self.status = "Synchronisation en cours…".into();
        Ok(())
    }
    fn request(&mut self, op: &str, mut body: Value) {
        if self.busy {
            return;
        }
        self.busy = true;
        self.notice.clear();
        body["op"] = json!(op);
        body["secret"] = json!(self.profile.secret);
        let req = self
            .client
            .post(format!("{SITE}/php/desktop.php"))
            .json(&body);
        let tx = self.tx.clone();
        let op = op.to_owned();
        self.rt.spawn(async move {
            let result = async {
                let retry = req.try_clone();
                let mut r = req
                    .send()
                    .await
                    .map_err(|_| anyhow::anyhow!("Serveur inaccessible. Vérifiez la connexion."))?;
                if r.status().as_u16() == 401 && op != "nativeLogin" {
                    if let Some(retry) = retry {
                        tokio::time::sleep(Duration::from_millis(750)).await;
                        r = retry.send().await?;
                    }
                }
                let status = r.status().as_u16();
                let msg = match r.status().as_u16() {
                    401 if op == "nativeLogin" => {
                        "Code incorrect ou expiré. Demandez un nouveau code."
                    }
                    401 => "Session à vérifier. Nouvelle tentative automatique.",
                    400 if op == "nativeCode" => {
                        "Adresse incorrecte ou envoi de code indisponible."
                    }
                    409 => "Ce dossier existe déjà. Choisissez-le dans la liste.",
                    429 => "Trop de demandes. Réessayez plus tard.",
                    403 => "Accès refusé.",
                    _ => "Service indisponible. Réessayez.",
                };
                if !r.status().is_success() {
                    let data = r.json::<Value>().await.unwrap_or_default();
                    if revoked(status, &data) {
                        return Err(Revoked.into());
                    }
                    anyhow::bail!("{}", data["error"].as_str().unwrap_or(msg));
                }
                Ok(r.json::<Value>().await?)
            }
            .await;
            let _ = tx.send(Event::Response(op, result));
        });
    }
    fn receive(&mut self, op: String, v: Value) -> Result<()> {
        match op.as_str() {
            "nativeCode" => {
                self.nonce = v["nonce"].as_str().unwrap_or_default().into();
                self.code.clear();
            }
            "nativeLogin" => {
                self.nonce.clear();
                self.code.clear();
                self.email.clear();
                self.pass.clear();
                self.profile = Profile {
                    light: self.profile.light,
                    ..Profile::default()
                };
                self.profile.secret = v["secret"]
                    .as_str()
                    .ok_or_else(|| anyhow::anyhow!("Session invalide"))?
                    .into();
                self.save()?;
                self.request("list", json!({}));
            }
            "syncFiles" => self.inventory.accept(v),
            "list" => {
                self.inventory = Default::default();
                if self.account.is_empty() && !self.profile.manual_start && update::installed() {
                    if let Err(e) = windows::startup(true) {
                        self.notice = e.to_string();
                    }
                }
                self.reconnect = None;
                self.appearance = v["style"].as_str().unwrap_or("graphite").into();
                self.members = v["members"].as_array().cloned().unwrap_or_default();
                self.usage = (
                    v["used"].as_i64().unwrap_or_default(),
                    v["quota"].as_i64().unwrap_or_default(),
                );
                self.device = v["device"].as_i64().unwrap();
                self.load_photo(&v);
                self.admin = v["admin"] == true;
                self.account = v["account"].as_str().unwrap().into();
                self.invitations = v["invitations"].as_array().cloned().unwrap_or_default();
                self.groups = v["groups"].as_array().unwrap().clone();
                let count = self.profile.folders.len();
                self.profile.folders.retain(|id, _| {
                    self.groups
                        .iter()
                        .any(|g| g["id"] == *id && g["linked"] != 0)
                });
                if self.child.is_none() || count != self.profile.folders.len() {
                    self.start()?;
                }
            }
            "invitation" => {
                self.recipients.clear();
                self.request("list", json!({}));
            }
            "attach" | "create" | "join" => {
                let (_, path) = self.choice.take().unwrap();
                self.profile.folders.insert(v["id"].as_i64().unwrap(), path);
                self.start()?;
                self.request("list", json!({}));
            }
            "deleteGroup" | "leaveGroup" => {
                self.cloud.tab = 0;
                self.sync_action = None;
                self.request("list", json!({}));
            }
            "detach" => {
                self.profile
                    .folders
                    .remove(&v["id"].as_i64().unwrap_or_default());
                self.start()?;
                self.request("list", json!({}));
            }
            "deleteAccount" | "unlinkGoogle" | "confirmEmail" => {
                self.receive("logout".into(), Value::Null)?;
                self.notice = if op == "deleteAccount" {
                    "Compte supprimé."
                } else {
                    "Compte mis à jour. Reconnectez-vous."
                }
                .into();
            }
            "changePassword" => {
                self.receive("logout".into(), Value::Null)?;
                self.notice =
                    "Mot de passe modifié. Reconnectez-vous pour réactiver la synchronisation."
                        .into();
            }
            "logout" => {
                self.reconnect = None;
                self.stop();
                self.photo = None;
                self.photo_key.clear();
                self.sync_action = None;
                self.account.clear();
                self.admin = false;
                self.history = Default::default();
                self.inventory = Default::default();
                self.refresh_sync = false;
                self.cloud = cloud::Cloud::default();
                self.direct = Default::default();
                let _ = windows::startup(false);
                self.groups.clear();
                self.invitations.clear();
                self.recipients.clear();
                self.profile = Profile::default();
                self.choice = None;
                self.save()?;
            }
            _ => self.cloud_response(&op, v),
        }
        Ok(())
    }
    fn pick(&mut self, id: i64) {
        if let Some(path) = rfd::FileDialog::new()
            .set_title("Choisir un dossier local")
            .pick_folder()
        {
            let overlaps = |other: &PathBuf| path.starts_with(other) || other.starts_with(&path);
            if path.parent().is_none()
                || overlaps(&self.home)
                || self.profile.folders.values().any(overlaps)
            {
                self.notice = "Choisissez un dossier dédié, hors des dossiers déjà liés.".into();
                return;
            }
            self.notice.clear();
            self.sync_action = None;
            if self.profile.folders.contains_key(&id)
                && !std::fs::read_dir(&path).is_ok_and(|mut dir| dir.next().is_none())
            {
                self.notice = "Choisissez un dossier vide pour la nouvelle copie.".into();
                return;
            }
            self.choice = Some((id, path));
        }
    }
}
fn button(ui: &mut egui::Ui, label: &str, main: bool) -> bool {
    let v = ui.visuals();
    let dark = v.dark_mode;
    let ink = if main {
        if dark {
            C::from_rgb(17, 21, 32)
        } else {
            C::WHITE
        }
    } else {
        v.text_color()
    };
    let accent = theme::primary(ui);
    let fill = if main {
        accent
    } else {
        if dark {
            C::from_rgb(19, 40, 58)
        } else {
            C::WHITE
        }
    };
    let radius = 9.;
    let danger = matches!(
        label,
        "Supprimer définitivement" | "Bannir" | "Révoquer" | "Dissocier"
    );
    let (ink, fill) = if danger {
        (C::WHITE, C::from_rgb(180, 41, 61))
    } else {
        (ink, fill)
    };
    let stroke = if main {
        egui::Stroke::NONE
    } else {
        v.window_stroke
    };
    ui.add(
        egui::Button::new(theme::title(label, 13.5).color(ink))
            .min_size(egui::vec2(0., 38.))
            .fill(fill)
            .stroke(stroke)
            .corner_radius(radius),
    )
    .clicked()
}
fn card(ui: &egui::Ui) -> egui::Frame {
    let v = ui.visuals();
    egui::Frame::new()
        .fill(v.panel_fill)
        .stroke(v.window_stroke)
        .inner_margin(24)
        .corner_radius(v.window_corner_radius)
}
impl eframe::App for Desktop {
    fn update(&mut self, ctx: &egui::Context, _: &mut eframe::Frame) {
        use egui::ViewportCommand as V;
        if self.tray.is_some() && !self.quitting {
            if !self.profile.quit_on_close && ctx.input(|i| i.viewport().close_requested()) {
                ctx.send_viewport_cmd(V::CancelClose);
                ctx.send_viewport_cmd(V::Visible(false));
            }
            if self.hidden_start > 0 && !self.notice.is_empty() {
                self.hidden_start = 0;
            }
            if self.hidden_start > 0 && !self.busy && self.notice.is_empty() {
                self.hidden_start -= 1;
                if self.hidden_start == 0 {
                    ctx.send_viewport_cmd(V::Visible(false));
                }
                ctx.request_repaint();
            }
        }
        if self
            .reconnect
            .is_some_and(|t| std::time::Instant::now() >= t)
            && self.nonce.is_empty()
            && !self.busy
            && self.account.is_empty()
        {
            self.reconnect = None;
            self.request("list", json!({}));
        }
        while let Ok(event) = self.rx.try_recv() {
            match event {
                Event::Update(result) => {
                    self.release = match result {
                        Ok(Some(v)) => {
                            self.prompt.ready(v.clone());
                            format!("Version {v} prête")
                        }
                        Ok(None) => format!("Version {} • À jour", update::VERSION),
                        Err(_) => format!("Version {} • Vérification différée", update::VERSION),
                    }
                }
                Event::Transfers if !self.busy && !self.account.is_empty() => {
                    self.switch(0);
                }
                Event::Quit => {
                    self.quitting = true;
                    ctx.send_viewport_cmd(V::Close);
                }
                Event::Pause if !self.busy && !self.account.is_empty() => {
                    self.profile.paused = !self.profile.paused;
                    if let Err(e) = self.start() {
                        self.notice = e.to_string();
                    }
                }
                Event::Copied(id, old, new, result) => {
                    self.busy = false;
                    self.choice = None;
                    self.notice=match result.and_then(|_|self.bind_copy(id,old,new)){
                        Ok(())=>"Nouvel emplacement actif. L’ancienne copie est conservée hors synchronisation.".into(),
                        Err(error)=>format!("Changement annulé : {error}. Le dossier initial reste associé."),
                    };
                    if let Err(e) = self.start() {
                        self.notice = e.to_string();
                    }
                }
                Event::Photo(key, image) if key == self.photo_key => {
                    self.photo =
                        image.map(|i| ctx.load_texture("Photo de profil", i, Default::default()));
                    if self.photo.is_none() {
                        self.photo_key.clear();
                    }
                }
                Event::Picture(image) => {
                    self.busy = false;
                    self.notice.clear();
                    self.cloud.picture =
                        Some(ctx.load_texture("Aperçu", image, Default::default()));
                }
                Event::Direct(g, v) => self.direct.receive(g, v),
                Event::UploadProgress(v) => self.progress = Some(v),
                Event::Progress(s) => self.notice = s,
                Event::Response(op, res) => {
                    self.progress = None;
                    if res.is_err() {
                        self.import_after_list = false;
                    }
                    if res.as_ref().is_err_and(|e| e.is::<Revoked>()) {
                        self.receive("logout".into(), Value::Null)
                            .unwrap_or_else(|_| self.stop());
                    } else if op == "list" && res.is_err() && self.account.is_empty() {
                        self.reconnect = Some(std::time::Instant::now() + Duration::from_secs(30));
                    }
                    if op == "nativeLogin" && res.is_err() {
                        self.pass.clear();
                        self.code.clear();
                    }
                    self.busy = false;
                    if let Err(e) = res.and_then(|v| self.receive(op, v)) {
                        self.notice = e.to_string();
                        self.choice = None;
                    }
                }
                Event::Log(g, s) if g == self.gen => {
                    if let Some(event) = s.strip_prefix("SYNC_FILE ") {
                        self.transfer_event(event);
                        continue;
                    }
                    if s.starts_with("Moteur interrompu") {
                        self.active_files.clear();
                        self.recent_file = None;
                    }
                    self.status = if s == "SYNC_OK" { "À jour".into() } else { s }
                }
                _ => {}
            }
        }
        ctx.request_repaint_after(Duration::from_millis(if self.busy { 160 } else { 900 }));
        let state = if self.account.is_empty() {
            "Déconnecté"
        } else {
            &self.status
        };
        let state = state.to_owned();
        self.update_tray(&state);
        if !self.active_files.is_empty() {
            ctx.request_repaint_after(Duration::from_millis(250));
        }
        if self.refresh_sync
            && self.cloud.tab == 0
            && !self.busy
            && self.active_files.is_empty()
            && self.status == "À jour"
            && !self.account.is_empty()
            && self.inventory.group == 0
            && self.choice.is_none()
            && self.sync_action.is_none()
        {
            self.refresh_sync = false;
            self.request("list", json!({}));
        }
        let connected = !self.account.is_empty();
        if connected && matches!(self.cloud.tab, 0 | 1) && self.history.recent() {
            ctx.request_repaint_after(Duration::from_secs(1));
        }
        theme::setup(
            ctx,
            if connected {
                &self.appearance
            } else {
                "liquid"
            },
            !self.profile.light,
        );
        if connected {
            self.sidebar(ctx);
            if self.cloud.tab != 0 && !self.active_files.is_empty() {
                egui::TopBottomPanel::bottom("transfers-bar")
                    .frame(
                        egui::Frame::new()
                            .fill(theme::nav_fill(ctx))
                            .inner_margin(10),
                    )
                    .show(ctx, |ui| self.transfer_strip(ui));
            }
        }
        egui::CentralPanel::default().frame(egui::Frame::new().inner_margin(if ctx.screen_rect().width()<950.{12}else{22})).show(ctx,|ui|{
        let w=ui.available_width().min(match self.cloud.tab {4=>740.,5=>940.,2=>1320.,_=>1414.});
        let pad=(ui.available_width()-w)/2.;
        ui.scope_builder(egui::UiBuilder::new().max_rect(egui::Rect::from_min_size(ui.cursor().min+egui::vec2(pad,14.),egui::vec2(w,ui.available_height()-14.))),|ui|{
        let accent=theme::primary(ui);let muted=theme::muted(ui);
        ui.add_enabled_ui(!self.busy,|ui|{
        if !connected{
          ui.horizontal_wrapped(|ui|{
            theme::brand(ui);
            ui.with_layout(egui::Layout::right_to_left(egui::Align::Center),|ui|{
                if ui.button(if self.profile.light{"\u{f496}  Sombre"}else{"\u{f5a2}  Clair"}).clicked(){self.profile.light=!self.profile.light;let _=Desktop::save(self);}
            });
          });
          ui.add_space(((ui.available_height()-425.)*0.42).max(5.));
          ui.vertical_centered(|ui|{
             ui.label(theme::title("Vos fichiers, sur tous vos PC",34.));
             ui.label(R::new("Partagez vos fichiers et synchronisez vos dossiers en toute simplicité.").size(17.).color(muted));
             ui.add_space(21.);
             card(ui).show(ui,|ui|{
                ui.set_width(410.);
                ui.label(R::new("\u{f299}").size(49.).color(accent));
                ui.label(theme::title("Connexion à CloudDrop",23.));
                ui.add_space(10.);
                if self.reconnect.is_some(){ui.label("Reconnexion en cours…");}
                else if self.nonce.is_empty(){
                    ui.label("Utilisez l’adresse vérifiée de votre compte CloudDrop.");
                    ui.add(egui::TextEdit::singleline(&mut self.email).desired_width(355.).margin(11.).hint_text("Adresse e-mail"));
                    if ui.add_enabled_ui(self.email.contains('@'),|ui|button(ui,"Recevoir mon code",true)).inner{self.request("nativeCode",json!({"email":self.email.trim()}));}
                    ui.label(R::new("Nouveau compte ? Inscription sur clouddrop.dono0530.online/inscription").size(12.).color(muted));
                }else{
                    ui.label("Saisissez le code à huit chiffres reçu par e-mail. Il expire dans 10 minutes.");
                    ui.add(egui::TextEdit::singleline(&mut self.code).margin(10.).hint_text("Code de connexion"));
                    ui.add(egui::TextEdit::singleline(&mut self.pass).margin(10.).password(true).hint_text("Mot de passe CloudDrop"));
                    ui.label("Compte Google sans mot de passe CloudDrop ? Laissez le second champ vide.");
                    if ui.add_enabled_ui(self.code.trim().len()==8,|ui|button(ui,"Se connecter",true)).inner{
                        self.request("nativeLogin",json!({"nonce":self.nonce,"password":self.pass,"code":self.code.trim(),"pc":std::env::var("COMPUTERNAME").unwrap_or("PC".into())}));
                    }
                    if button(ui,"Changer d’adresse ou renvoyer le code",false){self.pass.clear();self.code.clear();self.nonce.clear();}
                }
         if self.reconnect.is_some() && ui.button("Changer de compte").clicked(){self.reconnect=None;}
         if self.profile.secret.starts_with("win_")&&self.nonce.is_empty()&&button(ui,"Réessayer ma session",false){self.request("list",json!({}));}
        });
        ui.add_space(12.);
        ui.label(R::new(format!("\u{f65e}    CloudDrop pour Windows    •    {}",self.release)).size(13.).color(muted));
       });
     } else {
       if self.cloud.tab==5 {self.settings(ui);return;}
       if self.cloud.tab==4 {egui::ScrollArea::vertical().show(ui,|ui|self.direct_ui(ui));return;}
       if self.cloud.tab!=0 {self.cloud_ui(ui);return;}
       ui.label(R::new("\u{f130}  ESPACE PERSONNEL").size(12.).color(accent));
       ui.label(theme::title("Synchronisation",34.));
       self.sync_overview(ui);
       ui.add_space(12.);
       ui.horizontal_wrapped(|ui|{
        if button(ui,"\u{f64d}  Ajouter un dossier",true){self.pick(0);}
        if button(ui,"\u{f116}  Actualiser",false){self.request("list",json!({}));}
        if button(ui,if self.profile.paused{"Reprendre"}else{"Pause"},false){
         self.profile.paused=!self.profile.paused;if let Err(e)=self.start(){self.notice=e.to_string();}
        }
       });
       ui.add_space(12.);
       if let Some((id,guest,name))=self.sync_action.clone(){
         card(ui).inner_margin(16).show(ui,|ui|{
           ui.set_width(ui.available_width());
           ui.label(theme::title(format!("{} « {} » ?",if guest{"Quitter"}else{"Supprimer"},name),18.));
           ui.label(if guest{"Tous vos PC quitteront ce partage. Vos fichiers locaux seront conservés."}else{"La synchronisation et son historique seront supprimés pour tous les participants. Les fichiers locaux seront conservés."});
           ui.horizontal_wrapped(|ui|{
             if button(ui,"Annuler",false){self.sync_action=None;}
             if theme::action(ui,if guest{"Confirmer le départ"}else{"Confirmer la suppression"}).clicked(){
                self.request(if guest{"leaveGroup"}else{"deleteGroup"},json!({"id":id}));
             }
           });
         });
       }
       if let Some((id,path))=self.choice.clone(){
        card(ui).show(ui,|ui|{
         ui.strong(path.display().to_string());
         if let Some(old)=self.profile.folders.get(&id).cloned(){
           ui.label(format!("Dossier actuel : {}",old.display()));
           ui.label("Choisissez un dossier vide. CloudDrop y copiera les fichiers et y reprendra la synchronisation. Fermez les fichiers ouverts. L’ancienne copie restera sur ce PC.");
           ui.horizontal_wrapped(|ui|{
             if button(ui,"Copier et synchroniser ici",true){self.copy_folder(id,old,path);}
             if button(ui,"Annuler",false){self.choice=None;}
           });
           return;
         }
         let group=self.groups.iter().find(|g|g["id"]==id);
         let guest=group.is_some_and(|g|g["guest"]==1);
         let read_only=group.is_some_and(|g|g["permission"]=="read");
         ui.label(if read_only{"Lecture seule. Les changements locaux seront mis de côté dans des copies de conflit."}else{"Les changements et suppressions seront synchronisés dans les deux sens."});
         ui.horizontal_wrapped(|ui|{
          if button(ui,"Confirmer",true){self.request(if guest{"attach"}else if id==0{"create"}else{"join"},json!({"id":id,"name":path.file_name().unwrap().to_string_lossy()}));}
          if button(ui,"Annuler",false){self.choice=None;}
         });
        });
       }
       if self.groups.is_empty() && self.choice.is_none(){
 card(ui).show(ui,|ui|{
 ui.set_width(ui.available_width());ui.vertical_centered(|ui|{
 ui.add_space(28.);ui.label(R::new("\u{f3d3}").size(49.).color(accent));
 ui.label(theme::title("Votre premier dossier partagé",22.));
 ui.label(R::new("Ajoutez un dossier ici, puis choisissez-le sur votre deuxième PC.").color(muted));
 ui.add_space(28.);
 });});
}
       egui::ScrollArea::vertical().id_salt(("sync",self.inventory.group)).max_height((ui.available_height()-if self.notice.is_empty(){0.}else{60.}).max(80.)).show(ui,|ui|{
        self.live_panel(ui);
        self.history.chart(ui);
        if self.inventory.group!=0{self.inventory_ui(ui);return;}
        let owned:Vec<_>=self.groups.iter().filter(|g|g["guest"]!=1).cloned().collect();
        if !owned.is_empty() || !self.invitations.is_empty(){
          card(ui).inner_margin(18).show(ui,|ui|{
           ui.set_width(ui.available_width());
           ui.label(theme::title("Partage entre comptes",18.));
           if let Some(first)=owned.first(){
             if !owned.iter().any(|g|g["id"]==self.invite_group){self.invite_group=first["id"].as_i64().unwrap();}
             let current=owned.iter().find(|g|g["id"]==self.invite_group).unwrap();
             ui.horizontal_wrapped(|ui|{
               ui.spacing_mut().interact_size.y=40.;
               egui::ComboBox::from_id_salt("group").width(150.).selected_text(current["name"].as_str().unwrap_or_default()).show_ui(ui,|ui|{
                 for g in &owned{ui.selectable_value(&mut self.invite_group,g["id"].as_i64().unwrap(),g["name"].as_str().unwrap_or_default());}
               });
               let id=self.invite_group;
               let (mut picker,mut write)=self.recipients.remove(&id).unwrap_or_default();
               let width=(ui.available_width()-282.).clamp(185.,400.);
               ui.allocate_ui_with_layout(egui::vec2(width,40.),egui::Layout::top_down(egui::Align::Min),|ui|{ui.set_width(width);ui.push_id(id,|ui|picker.show(self,ui,true));});
               egui::ComboBox::from_id_salt("access").width(154.).selected_text(if write{"Lecture et écriture"}else{"Lecture seule"}).show_ui(ui,|ui|{
                 ui.selectable_value(&mut write,false,"Lecture seule");
                 ui.selectable_value(&mut write,true,"Lecture et écriture");
               });
               if ui.add_enabled_ui(!picker.name.trim().is_empty(),|ui|button(ui,"Inviter",true)).inner{
                 self.request("invitation",json!({"id":id,"operation":"invite","target":picker.name.trim(),"permission":if write{"write"}else{"read"}}));
               }
               self.recipients.insert(id,(picker,write));
             });
           }
           self.invitation_list(ui);
          });ui.add_space(12.);
        }
        if !self.groups.is_empty(){ui.label(theme::title(format!("\u{f3d8}   Fichiers et dossiers     {}",self.groups.len()),18.));ui.add_space(6.);}
        for g in self.groups.clone(){
         let id=g["id"].as_i64().unwrap();
         card(ui).show(ui,|ui|{
          ui.set_width(ui.available_width());
          ui.horizontal_wrapped(|ui|{
           ui.label(R::new("\u{f3d8}").size(24.).color(accent));ui.label(theme::title(g["name"].as_str().unwrap(),18.));
           let access=match g["permission"].as_str(){
             Some("read")=>"Lecture seule".to_owned(),Some(_)=>"Lecture et écriture".to_owned(),None=>format!("{} PC",g["pcs"])
           };
           ui.label(R::new(format!("{access}  •  {} en attente",g["pending"])).color(muted));
          });
          ui.horizontal_wrapped(|ui|{
            if button(ui,"\u{f3d8}  Voir les fichiers",false){self.inventory.group=id;self.query_files(0);}
            ui.label(R::new(transfers::group_size(&g)).color(muted));
          });
          for pc in self.members.iter().filter(|pc|pc["group_id"]==id){
            ui.separator();ui.horizontal_wrapped(|ui|{
                ui.label(theme::title(pc["name"].as_str().unwrap_or("PC"),14.));
                ui.label(R::new(pc["last_sync"].as_str().unwrap_or("Premier cycle en attente")).size(12.).color(muted));
                if let Some(msg)=pc["last_error"].as_str(){ui.colored_label(ui.visuals().error_fg_color,msg);}
                else if !pc["last_sync"].is_null(){ui.label(R::new("\u{f26b}  Synchronisé").color(if ui.visuals().dark_mode{C::from_rgb(123,226,194)}else{C::from_rgb(9,113,80)}));}
            });
          }
          let guest=g["guest"]==1;
          if theme::action(ui,if guest{"Quitter le partage"}else{"Supprimer la synchronisation"}).clicked(){
              self.choice=None;
              self.sync_action=Some((id,guest,g["name"].as_str().unwrap_or_default().into()));
          }
          if let Some(path)=self.profile.folders.get(&id).cloned(){
           ui.label(path.display().to_string());
           ui.horizontal_wrapped(|ui|{
            if button(ui,"Ouvrir",false){let _=Command::new("explorer.exe").arg(path).spawn();}
            if button(ui,"Changer d’emplacement",false){self.pick(id);}
            if button(ui,"Arrêter sur ce PC",false){
              self.request("detach",json!({"id":id}));
            }
           });
          }else if button(ui,"Synchroniser sur ce PC",true){self.pick(id);}
         });ui.add_space(9.);
        }
       });
     }
    });
    if let Some(value)=self.progress{ui.add(egui::ProgressBar::new(value).fill(accent).show_percentage());}else if self.busy{ui.spinner();}
    if !self.notice.is_empty(){egui::Frame::new().fill(accent.gamma_multiply(0.12)).inner_margin(8).corner_radius(10.).show(ui,|ui|{ui.label(R::new(&self.notice).color(accent));});}
   });
        });
        if connected {
            self.cloud_modal(ctx);
        }
        self.restart_prompt(ctx);
    }
}
pub fn open() -> Result<()> {
    let home = PathBuf::from(std::env::var("LOCALAPPDATA")?).join("CloudDropNative");
    std::fs::create_dir_all(&home)?;
    let lock = std::fs::OpenOptions::new()
        .create(true)
        .write(true)
        .truncate(false)
        .open(home.join("app.lock"))?;
    if fs2::FileExt::try_lock_exclusive(&lock).is_err() {
        if std::env::args_os().len() == 1 {
            std::fs::write(home.join("show"), b"1")?;
        }
        return Ok(());
    }
    let installed = update::installed();
    if installed && update::apply(&home, false).unwrap_or(false) {
        return Ok(());
    }
    let profile = if home.join("session.dat").exists() {
        serde_json::from_slice(&protect(std::fs::read(home.join("session.dat"))?, false)?)?
    } else {
        Profile::default()
    };
    let (tx, rx) = mpsc::channel();
    let restart = std::sync::Arc::new(std::sync::atomic::AtomicBool::new(false));
    let update_dir = home.clone();
    let mut app = desktop_state(home, profile, tx, rx, restart.clone())?;
    if installed {
        update::monitor(&app);
    }
    if app.profile.secret.starts_with("win_") {
        app.request("list", json!({}));
    }
    let opts = eframe::NativeOptions {
        viewport: egui::ViewportBuilder::default()
            .with_icon(windows::icon())
            .with_inner_size([1250., 680.])
            .with_min_inner_size([720., 530.]),
        ..Default::default()
    };
    eframe::run_native(
        "CloudDrop",
        opts,
        Box::new(move |cc| {
            app.repaint = Some(cc.egui_ctx.clone());
            theme::fonts(&cc.egui_ctx);
            app.watcher = Some(windows::init(cc, &app.home)?);
            match windows::tray(cc.egui_ctx.clone(), app.tx.clone()) {
                Ok((tray, status)) => {
                    app.tray = Some(tray);
                    app.tray_status = Some(status);
                }
                Err(e) => app.notice = format!("Icône indisponible • {e}"),
            }
            Ok(Box::new(app))
        }),
    )
    .map_err(|e| anyhow::anyhow!("{e}"))?;
    drop(lock);
    if restart.load(std::sync::atomic::Ordering::Acquire)
        && installed
        && !update::apply(&update_dir, true).unwrap_or(false)
    {
        Command::new(std::env::current_exe()?).spawn()?;
    }
    Ok(())
}

impl Desktop {
    fn invitation_list(&mut self, ui: &mut egui::Ui) {
        for invite in self.invitations.clone() {
            let mine = invite["mine"] == 1;
            let status = match invite["status"].as_str() {
                Some("accepted") => "Acceptée",
                Some("declined") => "Refusée",
                _ => "En attente",
            };
            let peer = if mine { "guest" } else { "owner" };
            let write = invite["permission"] == "write";
            let access = if write {
                "Lecture et écriture"
            } else {
                "Lecture seule"
            };
            ui.horizontal_wrapped(|ui|{
 ui.strong(invite["name"].as_str().unwrap_or_default());
 ui.label(format!("{} • {status} • {access}",invite[peer].as_str().unwrap_or_default()));
 let mut act=|op:&str,label:&str|{
 if theme::action(ui,label).clicked(){
 self.request("invitation",json!({"id":invite["id"],"guest_id":invite["guest_id"],"operation":op,"permission":if write{"read"}else{"write"}}));
 }
 };
 if mine{act("rights",if write{"Limiter à la lecture"}else{"Autoriser l’écriture"});act("revoke","Révoquer");}
 else if invite["status"]=="pending"{act("accept","Accepter");act("decline","Refuser");}
 });
            ui.separator();
        }
    }
}

fn desktop_state(
    home: PathBuf,
    profile: Profile,
    tx: mpsc::Sender<Event>,
    rx: mpsc::Receiver<Event>,
    restart: std::sync::Arc<std::sync::atomic::AtomicBool>,
) -> Result<Desktop> {
    Ok(Desktop {
        restart: restart.clone(),
        prompt: Default::default(),
        invite_group: 0,
        release: format!("Version {}", update::VERSION),
        appearance: "graphite".into(),
        import_after_list: false,
        profile,
        home,
        tx,
        rx,
        client: reqwest::Client::builder()
            .redirect(reqwest::redirect::Policy::none())
            .timeout(Duration::from_secs(30))
            .build()?,
        rt: tokio::runtime::Handle::current(),
        photo: None,
        photo_key: String::new(),
        sync_action: None,
        tray_status: None,
        last_tip: String::new(),
        active_files: Default::default(),
        inventory: Default::default(),
        refresh_sync: false,
        recent_file: None,
        repaint: None,
        admin: false,
        check_update: Default::default(),
        account: String::new(),
        tray: None,
        watcher: None,
        quitting: false,
        history: Default::default(),
        email: String::new(),
        nonce: String::new(),
        code: String::new(),
        pass: String::new(),
        cloud: cloud::Cloud::default(),
        direct: Default::default(),
        reconnect: None,
        hidden_start: if std::env::args_os().len() > 1 { 2 } else { 0 },
        notice: String::new(),
        status: String::new(),
        groups: vec![],
        invitations: vec![],
        usage: (0, 0),
        recipients: BTreeMap::new(),
        members: vec![],
        device: 0,
        child: None,
        gen: 0,
        choice: None,
        busy: false,
        progress: None,
    })
}
