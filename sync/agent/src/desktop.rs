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
    Response(String, Result<Value>),
    Log(u64, String),
}
struct Desktop {
    home: PathBuf,
    profile: Profile,
    account: String,
    email: String,
    nonce: String,
    code: String,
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
                ensure!(r.status().is_success(), "{msg}");
                Ok(r.json::<Value>().await?)
            }
            .await;
            let _ = tx.send(Event::Response(op, result));
        });
    }
    fn receive(&mut self, op: String, v: Value) -> Result<()> {
        match op.as_str() {
            "request" => {
                self.nonce = v["nonce"].as_str().unwrap_or_default().into();
                self.notice = "Si cette adresse est vérifiée, consultez vos e-mails.".into();
            }
            "verify" => {
                self.profile = Profile::default();
                self.profile.secret = v["secret"].as_str().unwrap().into();
                self.save()?;
                self.code.clear();
                self.nonce.clear();
                self.request("list", json!({}));
            }
            "list" => {
                self.device = v["device"].as_i64().unwrap();
                self.account = v["account"].as_str().unwrap().into();
                self.groups = v["groups"].as_array().unwrap().clone();
                self.profile
                    .folders
                    .retain(|id, _| self.groups.iter().any(|g| g["id"] == *id));
                if self.child.is_none() {
                    self.start()?;
                }
            }
            "create" | "join" => {
                let (_, path) = self.choice.take().unwrap();
                self.profile.folders.insert(v["id"].as_i64().unwrap(), path);
                self.start()?;
                self.request("list", json!({}));
            }
            "logout" => {
                self.stop();
                self.account.clear();
                self.groups.clear();
                self.profile = Profile::default();
                self.choice = None;
                self.save()?;
            }
            _ => {}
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
        while let Ok(event) = self.rx.try_recv() {
            match event {
                Event::Response(op, res) => {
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
       if !self.account.is_empty() && button(ui,"Déconnexion",false){self.request("logout",json!({}));}
       ui.label(R::new(&self.account).color(MUTED));
      });
    });
    ui.add_space(20.);ui.separator();ui.add_space(15.);
    ui.add_enabled_ui(!self.busy,|ui|{
     if self.account.is_empty(){
       ui.add_space(36.);
       ui.vertical_centered(|ui|{
        ui.set_max_width(448.);
        ui.label(R::new("Vos dossiers, sur tous vos PC").size(28.).strong().color(C::WHITE));
        ui.add_space(15.);
        card().show(ui,|ui|{
         ui.set_width(390.);
         if self.nonce.is_empty(){
          ui.label(R::new("Connexion à CloudDrop").size(20.).strong());
          ui.label(R::new("Utilisez l’adresse vérifiée de votre compte.").color(MUTED));
          ui.add_space(8.);
          ui.add(egui::TextEdit::singleline(&mut self.email).hint_text("Adresse e-mail").desired_width(360.).margin(12.));
          ui.add_space(8.);
          if button(ui,"Recevoir mon code",true){self.request("request",json!({"email":self.email.trim()}));}
          if !self.profile.secret.is_empty()&&button(ui,"Réessayer ma session",false){self.request("list",json!({}));}
         }else{
          ui.label(R::new("Vérifiez votre boîte mail").size(20.).strong());
          ui.label("Code à 8 chiffres • valable 10 minutes");
          ui.add(egui::TextEdit::singleline(&mut self.code).char_limit(8).margin(12.));
          if button(ui,"Connecter ce PC",true){self.request("verify",json!({"code":self.code.trim(),"nonce":self.nonce,"pc":std::env::var("COMPUTERNAME").unwrap_or("PC".into())}));}
          if ui.link("Changer d’adresse").clicked(){self.nonce.clear();self.notice.clear();}
         }
        });
       });
     } else {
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
              self.profile.folders.remove(&id);if let Err(e)=self.start(){self.notice=e.to_string();}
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
    fs2::FileExt::try_lock_exclusive(&lock)?;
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
        nonce: String::new(),
        email: String::new(),
        code: String::new(),
        notice: String::new(),
        status: String::new(),
        groups: vec![],
        device: 0,
        child: None,
        gen: 0,
        choice: None,
        busy: false,
    };
    if !app.profile.secret.is_empty() {
        app.request("list", json!({}));
    }
    let opts = eframe::NativeOptions {
        viewport: egui::ViewportBuilder::default()
            .with_inner_size([900., 640.])
            .with_min_inner_size([720., 540.]),
        ..Default::default()
    };
    eframe::run_native(
        "CloudDrop Sync",
        opts,
        Box::new(move |cc| {
            cc.egui_ctx.set_visuals(egui::Visuals::dark());
            cc.egui_ctx.style_mut(|s| {
                s.spacing.item_spacing = egui::vec2(10., 10.);
                s.spacing.button_padding = egui::vec2(16., 8.);
                s.override_font_id = Some(egui::FontId::proportional(16.));
            });
            Ok(Box::new(app))
        }),
    )
    .map_err(|e| anyhow::anyhow!("{e}"))
}
