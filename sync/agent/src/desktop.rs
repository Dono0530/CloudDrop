use anyhow::{ensure, Result};
use eframe::egui::{self, Color32 as C, RichText as R};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use std::{
    collections::BTreeMap,
    io::{BufRead, Write},
    path::PathBuf,
    process::{Child, Command, Stdio},
    sync::mpsc,
    time::Duration,
};
use windows_sys::Win32::{Foundation::LocalFree, Security::Cryptography::*};
mod cloud;
mod direct;
mod windows;
const SITE: &str = "https://clouddrop.dono0530.online";
const SKY: C = C::from_rgb(128, 221, 255);
const NAVY: C = C::from_rgb(13, 23, 41);
const PANEL: C = C::from_rgb(27, 42, 66);
const MUTED: C = C::from_rgb(175, 193, 216);

#[derive(Default, Serialize, Deserialize)]
struct Profile {
    secret: String,
    folders: BTreeMap<i64, PathBuf>,
    paused: bool,
    #[serde(default)]
    manual_start: bool,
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
enum Event {
    Picture(egui::ColorImage),
    Direct(u64, direct::Update),
    Pause,
    Quit,
    Progress(String),
    Response(String, Result<Value>),
    Log(u64, String),
}
struct Desktop {
    home: PathBuf,
    profile: Profile,
    account: String,
    tray: Option<tray_icon::TrayIcon>,
    watcher: Option<notify::RecommendedWatcher>,
    hidden_start: u8,
    reconnect: Option<std::time::Instant>,
    quitting: bool,
    cloud: cloud::Cloud,
    direct: direct::Direct,
    login: Option<tokio::task::JoinHandle<()>>,
    groups: Vec<Value>,
    device: i64,
    choice: Option<(i64, PathBuf)>,
    busy: bool,
    notice: String,
    status: String,
    tx: mpsc::Sender<Event>,
    rx: mpsc::Receiver<Event>,
    child: Option<Child>,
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
        self.gen += 1;
        if let Some(mut p) = self.child.take() {
            let _ = p.kill();
            let _ = p.wait();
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
                &json!({"server":SITE,"token_file":"-","state_dir":self.home.join(format!("index-{}",self.device)),"folders":folders}),
            )?,
        )?;
        let mut child = Command::new(std::env::current_exe()?)
            .arg("--config")
            .arg(cfg)
            .arg("run")
            .stdin(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()?;
        let key = format!("cds_{:x}", Sha256::digest(self.profile.secret.as_bytes()));
        child.stdin.take().unwrap().write_all(key.as_bytes())?;
        let stderr = child.stderr.take().unwrap();
        let tx = self.tx.clone();
        let gen = self.gen;
        std::thread::spawn(move || {
            for line in std::io::BufReader::new(stderr)
                .lines()
                .map_while(|r| r.ok())
            {
                let _ = tx.send(Event::Log(gen, line));
            }
            let _ = tx.send(Event::Log(
                gen,
                "Moteur arrêté. Vérifiez le dossier et la connexion.".into(),
            ));
        });
        self.child = Some(child);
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
                let r = req
                    .send()
                    .await
                    .map_err(|_| anyhow::anyhow!("Serveur inaccessible. Vérifiez la connexion."))?;
                let msg = match r.status().as_u16() {
                    401 => "Code incorrect ou session expirée.",
                    409 => "Ce dossier existe déjà. Choisissez-le dans la liste.",
                    429 => "Trop de demandes. Réessayez plus tard.",
                    403 => "Accès refusé.",
                    _ => "Service indisponible. Réessayez.",
                };
                if !r.status().is_success() {
                    let data = r.json::<Value>().await.unwrap_or_default();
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
            "exchange" => {
                self.profile = Profile::default();
                self.profile.secret = v["secret"]
                    .as_str()
                    .ok_or_else(|| anyhow::anyhow!("Session invalide"))?
                    .into();
                self.save()?;
                self.request("list", json!({}));
            }
            "list" => {
                if self.account.is_empty() && !self.profile.manual_start {
                    if let Err(e) = windows::startup(true) {
                        self.notice = e.to_string();
                    }
                }
                self.reconnect = None;
                self.device = v["device"].as_i64().unwrap();
                self.account = v["account"].as_str().unwrap().into();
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
            "create" | "join" => {
                let (_, path) = self.choice.take().unwrap();
                self.profile.folders.insert(v["id"].as_i64().unwrap(), path);
                self.start()?;
                self.request("list", json!({}));
            }
            "detach" => {
                self.profile
                    .folders
                    .remove(&v["id"].as_i64().unwrap_or_default());
                self.start()?;
                self.request("list", json!({}));
            }
            "logout" => {
                self.reconnect = None;
                self.stop();
                self.account.clear();
                self.cloud = cloud::Cloud::default();
                self.direct = Default::default();
                let _ = windows::startup(false);
                self.groups.clear();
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
            self.choice = Some((id, path));
        }
    }
}
fn button(ui: &mut egui::Ui, label: &str, main: bool) -> bool {
    ui.add(
        egui::Button::new(R::new(label).size(15.).strong().color(if main {
            NAVY
        } else {
            C::WHITE
        }))
        .min_size(egui::vec2(0., 39.))
        .fill(if main { SKY } else { C::from_rgb(46, 66, 95) })
        .corner_radius(10.),
    )
    .clicked()
}
fn card() -> egui::Frame {
    egui::Frame::new()
        .fill(PANEL)
        .inner_margin(22)
        .corner_radius(16.)
}
impl eframe::App for Desktop {
    fn update(&mut self, ctx: &egui::Context, _: &mut eframe::Frame) {
        use egui::ViewportCommand as V;
        if self.tray.is_some() && !self.quitting {
            if ctx.input(|i| i.viewport().close_requested()) {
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
            && self.login.is_none()
            && !self.busy
            && self.account.is_empty()
        {
            self.reconnect = None;
            self.request("list", json!({}));
        }
        while let Ok(event) = self.rx.try_recv() {
            match event {
                Event::Quit => {
                    self.quitting = true;
                    ctx.send_viewport_cmd(V::Close);
                }
                Event::Pause if !self.account.is_empty() => {
                    self.profile.paused = !self.profile.paused;
                    if let Err(e) = self.start() {
                        self.notice = e.to_string();
                    }
                }
                Event::Picture(image) => {
                    self.busy = false;
                    self.notice.clear();
                    self.cloud.picture =
                        Some(ctx.load_texture("Aperçu", image, Default::default()));
                }
                Event::Direct(g, v) => self.direct.receive(g, v),
                Event::Progress(s) => self.notice = s,
                Event::Response(op, res) => {
                    if op == "list"
                        && self.account.is_empty()
                        && res.as_ref().is_err_and(|e| {
                            !e.to_string().contains("expirée") && !e.to_string().contains("refusé")
                        })
                    {
                        self.reconnect = Some(std::time::Instant::now() + Duration::from_secs(30));
                    }
                    if op == "exchange" {
                        self.login = None;
                        windows::show(ctx);
                    }
                    self.busy = false;
                    if let Err(e) = res.and_then(|v| self.receive(op, v)) {
                        self.notice = e.to_string();
                        self.choice = None;
                    }
                }
                Event::Log(g, s) if g == self.gen => {
                    self.status = if s == "SYNC_OK" { "À jour".into() } else { s }
                }
                _ => {}
            }
        }
        ctx.request_repaint_after(Duration::from_millis(if self.busy { 160 } else { 900 }));
        egui::CentralPanel::default().frame(egui::Frame::new().fill(NAVY).inner_margin(32)).show(ctx,|ui|{
    ui.horizontal(|ui|{
      let (rect,_)=ui.allocate_exact_size(egui::vec2(38.,38.),egui::Sense::hover());
      for (y,color) in [(25.,C::from_rgb(85,104,224)),(18.,SKY),(11.,C::from_rgb(70,226,194))]{
       let points=[(1.,y),(19.,y-9.),(37.,y),(19.,y+9.)].map(|(x,y)|rect.min+egui::vec2(x,y));
       ui.painter().add(egui::Shape::convex_polygon(points.to_vec(),color,egui::Stroke::NONE));
      }
      ui.label(R::new("CloudDrop").size(23.).strong().color(C::WHITE));
      ui.with_layout(egui::Layout::right_to_left(egui::Align::Center),|ui|{
       if !self.busy && !self.account.is_empty() && button(ui,"Déconnexion",false){self.request("logout",json!({}));}
       ui.label(R::new(&self.account).color(MUTED));
      });
    });
    ui.add_space(20.);ui.separator();ui.add_space(15.);
    ui.add_enabled_ui(!self.busy,|ui|{
     if self.account.is_empty(){
       ui.add_space(36.);
       ui.vertical_centered(|ui|{
        ui.set_max_width(448.);
        ui.label(R::new("Vos fichiers, sur tous vos PC").size(28.).strong().color(C::WHITE));
        ui.add_space(15.);
        card().show(ui,|ui|{
         ui.set_width(390.);
         ui.label(R::new("Connectez votre compte").size(21.).strong());
         ui.label(R::new("Votre navigateur habituel s’ouvre pour vous identifier ou créer un compte.").color(MUTED));
         if self.login.is_none() && button(ui,"Continuer avec CloudDrop",true){
            let client=self.client.clone();let tx=self.tx.clone();let context=ctx.clone();
            self.notice.clear();self.reconnect=None;
            self.login=Some(self.rt.spawn(async move{
                let result=windows::login(client).await;
                let _=tx.send(Event::Response("exchange".into(),result));windows::show(&context);
            }));
         }
         if self.login.is_some(){
            ui.spinner();ui.label("En attente de votre autorisation…");
            if ui.link("Annuler").clicked(){if let Some(task)=self.login.take(){task.abort();}}
         }
         if self.profile.secret.starts_with("win_")&&self.login.is_none()&&button(ui,"Réessayer ma session",false){self.request("list",json!({}));}
        });
       });
     } else {
       self.navigation(ui);
       if self.cloud.tab==4 {self.direct_ui(ui);return;}
       if self.cloud.tab!=0 {self.cloud_ui(ui);return;}
       ui.label(R::new("Synchronisation").size(30.).strong().color(C::WHITE));
       ui.label(R::new(&self.status).color(SKY));
       ui.add_space(12.);
       ui.horizontal(|ui|{
        if button(ui,"+  Ajouter un dossier",true){self.pick(0);}
        if button(ui,"Actualiser",false){self.request("list",json!({}));}
        if button(ui,if self.profile.paused{"Reprendre"}else{"Pause"},false){
         self.profile.paused=!self.profile.paused;if let Err(e)=self.start(){self.notice=e.to_string();}
        }
       });
       ui.add_space(12.);
       if let Some((id,path))=self.choice.clone(){
        card().show(ui,|ui|{
         ui.strong(path.display().to_string());
         ui.label("Les changements et suppressions seront synchronisés dans les deux sens.");
         ui.horizontal(|ui|{
          if button(ui,"Confirmer",true){self.request(if id==0{"create"}else{"join"},json!({"id":id,"name":path.file_name().unwrap().to_string_lossy()}));}
          if button(ui,"Annuler",false){self.choice=None;}
         });
        });
       }
       if self.groups.is_empty(){ui.label("Ajoutez un dossier sur ce PC. Sur le deuxième, sélectionnez ce même groupe.");}
       egui::ScrollArea::vertical().max_height((ui.available_height()-70.).max(80.)).show(ui,|ui|{
        for g in self.groups.clone(){
         let id=g["id"].as_i64().unwrap();
         card().show(ui,|ui|{
          ui.set_width(ui.available_width());
          ui.horizontal(|ui|{
           ui.label(R::new(g["name"].as_str().unwrap()).strong().size(19.));
           ui.label(R::new(format!("{} PC  •  {} en attente",g["pcs"],g["pending"])).color(MUTED));
          });
          if let Some(path)=self.profile.folders.get(&id).cloned(){
           ui.label(path.display().to_string());
           ui.horizontal(|ui|{
            if button(ui,"Ouvrir",false){let _=Command::new("explorer.exe").arg(path).spawn();}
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
    if self.busy{ui.spinner();}
    ui.label(R::new(&self.notice).color(SKY));
   });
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
    let profile = if home.join("session.dat").exists() {
        serde_json::from_slice(&protect(std::fs::read(home.join("session.dat"))?, false)?)?
    } else {
        Profile::default()
    };
    let (tx, rx) = mpsc::channel();
    let mut app = Desktop {
        profile,
        home,
        tx,
        rx,
        client: reqwest::Client::builder()
            .redirect(reqwest::redirect::Policy::none())
            .timeout(Duration::from_secs(30))
            .build()?,
        rt: tokio::runtime::Handle::current(),
        account: String::new(),
        tray: None,
        watcher: None,
        quitting: false,
        login: None,
        cloud: cloud::Cloud::default(),
        direct: Default::default(),
        reconnect: None,
        hidden_start: if std::env::args_os().len() > 1 { 2 } else { 0 },
        notice: String::new(),
        status: String::new(),
        groups: vec![],
        device: 0,
        child: None,
        gen: 0,
        choice: None,
        busy: false,
    };
    if app.profile.secret.starts_with("win_") {
        app.request("list", json!({}));
    }
    let opts = eframe::NativeOptions {
        viewport: egui::ViewportBuilder::default()
            .with_icon(windows::icon())
            .with_inner_size([1080., 730.])
            .with_min_inner_size([720., 540.]),
        ..Default::default()
    };
    eframe::run_native(
        "CloudDrop",
        opts,
        Box::new(move |cc| {
            cc.egui_ctx.set_visuals(egui::Visuals::dark());
            cc.egui_ctx.style_mut(|s| {
                s.spacing.item_spacing = egui::vec2(10., 10.);
                s.spacing.button_padding = egui::vec2(16., 8.);
                s.override_font_id = Some(egui::FontId::proportional(16.));
            });
            app.watcher = Some(windows::init(cc, &app.home)?);
            match windows::tray(cc.egui_ctx.clone(), app.tx.clone()) {
                Ok(tray) => app.tray = Some(tray),
                Err(e) => app.notice = format!("Icône indisponible • {e}"),
            }
            Ok(Box::new(app))
        }),
    )
    .map_err(|e| anyhow::anyhow!("{e}"))
}
