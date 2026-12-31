use super::*;
use egui::ViewportCommand as V;
use tray_icon::{
    menu::{Menu, MenuEvent, MenuItem},
    Icon, MouseButton, MouseButtonState, TrayIcon, TrayIconBuilder, TrayIconEvent,
};
pub fn startup(enabled: bool) -> Result<()> {
    let key = winreg::RegKey::predef(winreg::enums::HKEY_CURRENT_USER)
        .create_subkey(r"Software\Microsoft\Windows\CurrentVersion\Run")?
        .0;
    if enabled {
        let exe = std::env::current_exe()?;
        key.set_value("CloudDrop", &format!(r#""{}" --background"#, exe.display()))?;
    } else if let Err(e) = key.delete_value("CloudDrop") {
        if e.kind() != std::io::ErrorKind::NotFound {
            return Err(e.into());
        }
    }
    Ok(())
}
pub fn icon() -> egui::IconData {
    let image = image::load_from_memory(include_bytes!("../../../desktop/cloud.png"))
        .unwrap()
        .to_rgba8();
    egui::IconData {
        width: 64,
        height: 64,
        rgba: image.into_raw(),
    }
}
use std::sync::atomic::{AtomicIsize, Ordering};
use windows_sys::Win32::UI::WindowsAndMessaging::{
    SetForegroundWindow, ShowWindowAsync, SW_RESTORE,
};
static HWND: AtomicIsize = AtomicIsize::new(0);
pub fn init(
    cc: &eframe::CreationContext<'_>,
    home: &std::path::Path,
) -> Result<notify::RecommendedWatcher> {
    use raw_window_handle::{HasWindowHandle, RawWindowHandle};
    let RawWindowHandle::Win32(w) = cc.window_handle()?.as_raw() else {
        anyhow::bail!("Fenêtre indisponible")
    };
    HWND.store(w.hwnd.get(), Ordering::Release);
    let mut watcher = notify::recommended_watcher({
        let ctx = cc.egui_ctx.clone();
        move |event: notify::Result<notify::Event>| {
            if let Ok(e) = event {
                if e.paths.iter().any(|p| p.ends_with("show")) {
                    show(&ctx);
                }
            }
        }
    })?;
    notify::Watcher::watch(&mut watcher, home, notify::RecursiveMode::NonRecursive)?;
    Ok(watcher)
}
pub fn show(ctx: &egui::Context) {
    let hwnd = HWND.load(Ordering::Acquire) as *mut std::ffi::c_void;
    if !hwnd.is_null() {
        unsafe {
            ShowWindowAsync(hwnd, SW_RESTORE);
            SetForegroundWindow(hwnd);
        }
    }
    for cmd in [V::Visible(true), V::Minimized(false), V::Focus] {
        ctx.send_viewport_cmd(cmd)
    }
    ctx.request_repaint();
}
pub fn tray(ctx: egui::Context, tx: mpsc::Sender<Event>) -> Result<(TrayIcon, [MenuItem; 3])> {
    let menu = Menu::new();
    let open = MenuItem::new("Ouvrir CloudDrop", true, None);
    let pause = MenuItem::new("Pause / Reprendre", true, None);
    let quit = MenuItem::new("Quitter CloudDrop", true, None);
    let status = MenuItem::new("CloudDrop • Synchronisation", false, None);
    let file = MenuItem::new("Aucun transfert en cours", false, None);
    let details = MenuItem::new("À jour", false, None);
    let view = MenuItem::new("Voir les transferts", true, None);
    let sep = tray_icon::menu::PredefinedMenuItem::separator();
    menu.append_items(&[&status, &file, &details, &view, &sep, &open, &pause, &quit])?;
    let view_id = view.id().clone();
    let (p, q) = (pause.id().clone(), quit.id().clone());
    let window = ctx.clone();
    MenuEvent::set_event_handler(Some(move |e: MenuEvent| {
        show(&window);
        if e.id == view_id {
            let _ = tx.send(Event::Transfers);
        } else if e.id == q {
            let _ = tx.send(Event::Quit);
        } else if e.id == p {
            let _ = tx.send(Event::Pause);
        }
        window.request_repaint();
    }));
    TrayIconEvent::set_event_handler(Some(move |e| {
        if matches!(
            e,
            TrayIconEvent::Click {
                button: MouseButton::Left,
                button_state: MouseButtonState::Up,
                ..
            }
        ) {
            show(&ctx);
        }
    }));
    Ok((
        TrayIconBuilder::new()
            .with_tooltip("CloudDrop • Synchronisation")
            .with_menu_on_left_click(false)
            .with_menu(Box::new(menu))
            .with_icon(Icon::from_rgba(icon().rgba, 64, 64)?)
            .build()?,
        [status, file, details],
    ))
}
pub async fn login(client: reqwest::Client) -> Result<Value> {
    use tokio::{
        io::{AsyncBufReadExt, AsyncWriteExt, BufReader},
        net::TcpListener,
    };
    let listener = TcpListener::bind(("127.0.0.1", 0)).await?;
    let port = listener.local_addr()?.port();
    let proof = format!("{:x}", Sha256::digest(rand::random::<[u8; 32]>()));
    let challenge = format!("{:x}", Sha256::digest(proof.as_bytes()));
    webbrowser::open(&format!(
        "{SITE}/php/desktop_login.php?port={port}&challenge={challenge}"
    ))?;
    let code=tokio::time::timeout(Duration::from_secs(600),async{
 loop{
 let (mut socket,_)=listener.accept().await?;
 let mut header=String::new();

 use tokio::io::AsyncReadExt;
 if !matches!(tokio::time::timeout(Duration::from_secs(2),BufReader::new((&mut socket).take(8192)).read_line(&mut header)).await,Ok(Ok(_))){continue}
 let Some(code)=header.strip_prefix(&format!("GET /{challenge}/")).and_then(|s|s.split_once(" HTTP/")).map(|x|x.0) else{continue};
 if code.len()!=64||!code.bytes().all(|b|b.is_ascii_hexdigit()){continue}
 let _=socket.write_all(b"HTTP/1.1 200 OK\r\nContent-Type: text/plain; charset=utf-8\r\nCache-Control: no-store\r\nConnection: close\r\n\r\nCloudDrop - Autorisation recue. Revenez dans l'application Windows.").await;
 break Ok::<String,anyhow::Error>(code.to_string())
 }
 }).await.map_err(|_|anyhow::anyhow!("Connexion expirée. Réessayez."))??;
    let r=client.post(format!("{SITE}/php/desktop.php")).json(&json!({"op":"exchange","proof":proof,"code":code,"pc":std::env::var("COMPUTERNAME").unwrap_or("PC".into())})).send().await?;
    ensure!(
        r.status().is_success(),
        "Connexion refusée. Vérifiez votre compte CloudDrop."
    );
    Ok(r.json().await?)
}
