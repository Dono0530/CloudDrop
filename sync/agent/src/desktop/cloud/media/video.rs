use super::*;
use ::windows::{
    core::HSTRING,
    Win32::{Media::MediaFoundation::*, System::Com::*},
};

struct Com;
impl Drop for Com {
    fn drop(&mut self) {
        unsafe { CoUninitialize() }
    }
}
struct Foundation;
impl Drop for Foundation {
    fn drop(&mut self) {
        unsafe {
            let _ = MFShutdown();
        }
    }
}

// Source Reader produces packed BGRX frames. Keep COM and the reader on one worker.
pub(super) fn decode(
    path: &std::path::Path,
    play: Option<(mpsc::SyncSender<egui::ColorImage>, egui::Context)>,
) -> Result<Option<(egui::ColorImage, u64)>> {
    unsafe {
        CoInitializeEx(None, COINIT_MULTITHREADED).ok()?;
        let _com = Com;
        MFStartup(MF_VERSION, MFSTARTUP_FULL)?;
        let _foundation = Foundation;
        let mut attrs = None;
        MFCreateAttributes(&mut attrs, 1)?;
        let attrs = attrs.unwrap();
        attrs.SetUINT32(&MF_SOURCE_READER_ENABLE_VIDEO_PROCESSING, 1)?;
        let reader = MFCreateSourceReaderFromURL(&HSTRING::from(path.as_os_str()), &attrs)?;
        let stream = MF_SOURCE_READER_FIRST_VIDEO_STREAM.0 as u32;
        reader.SetStreamSelection(MF_SOURCE_READER_ALL_STREAMS.0 as u32, false)?;
        reader.SetStreamSelection(stream, true)?;
        let mt = MFCreateMediaType()?;
        mt.SetGUID(&MF_MT_MAJOR_TYPE, &MFMediaType_Video)?;
        mt.SetGUID(&MF_MT_SUBTYPE, &MFVideoFormat_RGB32)?;
        reader.SetCurrentMediaType(stream, None, &mt)?;
        let duration = reader
            .GetPresentationAttribute(MF_SOURCE_READER_MEDIASOURCE.0 as u32, &MF_PD_DURATION)
            .ok()
            .and_then(|v| u64::try_from(&v).ok())
            .unwrap_or_default()
            / 10_000_000;
        let mut first = None;
        let mut next = 0;
        let mut last = None;
        let start = std::time::Instant::now();
        for _ in 0..1800 {
            let mut sample = None;
            let mut flags = 0;
            let mut time = 0;
            reader.ReadSample(
                stream,
                0,
                None,
                Some(&mut flags),
                Some(&mut time),
                Some(&mut sample),
            )?;
            if flags & (1 | 2) != 0 {
                break;
            }
            let Some(sample) = sample else { continue };
            let elapsed = time.saturating_sub(*first.get_or_insert(time));
            if elapsed > 120_000_000 {
                break;
            }
            if elapsed < next {
                continue;
            }
            next = elapsed + 670_000;
            // Some H.264 decoders report padded dimensions until the first sample.
            // Query the negotiated layout again before reading any pixels.
            let media = reader.GetCurrentMediaType(stream)?;
            let wh = media.GetUINT64(&MF_MT_FRAME_SIZE)?;
            let (w, h) = ((wh >> 32) as usize, wh as u32 as usize);
            ensure!(w > 0 && h > 0 && w <= 8192 && h <= 8192 && w * h <= 16_777_216);
            let stride = media
                .GetUINT32(&MF_MT_DEFAULT_STRIDE)
                .unwrap_or(w as u32 * 4) as i32;
            let pitch = stride.unsigned_abs() as usize;
            ensure!(pitch >= w * 4 && pitch <= 65536);
            let scale = (w as f32 / 960.).max(h as f32 / 720.).max(1.);
            let (dw, dh) = (
                ((w as f32 / scale) as usize).max(1),
                ((h as f32 / scale) as usize).max(1),
            );
            ensure!(
                media.GetGUID(&MF_MT_SUBTYPE)? == MFVideoFormat_RGB32,
                "Format RGB32 indisponible"
            );
            let buffer = sample.ConvertToContiguousBuffer()?;
            let mut ptr = std::ptr::null_mut();
            let mut len = 0;
            let mut rgb = Vec::with_capacity(dw * dh * 3);
            buffer.Lock(&mut ptr, None, Some(&mut len))?;
            // No fallible calls while the buffer is locked. Negative strides are bottom-up.
            if !ptr.is_null() && (len as usize) >= (h - 1) * pitch + w * 4 {
                let bytes = std::slice::from_raw_parts(ptr, len as usize);
                for y in 0..dh {
                    let row = y * h / dh;
                    let base = if stride < 0 { h - 1 - row } else { row } * pitch;
                    for x in 0..dw {
                        let i = base + (x * w / dw) * 4;
                        rgb.extend_from_slice(&[bytes[i + 2], bytes[i + 1], bytes[i]]);
                    }
                }
            }
            buffer.Unlock()?;
            ensure!(!rgb.is_empty());
            let frame = egui::ColorImage::from_rgb([dw, dh], &rgb);
            if let Some((tx, ctx)) = &play {
                let wait =
                    Duration::from_nanos(elapsed as u64 * 100).saturating_sub(start.elapsed());
                std::thread::sleep(wait.min(Duration::from_millis(250)));
                if matches!(tx.try_send(frame), Err(mpsc::TrySendError::Disconnected(_))) {
                    break;
                }
                ctx.request_repaint();
            } else {
                last = Some(frame);
                if elapsed >= 3_000_000 {
                    break;
                }
            }
        }
        Ok(last.map(|poster| (poster, duration)))
    }
}
