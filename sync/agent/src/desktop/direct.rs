use super::*;
use std::sync::Arc;
use tokio::{
    io::AsyncWriteExt,
    sync::{mpsc as channel, oneshot},
    time::{sleep, timeout},
};
use webrtc::{
    api::APIBuilder,
    data_channel::{
        data_channel_message::DataChannelMessage, data_channel_state::RTCDataChannelState,
        RTCDataChannel,
    },
    ice_transport::ice_server::RTCIceServer,
    peer_connection::{
        configuration::RTCConfiguration, sdp::session_description::RTCSessionDescription as Sdp,
        RTCPeerConnection,
    },
};
type Dc = Arc<RTCDataChannel>;
struct Source {
    file: tokio::sync::Mutex<tokio::fs::File>,
    len: u64,
    modified: std::time::SystemTime,
}
const WAIT: Duration = Duration::from_secs(60);
#[derive(Default)]
pub(super) struct Direct {
    confirm: bool,
    selected: Option<PathBuf>,
    input: String,
    link: String,
    status: String,
    stop: Option<oneshot::Sender<()>>,
    offer: Option<(String, oneshot::Sender<PathBuf>)>,
    gen: u64,
}
pub(super) enum Update {
    Link(String),
    Message(String),
    File(String, oneshot::Sender<PathBuf>),
    Done(String),
}
impl Direct {
    pub(super) fn active(&self) -> bool {
        self.stop.is_some()
    }
    pub(super) fn receive(&mut self, gen: u64, u: Update) {
        if gen != self.gen {
            return;
        }
        match u {
            Update::Link(s) => {
                self.link = s;
                self.status = "En attente d’un destinataire".into();
            }
            Update::Message(s) => self.status = s,
            Update::File(name, tx) => self.offer = Some((name, tx)),
            Update::Done(s) => {
                self.status = s;
                self.offer = None;
                self.stop = None;
                self.link.clear();
            }
        }
    }
}
impl Desktop {
    pub(super) fn direct_ui(&mut self, ui: &mut egui::Ui) {
        ui.label(theme::title("Transfert direct", 34.));
        ui.label(
            R::new("Envoyez un fichier sans le stocker sur CloudDrop.").color(theme::muted(ui)),
        );
        ui.add_space(14.);

        let mut send = None;
        let mut receive = false;
        let d = &mut self.direct;
        if d.stop.is_none() {
            card(ui).show(ui, |ui| {
                ui.set_width(ui.available_width());
                ui.horizontal(|ui|{
                    ui.label(theme::title("\u{f1d6}   Envoi de fichier",18.));
                    ui.with_layout(egui::Layout::right_to_left(egui::Align::Center),|ui|{ui.label(R::new("WebRTC chiffré").color(theme::primary(ui)));});
                });ui.add_space(14.);
                if !d.confirm {if let Some(path)=ui.input(|i| i.raw.dropped_files.first().and_then(|f| f.path.clone())){d.selected=Some(path);}}
                let name=d.selected.as_ref().and_then(|p|p.file_name()?.to_str()).unwrap_or("Déposez un fichier ici");
                if theme::drop_area(ui, name, "Parcourir vos fichiers") {
                    if let Some(path)=rfd::FileDialog::new().pick_file(){d.selected=Some(path);}
                }
                ui.add_space(8.);
                ui.horizontal_wrapped(|ui|{
                    ui.label(R::new("\u{f293}  15 min      \u{f4d0}  4 demandes max.").color(theme::muted(ui)));
                    ui.with_layout(egui::Layout::right_to_left(egui::Align::Center),|ui|{
                      if ui.add_enabled_ui(d.selected.is_some(),|ui|button(ui,"\u{f470}  Créer le lien",true)).inner{d.confirm=true;}
                    });
                });
                ui.label("Toute personne avec le lien peut recevoir le fichier. Les participants voient leurs adresses IP et le serveur STUN de Cloudflare reçoit votre IP.");
                ui.add_space(12.);ui.separator();
                });
            card(ui).show(ui, |ui| {
                ui.set_width(ui.available_width());
                ui.label(theme::title("Recevoir un fichier", 18.));
                ui.add(
                    egui::TextEdit::singleline(&mut d.input)
                        .margin(12.)
                        .desired_width(ui.available_width() - 26.)
                        .hint_text("Collez le lien CloudDrop /p2p#…"),
                );
                receive = button(ui, "Rejoindre", false);
            });
        } else {
            if !d.link.is_empty() {
                card(ui).show(ui, |ui| {
                    ui.set_width(ui.available_width());
                    ui.label(theme::title("Votre lien direct", 20.));
                    ui.label(&d.link);
                    if button(ui, "Copier le lien", true) {
                        ui.ctx().copy_text(d.link.clone());
                        d.status = "Lien copié".into();
                    }
                });
            }
            if let Some((name, _)) = &d.offer {
                ui.strong(name);
                ui.label("Acceptez uniquement un fichier attendu.");
                if button(ui, "Accepter et enregistrer", true) {
                    if let Some(path) = rfd::FileDialog::new()
                        .set_file_name("reception.bin")
                        .save_file()
                    {
                        let _ = d.offer.take().unwrap().1.send(path);
                    }
                }
            }
            if button(ui, "Arrêter", false) {
                let _ = d.stop.take().unwrap().send(());
                d.offer = None;
                d.link.clear();
                d.gen += 1;
                d.status = "Transfert arrêté".into();
            }
        }
        if d.confirm {
            let modal=egui::Modal::new("direct-confirm".into()).frame(card(ui)).show(ui.ctx(),|ui|{
                ui.set_width((ui.ctx().screen_rect().width()-80.).clamp(200.,410.));
                ui.label(theme::title("\u{f470}   Créer un lien direct",23.));
                ui.separator();
                if let Some(path)=&d.selected {ui.strong(path.file_name().unwrap_or_default().to_string_lossy());}
                ui.label("Lien valable 15 minutes pour quatre demandes. Gardez CloudDrop ouvert pendant l’envoi.");
                ui.label(R::new("Le fichier passe directement entre appareils. Partagez ce lien uniquement avec les destinataires prévus.").color(theme::muted(ui)));
                ui.add_space(10.);
                ui.horizontal_wrapped(|ui|{
                    if button(ui,"Annuler",false){d.confirm=false;}
                    if button(ui,"Créer le lien",true){send=d.selected.take();d.confirm=false;}
                });
            });
            if modal.should_close() {
                d.confirm = false;
            }
        }
        ui.label(R::new(&d.status).color(theme::primary(ui)));
        if send.is_some() || receive {
            d.gen += 1;
            let gen = d.gen;
            let (stop, mut cancel) = oneshot::channel();
            d.stop = Some(stop);
            d.status = "Connexion…".into();
            let input = d.input.trim().to_owned();
            let api = Api {
                client: self.client.clone(),
                secret: self.profile.secret.clone(),
                tx: self.tx.clone(),
                gen,
            };
            self.rt.spawn(async move {
                let result = if let Some(path) = send {
                    api.publish(path, &mut cancel).await
                } else {
                    tokio::select! {r=api.join(input)=>r,_=&mut cancel=>Ok(())}
                };
                api.emit(Update::Done(match result {
                    Ok(()) => "Transfert terminé".into(),
                    Err(e) => format!("{e}"),
                }));
            });
        }
    }
}
#[derive(Clone)]
struct Api {
    client: reqwest::Client,
    secret: String,
    tx: mpsc::Sender<Event>,
    gen: u64,
}
impl Api {
    fn emit(&self, v: Update) {
        let _ = self.tx.send(Event::Direct(self.gen, v));
    }
    async fn signal(&self, signal: Value) -> Result<Value> {
        #[cfg(test)]
        let url = "http://127.0.0.1:19835/php/desktop.php";
        #[cfg(not(test))]
        let url = format!("{SITE}/php/desktop.php");
        let r = self
            .client
            .post(url)
            .json(&json!({"op":"rtc","signal":signal,"secret":self.secret}))
            .send()
            .await?;
        ensure!(
            r.status().is_success(),
            "Lien expiré ou connexion refusée ({})",
            r.status()
        );
        Ok(r.json().await?)
    }
    async fn publish(&self, path: PathBuf, stop: &mut oneshot::Receiver<()>) -> Result<()> {
        let file = tokio::fs::File::open(&path).await?;
        let meta = file.metadata().await?;
        ensure!(
            meta.is_file() && meta.len() > 0,
            "Choisissez un fichier non vide."
        );
        let name = path.file_name().unwrap().to_string_lossy().to_string();
        let data = Arc::new(Source {
            len: meta.len(),
            modified: meta.modified()?,
            file: tokio::sync::Mutex::new(file),
        });
        let room = self.signal(json!({"op":"create"})).await?;
        self.emit(Update::Link(format!(
            "{SITE}/p2p#{}",
            room["room"].as_str().unwrap_or_default()
        )));
        let mut peers = tokio::task::JoinSet::new();
        let mut seen = std::collections::HashSet::new();
        let mut request = room.clone();
        request["op"] = json!("listen");
        let result = loop {
            let reply = tokio::select! {_= &mut *stop=>break Ok(()),reply=self.signal(request.clone())=>reply};
            let reply = match reply {
                Ok(v) => v,
                Err(e) => break Err(e),
            };
            if let Some(offers) = reply["offers"].as_object() {
                for (peer, offer) in offers {
                    if !seen.insert(peer.clone()) || seen.len() > 4 {
                        continue;
                    }
                    let mut answer = room.clone();
                    answer["op"] = json!("answer");
                    answer["peer"] = json!(peer);
                    let api = self.clone();
                    let bytes = data.clone();
                    let name = name.clone();
                    let offer = offer["offer"].as_str().unwrap_or_default().to_owned();
                    let n = seen.len();
                    peers.spawn(async move {
                        let r = api.serve(answer, offer, name, bytes).await;
                        api.emit(Update::Message(format!(
                            "Destinataire {n} • {}",
                            if r.is_ok() {
                                "Fichier reçu"
                            } else {
                                "Connexion interrompue"
                            }
                        )));
                    });
                }
            }
            tokio::select! {_= &mut *stop=>break Ok(()),_=sleep(Duration::from_secs(2))=>{}}
        };
        // The invitation expires independently of accepted transfers.
        if result.is_err() && !peers.is_empty() {
            self.emit(Update::Message(
                "Lien fermé • fin des transferts en cours".into(),
            ));
            while !peers.is_empty() {
                tokio::select! {_= &mut *stop=>break,_=peers.join_next()=>{}}
            }
        }
        peers.abort_all();
        let mut close = room;
        close["op"] = json!("close");
        let _ = self.signal(close).await;
        result
    }
    async fn serve(
        &self,
        mut answer: Value,
        offer: String,
        name: String,
        data: Arc<Source>,
    ) -> Result<()> {
        let pc = peer().await?;
        let (tx, mut rx) = channel::channel(1);
        pc.on_data_channel(Box::new(move |dc| {
            let tx = tx.clone();
            Box::pin(async move {
                if dc.label() == "file" {
                    let input = messages(&dc);
                    let _ = tx.try_send((dc, input));
                }
            })
        }));
        pc.set_remote_description(Sdp::offer(offer)?).await?;
        answer["sdp"] = json!(describe(&pc, pc.create_answer(None).await?).await?);
        self.signal(answer).await?;
        let (dc, mut input) = timeout(WAIT, rx.recv())
            .await?
            .ok_or_else(|| anyhow::anyhow!("Canal absent"))?;
        timeout(WAIT, async {
            while dc.ready_state() != RTCDataChannelState::Open {
                sleep(Duration::from_millis(25)).await;
            }
        })
        .await?;
        dc.send_text(json!({"name":name,"size":data.len}).to_string())
            .await?;
        expect(&mut input, b"accept").await?;
        self.emit(Update::Message("Envoi en cours…".into()));
        use tokio::io::{AsyncReadExt, AsyncSeekExt};
        let mut offset = 0;
        let mut buf = vec![0; 1024 * 1024];
        while offset < data.len {
            let count = (data.len - offset).min(buf.len() as u64) as usize;
            {
                let mut file = data.file.lock().await;
                file.seek(std::io::SeekFrom::Start(offset)).await?;
                file.read_exact(&mut buf[..count]).await?;
                let meta = file.metadata().await?;
                ensure!(
                    meta.len() == data.len && meta.modified()? == data.modified,
                    "Fichier modifié pendant le transfert"
                );
            }
            for chunk in buf[..count].chunks(16384) {
                timeout(WAIT, async {
                    while dc.buffered_amount().await > 524288 {
                        sleep(Duration::from_millis(15)).await;
                    }
                })
                .await?;
                dc.send(&chunk.to_vec().into()).await?;
            }
            offset += count as u64;
            self.emit(Update::Message(format!(
                "Envoi • {} %",
                offset as u128 * 100 / data.len as u128
            )));
        }
        dc.send_text("end").await?;
        expect(&mut input, b"ok").await?;
        Ok(())
    }
    async fn join(&self, url: String) -> Result<()> {
        let room = url
            .strip_prefix(&format!("{SITE}/p2p#"))
            .filter(|s| s.len() == 64 && s.bytes().all(|b| b.is_ascii_hexdigit()))
            .ok_or_else(|| anyhow::anyhow!("Lien direct invalide"))?;
        let pc = peer().await?;
        let dc = pc.create_data_channel("file", None).await?;
        let mut rx = messages(&dc);
        let sdp = describe(&pc, pc.create_offer(None).await?).await?;
        let ticket = self
            .signal(json!({"op":"join","room":room,"sdp":sdp}))
            .await?;
        timeout(WAIT, async {
            loop {
                let r = self
                    .signal(json!({"op":"poll","room":room,"ticket":ticket["ticket"]}))
                    .await?;
                if let Some(answer) = r["answer"].as_str() {
                    pc.set_remote_description(Sdp::answer(answer.to_owned())?)
                        .await?;
                    break Ok::<(), anyhow::Error>(());
                }
                sleep(Duration::from_secs(1)).await;
            }
        })
        .await??;
        let msg = next(&mut rx).await?;
        ensure!(
            msg.is_string && msg.data.len() <= 2048,
            "Description invalide"
        );
        let meta: Value = serde_json::from_slice(&msg.data)?;
        let size = meta["size"].as_u64().unwrap_or_default();
        ensure!(size > 0, "Fichier invalide");
        let name = meta["name"].as_str().unwrap_or("Fichier").replace(
            |c: char| {
                c.is_control()
                    || matches!(c,'/'|'\\'|'\u{202a}'..='\u{202e}'|'\u{2066}'..='\u{2069}')
            },
            "_",
        );
        let (tx, path) = oneshot::channel();
        self.emit(Update::File(format!("{name} • {size} octets"), tx));
        let path = timeout(WAIT, path).await??;
        let temp = tempfile::NamedTempFile::new_in(path.parent().unwrap())?;
        let mut file = tokio::fs::File::from_std(temp.reopen()?);
        dc.send_text("accept").await?;
        let mut left = size;
        while left > 0 {
            let msg = next(&mut rx).await?;
            ensure!(
                !msg.is_string && msg.data.len() as u64 == left.min(16384),
                "Bloc invalide"
            );
            file.write_all(&msg.data).await?;
            left -= msg.data.len() as u64;
            if left % 1048576 < 16384 {
                self.emit(Update::Message(format!(
                    "Réception • {} %",
                    (size - left) as u128 * 100 / size as u128
                )));
            }
        }
        expect(&mut rx, b"end").await?;
        file.flush().await?;
        drop(file);
        temp.persist(path)?;
        dc.send_text("ok").await?;
        sleep(Duration::from_millis(500)).await;
        Ok(())
    }
}
struct Peer(Arc<RTCPeerConnection>);
impl std::ops::Deref for Peer {
    type Target = RTCPeerConnection;
    fn deref(&self) -> &Self::Target {
        &self.0
    }
}
impl Drop for Peer {
    fn drop(&mut self) {
        let pc = self.0.clone();
        tokio::spawn(async move {
            let _ = pc.close().await;
        });
    }
}
async fn peer() -> Result<Peer> {
    let config = RTCConfiguration {
        ice_servers: if cfg!(test) {
            vec![]
        } else {
            vec![RTCIceServer {
                urls: vec!["stun:stun.cloudflare.com:3478".into()],
                ..Default::default()
            }]
        },
        ..Default::default()
    };
    Ok(Peer(Arc::new(
        APIBuilder::new()
            .build()
            .new_peer_connection(config)
            .await?,
    )))
}
async fn describe(pc: &Peer, sdp: Sdp) -> Result<String> {
    let mut done = pc.gathering_complete_promise().await;
    pc.set_local_description(sdp).await?;
    let _ = timeout(Duration::from_secs(6), done.recv()).await;
    Ok(pc
        .local_description()
        .await
        .ok_or_else(|| anyhow::anyhow!("WebRTC indisponible"))?
        .sdp)
}
type Messages = channel::Receiver<DataChannelMessage>;
fn messages(dc: &Dc) -> Messages {
    let (tx, rx) = channel::channel(32);
    dc.on_message(Box::new(move |msg| {
        let tx = tx.clone();
        Box::pin(async move {
            let _ = tx.send(msg).await;
        })
    }));
    rx
}
async fn next(rx: &mut Messages) -> Result<DataChannelMessage> {
    timeout(WAIT, rx.recv())
        .await?
        .ok_or_else(|| anyhow::anyhow!("Connexion interrompue"))
}
async fn expect(rx: &mut Messages, data: &[u8]) -> Result<()> {
    let msg = next(rx).await?;
    ensure!(
        msg.is_string && msg.data.as_ref() == data,
        "Réponse inattendue"
    );
    Ok(())
}
#[cfg(test)]
#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
#[ignore = "Requires temporary local PHP test account on port 19835"]
async fn local_webrtc_transfer() -> Result<()> {
    let dir = tempfile::tempdir()?;
    let src = dir.path().join("source.txt");
    let dest = dir.path().join("received.txt");
    let blocks = if std::env::var_os("CLOUDDROP_TEST_LARGE").is_some() {
        257
    } else {
        2
    };
    let mut file = tokio::fs::File::create(&src).await?;
    let mut data = vec![42u8; 1024 * 1024];
    for i in 0..blocks {
        data[..4].copy_from_slice(&u32::to_le_bytes(i));
        file.write_all(&data).await?;
    }
    file.write_all(&data[..57]).await?;
    file.flush().await?;
    drop(file);
    let (tx, rx) = mpsc::channel();
    let api = Api {
        tx,
        client: reqwest::Client::new(),
        secret: std::env::var("CLOUDDROP_TEST_SESSION")?,
        gen: 0,
    };
    let (stop, mut cancel) = oneshot::channel();
    let sender = api.clone();
    let task = tokio::spawn(async move { sender.publish(src, &mut cancel).await });
    let mut receiver = None;
    for _ in 0..1800 {
        while let Ok(event) = rx.try_recv() {
            match event {
                Event::Direct(_, Update::Link(link)) => {
                    let recv = api.clone();
                    receiver = Some(tokio::spawn(async move { recv.join(link).await }));
                }
                Event::Direct(_, Update::File(_, path)) => path.send(dest.clone()).unwrap(),
                _ => (),
            }
        }
        if receiver.as_ref().is_some_and(|h| h.is_finished()) || task.is_finished() {
            break;
        }
        sleep(Duration::from_millis(100)).await;
    }
    let _ = stop.send(());
    task.await??;
    timeout(Duration::from_secs(2), receiver.unwrap()).await???;
    use tokio::io::AsyncReadExt;
    let mut result = tokio::fs::File::open(dest).await?;
    let mut buf = vec![0; data.len()];
    for i in 0..blocks {
        data[..4].copy_from_slice(&u32::to_le_bytes(i));
        result.read_exact(&mut buf).await?;
        assert!(buf == data);
    }
    result.read_exact(&mut buf[..57]).await?;
    assert_eq!(&buf[..57], &data[..57]);
    assert_eq!(result.read(&mut buf).await?, 0);
    Ok(())
}
