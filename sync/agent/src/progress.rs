use serde::{Deserialize, Serialize};
use std::{
    path::Path,
    sync::{
        atomic::{AtomicU64, Ordering},
        Arc, Mutex,
    },
    time::Instant,
};

#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct Sample {
    pub id: u64,
    pub group: i64,
    pub name: String,
    pub upload: bool,
    pub total: u64,
    pub done: u64,
    pub wire: u64,
    pub seconds: f64,
    pub finished: bool,
}

struct Meter {
    sample: Sample,
    started: Instant,
    last: Instant,
}

pub struct Activity(Arc<Mutex<Meter>>);
impl Activity {
    pub fn new(group: i64, path: &Path, upload: bool, total: u64, done: u64) -> Self {
        static NEXT: AtomicU64 = AtomicU64::new(1);
        let sample = Sample {
            id: NEXT.fetch_add(1, Ordering::Relaxed),
            group,
            name: path
                .file_name()
                .unwrap_or_default()
                .to_string_lossy()
                .into_owned(),
            upload,
            total,
            done,
            wire: 0,
            seconds: 0.,
            finished: false,
        };
        let now = Instant::now();
        Self(Arc::new(Mutex::new(Meter {
            sample,
            started: now,
            last: now,
        })))
    }
    pub fn block(&self, size: usize) -> Block {
        Block {
            meter: self.0.clone(),
            size: size as u64,
            reported: 0,
        }
    }
}
impl Meter {
    fn emit(&mut self) {
        self.sample.seconds = self.started.elapsed().as_secs_f64();
        self.last = Instant::now();
        eprintln!("SYNC_FILE {}", serde_json::to_string(&self.sample).unwrap());
    }
}
impl Drop for Activity {
    fn drop(&mut self) {
        if cfg!(feature = "native") {
            let mut m = self.0.lock().unwrap();
            if m.sample.wire > 0 {
                m.sample.finished = true;
                m.emit();
            }
        }
    }
}

// Request bodies use compressed bytes. Convert each block's progress independently
// so concurrent requests and verified local blocks share one logical file size.
pub struct Block {
    meter: Arc<Mutex<Meter>>,
    size: u64,
    reported: u64,
}
impl Block {
    pub fn advance(&mut self, delta: usize, pos: usize, length: usize) {
        if !cfg!(feature = "native") {
            return;
        }
        let mut m = self.meter.lock().unwrap();
        if m.sample.finished {
            return;
        }
        let first = m.sample.wire == 0 && delta > 0;
        m.sample.wire += delta as u64;
        if length > 0 {
            let done = self.size * pos.min(length) as u64 / length as u64;
            m.sample.done += done.saturating_sub(self.reported);
            self.reported = done;
        }
        if first || (m.sample.wire > 0 && m.last.elapsed().as_millis() >= 200) {
            m.emit();
        }
    }
    pub fn reused(mut self) {
        self.advance(0, 1, 1);
    }
}
#[cfg(all(test, feature = "native"))]
mod tests {
    use super::*;
    #[test]
    fn parallel_compressed_and_reused_blocks() {
        let a = Activity::new(1, Path::new("x"), false, 300, 0);
        let mut b = a.block(100);
        a.block(100).reused();
        b.advance(10, 10, 20);
        a.block(100).advance(25, 25, 25);
        assert_eq!(a.0.lock().unwrap().sample.done, 250);
        b.advance(10, 20, 20);
        let m = a.0.lock().unwrap();
        assert_eq!((m.sample.done, m.sample.wire), (300, 45));
    }
}
