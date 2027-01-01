use super::*;
use ring::signature::{UnparsedPublicKey, RSA_PKCS1_2048_8192_SHA256};
use std::os::windows::fs::OpenOptionsExt;
pub const VERSION: &str = env!("CLOUDDROP_VERSION");
const LIMIT: u64 = 128 * 1024 * 1024;
#[derive(Deserialize)]
struct Release {
    version: String,
    size: u64,
    sha256: String,
    signature: String,
}
fn version(s: &str) -> Result<[u32; 3]> {
    let components = s
        .split('.')
        .map(str::parse)
        .collect::<std::result::Result<Vec<u32>, _>>()?;
    components
        .try_into()
        .map_err(|_| anyhow::anyhow!("Version invalide"))
}
impl Release {
    fn verify(&self) -> Result<bool> {
        ensure!(
            (1..=LIMIT).contains(&self.size)
                && self.sha256.len() == 64
                && self.signature.len() == 768,
            "Manifeste invalide"
        );
        let message = format!(
            "CloudDrop-win64-v1|{}|{}|{}",
            self.version, self.size, self.sha256
        );
        UnparsedPublicKey::new(
            &RSA_PKCS1_2048_8192_SHA256,
            include_bytes!("../../../desktop/update-public.der"),
        )
        .verify(message.as_bytes(), &hex::decode(&self.signature)?)
        .map_err(|_| anyhow::anyhow!("Signature invalide"))?;
        Ok(version(&self.version)? > version(VERSION)?)
    }
}
pub fn installed() -> bool {
    let check = || -> Result<bool> {
        let key = winreg::RegKey::predef(winreg::enums::HKEY_CURRENT_USER)
            .open_subkey("Software\\CloudDrop")?;
        let dir: String = key.get_value("InstallDir")?;
        Ok(std::env::current_exe()?.canonicalize()?
            == PathBuf::from(dir).join("CloudDrop.exe").canonicalize()?)
    };
    check().unwrap_or(false)
}
fn package(home: &std::path::Path, release: &Release) -> PathBuf {
    home.join(format!("CloudDrop-{}.exe", release.version))
}
pub fn apply(home: &std::path::Path, foreground: bool) -> Result<bool> {
    use std::io::Read;
    let path = home.join("windows.json");
    if !path.is_file() {
        return Ok(false);
    }
    let release: Release = serde_json::from_slice(&std::fs::read(&path)?)?;
    let newer = release.verify()?;
    let exe = package(home, &release);
    if !newer {
        let _ = std::fs::remove_file(exe);
        let _ = std::fs::remove_file(path);
        return Ok(false);
    }
    let mut file = std::fs::OpenOptions::new()
        .read(true)
        .share_mode(1)
        .open(&exe)?;
    ensure!(file.metadata()?.len() == release.size, "Taille invalide");
    let mut hash = Sha256::new();
    let mut buf = vec![0; 65536];
    loop {
        let n = file.read(&mut buf)?;
        if n == 0 {
            break;
        }
        hash.update(&buf[..n]);
    }
    ensure!(
        hex::encode(hash.finalize()) == release.sha256,
        "Installation corrompue"
    );
    let hidden = if !foreground && std::env::args_os().len() > 1 {
        "/Hidden=1"
    } else {
        "/Hidden=0"
    };
    Command::new(&exe)
        .args([
            "/VERYSILENT",
            "/SUPPRESSMSGBOXES",
            "/NORESTART",
            "/SP-",
            "/Update=1",
            hidden,
        ])
        .spawn()?;
    Ok(true)
}
async fn stage(client: &reqwest::Client, home: &std::path::Path) -> Result<Option<String>> {
    use tokio::io::AsyncWriteExt;
    let mut r = client
        .get(format!("{SITE}/php/windows.php?manifest=1"))
        .send()
        .await?
        .error_for_status()?;
    let mut data = Vec::new();
    while let Some(block) = r.chunk().await? {
        ensure!(data.len() + block.len() <= 4096, "Manifeste trop long");
        data.extend_from_slice(&block);
    }
    let release: Release = serde_json::from_slice(&data)?;
    if !release.verify()? {
        return Ok(None);
    }
    let mut response = client
        .get(format!("{SITE}/php/windows.php?v={}", release.version))
        .timeout(Duration::from_secs(600))
        .send()
        .await?
        .error_for_status()?;
    let temp = tempfile::NamedTempFile::new_in(home)?;
    let mut out = tokio::fs::File::from_std(temp.reopen()?);
    let mut hash = Sha256::new();
    let mut size = 0;
    while let Some(block) = response.chunk().await? {
        size += block.len() as u64;
        ensure!(size <= release.size, "Taille excessive");
        hash.update(&block);
        out.write_all(&block).await?;
    }
    out.flush().await?;
    drop(out);
    ensure!(
        size == release.size && hex::encode(hash.finalize()) == release.sha256,
        "Fichier incorrect"
    );
    temp.persist(package(home, &release))?;
    let mut description = tempfile::NamedTempFile::new_in(home)?;
    description.write_all(&data)?;
    description.persist(home.join("windows.json"))?;
    Ok(Some(release.version))
}

#[derive(Default)]
pub(super) struct Prompt {
    pub version: Option<String>,
    pub visible: bool,
}
impl Prompt {
    pub fn ready(&mut self, version: String) {
        if self.version.as_ref() != Some(&version) {
            self.version = Some(version);
            self.visible = true;
        }
    }
}
impl Desktop {
    pub(super) fn restart_prompt(&mut self, ctx: &egui::Context) {
        if !self.prompt.visible {
            return;
        }
        let Some(version) = self.prompt.version.clone() else {
            return;
        };
        let blocked = self.busy || self.direct.active();
        let dialog=egui::Modal::new(egui::Id::new("update-ready")).show(ctx,|ui|{
            ui.set_width((ui.ctx().screen_rect().width()-80.).clamp(200.,410.));
            theme::brand(ui);
            ui.add_space(12.);
            ui.label(theme::title("Mise à jour prête",25.));
            ui.label(format!("La version {version} a été téléchargée et vérifiée. Redémarrez CloudDrop pour l’installer. La synchronisation reprendra automatiquement."));
            if blocked {ui.label("Terminez le transfert en cours avant de redémarrer.");}
            ui.add_space(12.);
            ui.horizontal_wrapped(|ui|{
                if ui.add_enabled_ui(!blocked,|ui|button(ui,"Redémarrer maintenant",true)).inner {
                    self.restart.store(true,std::sync::atomic::Ordering::Release);
                    self.quitting=true;
                    ctx.send_viewport_cmd(egui::ViewportCommand::Close);
                }
                if button(ui,"Plus tard",false){self.prompt.visible=false;}
            });
        });
        if dialog.should_close() {
            self.prompt.visible = false;
        }
    }
}

pub fn monitor(app: &Desktop) {
    let home = app.home.clone();
    let client = app.client.clone();
    let tx = app.tx.clone();
    let wake = app.check_update.clone();
    app.rt.spawn(async move {
        loop {
            let result = stage(&client, &home).await;
            let delay = if result.is_err() { 1800 } else { 21600 };
            let ready = matches!(result, Ok(Some(_)));
            if tx.send(Event::Update(result)).is_err() || ready {
                break;
            }
            tokio::select!{_=wake.notified()=>{},_=tokio::time::sleep(Duration::from_secs(delay))=>{}}
        }
    });
}
#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn defer_update_until_requested() {
        let mut p = Prompt::default();
        p.ready("2.0.0".into());
        assert!(p.visible);
        p.visible = false;
        p.ready("2.0.0".into());
        assert!(!p.visible);
        p.ready("2.0.1".into());
        assert!(p.visible);
    }
    #[test]
    fn ordered_versions() {
        assert!(version("1.10.0").unwrap() > version("1.9.9").unwrap());
        assert!(version("1.0.0/evil").is_err());
    }
    #[test]
    fn refuses_forged_manifest() {
        assert!(Release {
            version: "9.0.0".into(),
            size: 5,
            sha256: "a".repeat(64),
            signature: "b".repeat(768)
        }
        .verify()
        .is_err());
    }
    #[test]
    #[ignore = "Run after signing with CLOUDDROP_MANIFEST pointing at the built release"]
    fn signed_release() {
        let data = std::fs::read(std::env::var("CLOUDDROP_MANIFEST").unwrap()).unwrap();
        let mut r: Release = serde_json::from_slice(&data).unwrap();
        assert!(!r.verify().unwrap());
        r.size += 1;
        assert!(r.verify().is_err());
    }
}
