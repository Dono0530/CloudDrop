use super::*;
use egui::{FontData, FontDefinitions, FontFamily, Stroke};
pub fn fonts(ctx: &egui::Context) {
    let mut defs = FontDefinitions::default();
    let dir =
        PathBuf::from(std::env::var_os("WINDIR").unwrap_or("C:\\Windows".into())).join("Fonts");
    for (name, file) in [("Segoe", "segoeui.ttf"), ("Semibold", "seguisb.ttf")] {
        if let Ok(data) = std::fs::read(dir.join(file)) {
            defs.font_data
                .insert(name.into(), FontData::from_owned(data).into());
            if name == "Segoe" {
                defs.families
                    .get_mut(&FontFamily::Proportional)
                    .unwrap()
                    .insert(0, name.into());
            } else {
                let mut family = defs.families[&FontFamily::Proportional].clone();
                family.insert(0, name.into());
                defs.families.insert(FontFamily::Name(name.into()), family);
            }
        }
    }
    defs.font_data.insert(
        "Bootstrap".into(),
        FontData::from_static(include_bytes!("../../../desktop/icons.ttf")).into(),
    );
    for family in defs.families.values_mut() {
        family.insert(0, "Bootstrap".into());
    }
    ctx.set_fonts(defs);
    ctx.style_mut(|s| {
        s.spacing.item_spacing = egui::vec2(10., 10.);
        s.spacing.button_padding = egui::vec2(14., 9.);
        s.spacing.interact_size.y = 30.;
        s.text_styles
            .insert(egui::TextStyle::Body, egui::FontId::proportional(15.));
        s.text_styles
            .insert(egui::TextStyle::Button, egui::FontId::proportional(15.));
        s.text_styles
            .insert(egui::TextStyle::Heading, egui::FontId::proportional(24.));
    });
}
pub fn title(s: impl Into<String>, size: f32) -> R {
    let t = R::new(s).size(size).strong();
    if std::path::Path::new("C:\\Windows\\Fonts\\seguisb.ttf").is_file() {
        t.family(FontFamily::Name("Semibold".into()))
    } else {
        t
    }
}
pub fn primary(ui: &egui::Ui) -> C {
    ui.visuals().hyperlink_color
}
pub fn muted(ui: &egui::Ui) -> C {
    if ui.visuals().dark_mode {
        rgb(0xb1bfd7)
    } else {
        rgb(0x59687e)
    }
}
fn rgb(h: u32) -> C {
    C::from_rgb((h >> 16) as u8, (h >> 8) as u8, h as u8)
}
pub fn setup(ctx: &egui::Context, style: &str, dark: bool) {
    let (sky, glow, haze, glass, action, radius) = match (style, dark) {
        ("liquid", true) => (0x0b1427, 0x0c5069, 0x412b6c, 0x18243a, 0x91dfff, 20),
        ("liquid", false) => (0xf2f8ff, 0x9de7ff, 0xd5c6ff, 0xffffff, 0x1155ba, 20),
        ("minimal", true) => (0x101413, 0x101413, 0x101413, 0x1b211f, 0x80e2c6, 8),
        ("minimal", false) => (0xffffff, 0xffffff, 0xffffff, 0xf5f8f7, 0x116351, 8),
        (_, true) => (0x15161b, 0x1b1d28, 0x222130, 0x202129, 0xb5abff, 12),
        (_, false) => (0xf7f8fc, 0xeef4ff, 0xf1effe, 0xffffff, 0x414ac4, 12),
    };
    let mut v = if dark {
        egui::Visuals::dark()
    } else {
        egui::Visuals::light()
    };
    let fg = rgb(if dark { 0xf2f6ff } else { 0x172842 });
    v.override_text_color = Some(fg);
    v.hyperlink_color = rgb(action);
    v.panel_fill = rgb(glass).gamma_multiply(0.86);
    v.window_fill = rgb(glass);
    v.window_stroke = Stroke::new(
        1_f32,
        if dark {
            C::from_white_alpha(34)
        } else {
            C::from_black_alpha(23)
        },
    );
    v.window_corner_radius = egui::CornerRadius::same(radius);
    v.selection.bg_fill = rgb(action).gamma_multiply(0.24);
    v.selection.stroke = Stroke::new(1_f32, fg);
    let normal = if dark {
        C::from_white_alpha(15)
    } else {
        C::from_black_alpha(9)
    };
    let rim = v.window_stroke;
    for (w, fill) in [
        (&mut v.widgets.noninteractive, normal),
        (&mut v.widgets.inactive, normal),
        (&mut v.widgets.hovered, rgb(action).gamma_multiply(0.16)),
        (&mut v.widgets.active, rgb(action).gamma_multiply(0.22)),
    ] {
        w.corner_radius = egui::CornerRadius::same(radius.min(10));
        w.fg_stroke = Stroke::new(1_f32, fg);
        w.bg_stroke = rim;
        w.weak_bg_fill = fill;
    }
    v.extreme_bg_color = rgb(glass);

    v.widgets.hovered.bg_stroke = Stroke::new(1.5_f32, rgb(action));
    v.widgets.active.bg_stroke = Stroke::new(2_f32, rgb(action));
    v.widgets.inactive.bg_fill = rgb(glass);
    v.window_shadow.color = C::from_black_alpha(32);
    ctx.set_visuals(v);
    let rect = ctx.screen_rect();
    let mut mesh = egui::Mesh::default();
    let n = 32u32;
    for j in 0..=n {
        for i in 0..=n {
            let x = i as f32 / n as f32;
            let y = j as f32 / n as f32;
            let mix = |a: C, b: C, f: f32| {
                let f = f.clamp(0., 1.);
                let c = |x: u8, y: u8| (x as f32 * (1. - f) + y as f32 * f) as u8;
                C::from_rgb(c(a.r(), b.r()), c(a.g(), b.g()), c(a.b(), b.b()))
            };
            let base = mix(rgb(sky), rgb(haze), 1. - (x - 0.97).hypot(y - 0.22) / 0.67);
            let color = mix(base, rgb(glow), 1. - (x - 0.07).hypot(y - 0.03) / 0.62);
            mesh.colored_vertex(
                rect.min + egui::vec2(rect.width() * x, rect.height() * y),
                color,
            );
            if i < n && j < n {
                let a = j * (n + 1) + i;
                let b = a + n + 1;
                mesh.add_triangle(a, b, a + 1);
                mesh.add_triangle(a + 1, b, b + 1);
            }
        }
    }
    ctx.layer_painter(egui::LayerId::background()).add(mesh);
}
pub fn brand(ui: &mut egui::Ui) {
    ui.horizontal(|ui| {
        ui.label(R::new("\u{f29e}").size(30.).color(primary(ui)));
        ui.label(title("CloudDrop", 24.));
    });
}
impl Desktop {
    pub fn sidebar(&mut self, ctx: &egui::Context) {
        egui::SidePanel::left("workspace")
            .exact_width(236.)
            .resizable(false)
            .frame(
                egui::Frame::new()
                    .fill(ctx.style().visuals.panel_fill)
                    .inner_margin(16)
                    .stroke(ctx.style().visuals.window_stroke),
            )
            .show(ctx, |ui| {
                egui::ScrollArea::vertical().show(ui, |ui| {
                    ui.add_space(6.);
                    brand(ui);
                    ui.add_space(21.);
                    ui.add_enabled_ui(!self.busy, |ui| self.navigation(ui));
                    ui.add_space(16.);
                    ui.vertical(|ui| {
                        ui.label(R::new(&self.release).size(12.).color(muted(ui)));
                        ui.horizontal(|ui| {
                            if ui
                                .button(if self.profile.light {
                                    "\u{f496}  Sombre"
                                } else {
                                    "\u{f5a2}  Clair"
                                })
                                .clicked()
                            {
                                self.profile.light = !self.profile.light;
                                let _ = self.save();
                            }
                            if !self.busy
                                && ui.button("\u{f1c3}").on_hover_text("Déconnexion").clicked()
                            {
                                self.request("logout", json!({}));
                            }
                        });
                        ui.label(title(&self.account, 16.));
                        ui.separator();
                        ui.label(
                            R::new(format!("{} dossiers locaux", self.profile.folders.len()))
                                .size(13.)
                                .color(muted(ui)),
                        );
                        ui.label(
                            R::new(if self.profile.paused {
                                "\u{f4c3}  En pause"
                            } else {
                                "\u{f299}  CloudDrop Sync"
                            })
                            .color(primary(ui)),
                        );
                    });
                });
            });
    }
}

pub fn action(ui: &mut egui::Ui, label: &str) -> egui::Response {
    let destructive = matches!(
        label,
        "Supprimer" | "Révoquer" | "Retirer l’accès" | "Retirer la photo" | "Quitter le dossier"
    );
    let tint = if destructive {
        if ui.visuals().dark_mode {
            rgb(0xffa5aa)
        } else {
            rgb(0x9f1735)
        }
    } else {
        primary(ui)
    };
    let icon = match label {
        "Partager" | "Copier le lien" => "\u{f470}  ",
        "Renommer" => "\u{f4cb}  ",
        "Déplacer" | "Mes fichiers" => "\u{f3d8}  ",
        "Aperçu" => "\u{f341}  ",
        "Actualiser" => "\u{f116}  ",
        "Supprimer" => "\u{f5de}  ",
        "Copier SHA-256" => "\u{f290}  ",
        _ => "",
    };
    let response = ui.add(
        egui::Button::new(R::new(format!("{icon}{label}")).size(14.).color(tint))
            .fill(tint.gamma_multiply(0.10))
            .corner_radius(10.)
            .min_size(egui::vec2(0., 34.)),
    );
    if response.has_focus() || response.hovered() {
        ui.painter().rect_stroke(
            response.rect,
            10.,
            Stroke::new(1.5_f32, tint),
            egui::StrokeKind::Inside,
        );
    }
    response
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn narrow_scaled_actions_fit() {
        for scale in [1.25, 1.5] {
            let ctx = egui::Context::default();
            fonts(&ctx);

            let mut input = egui::RawInput {
                screen_rect: Some(egui::Rect::from_min_size(
                    egui::Pos2::ZERO,
                    egui::vec2(720., 530.),
                )),
                ..Default::default()
            };
            input
                .viewports
                .get_mut(&egui::ViewportId::ROOT)
                .unwrap()
                .native_pixels_per_point = Some(scale);
            let _ = ctx.run(input, |ctx| {
                setup(ctx, "liquid", true);
                egui::SidePanel::left("test")
                    .exact_width(236.)
                    .show(ctx, |ui| {
                        let left = ui.min_rect().left();
                        brand(ui);
                        assert!(left >= 0. && ui.min_rect().right() <= 236.);
                    });
                egui::CentralPanel::default().show(ctx, |ui| {
                    ui.horizontal_wrapped(|ui| {
                        for label in [
                            "Partager",
                            "Renommer",
                            "Déplacer",
                            "Supprimer",
                            "Copier SHA-256",
                            "Aperçu",
                        ] {
                            let response = action(ui, label);
                            assert!(
                                response.rect.right() <= ctx.screen_rect().right() + 0.5,
                                "{label} {:?}",
                                response.rect
                            );
                        }
                    });
                });
            });
        }
    }
}
