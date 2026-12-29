//! Wire protocol shared by the CloudDrop service and native clients.
use anyhow::{ensure, Result};
use serde::{Deserialize, Serialize};
use std::io::Read;

pub const BLOCK: usize = 4 * 1024 * 1024;
pub const WIRE_LIMIT: usize = BLOCK + 65536;
pub const MAX_BLOCKS: usize = 16384;
pub const PREFIX: &str = "/sync/v1";

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct Group {
    pub id: i64,
    pub name: String,
    pub file_name: Option<String>,
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub read_only: bool,
}

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct Manifest {
    pub size: u64,
    pub deleted: bool,
    pub blocks: Vec<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct Commit {
    pub path: String,
    pub base: i64,
    pub manifest: Manifest,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct Entry {
    pub id: i64,
    pub path: String,
    pub revision: i64,
    pub manifest: Manifest,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct Ack {
    pub id: i64,
    pub revision: i64,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct Status {
    pub ok: bool,
}

pub fn hash(bytes: &[u8]) -> String {
    blake3::hash(bytes).to_hex().to_string()
}

pub fn valid_hash(s: &str) -> bool {
    s.len() == 64
        && s.bytes()
            .all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b))
}

pub fn valid_path(path: &str) -> bool {
    !path.is_empty()
        && path.len() <= 1024
        && path.split('/').all(|part| {
            let lower = part.to_lowercase();
            let stem = lower.split('.').next().unwrap_or("").trim_end();
            !part.is_empty()
                && part.len() <= 255
                && !part.ends_with(['.', ' '])
                && !part
                    .chars()
                    .any(|c| c.is_control() || r#"\:*?"<>|"#.contains(c))
                && !matches!(
                    stem,
                    "con" | "nul" | "aux" | "prn" | "conin$" | "conout$" | ".git"
                )
                && lower != ".git"
                && !lower.starts_with(".clouddrop-")
                && !["com", "lpt"].iter().any(|prefix| {
                    stem.strip_prefix(prefix)
                        .is_some_and(|s| s.chars().count() == 1 && "0123456789¹²³".contains(s))
                })
        })
}

impl Manifest {
    pub fn tombstone() -> Self {
        Self {
            size: 0,
            deleted: true,
            blocks: vec![],
        }
    }
    pub fn validate(&self) -> Result<()> {
        ensure!(!self.deleted || self.size == 0, "invalid tombstone");
        ensure!(
            self.blocks.len() <= MAX_BLOCKS
                && self.size.div_ceil(BLOCK as u64) == self.blocks.len() as u64
                && self.blocks.iter().all(|h| valid_hash(h)),
            "invalid manifest"
        );
        Ok(())
    }
    pub fn fingerprint(&self) -> String {
        let mut h = blake3::Hasher::new();
        h.update(&[self.deleted as u8]);
        h.update(&self.size.to_le_bytes());
        for b in &self.blocks {
            h.update(b.as_bytes());
        }
        h.finalize().to_hex().to_string()
    }
    pub fn block_len(&self, index: usize) -> usize {
        (self.size - index as u64 * BLOCK as u64).min(BLOCK as u64) as usize
    }
}

pub fn compress(data: &[u8]) -> Result<Vec<u8>> {
    ensure!(
        !data.is_empty() && data.len() <= BLOCK,
        "invalid block size"
    );
    Ok(zstd::bulk::compress(data, 2)?)
}

pub fn decompress(body: &[u8], expected: &str) -> Result<Vec<u8>> {
    ensure!(body.len() <= WIRE_LIMIT, "oversize frame");
    let mut decoder = zstd::stream::read::Decoder::new(body)?;
    decoder.window_log_max(23)?;
    let mut raw = Vec::new();
    decoder.take(BLOCK as u64 + 1).read_to_end(&mut raw)?;
    ensure!(
        !raw.is_empty() && raw.len() <= BLOCK && hash(&raw) == expected,
        "block integrity"
    );
    Ok(raw)
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn portable_paths() {
        for p in [
            "",
            "/",
            "../a",
            "foo//a",
            "C:/file",
            "x:y",
            "a\\b",
            "LPT1.txt",
            "a/..",
            "x/.git/config",
            "nul.exe",
            ".clouddrop-tmp",
        ] {
            assert!(!valid_path(p), "{p}");
        }
        assert!(valid_path("Données/été 2026.csv"));
    }
    #[test]
    fn integrity() {
        let wire = compress(b"hello").unwrap();
        assert_eq!(decompress(&wire, &hash(b"hello")).unwrap(), b"hello");
        assert!(decompress(&wire, &hash(b"world")).is_err());
        let oversized = zstd::bulk::compress(&vec![0; BLOCK + 1], 1).unwrap();
        assert!(decompress(&oversized, &hash(&vec![0; BLOCK + 1])).is_err());
    }
    #[test]
    fn deletion_is_not_empty_file() {
        let deleted = Manifest::tombstone();
        let mut empty = deleted.clone();
        empty.deleted = false;
        assert_ne!(deleted.fingerprint(), empty.fingerprint());
        empty.size = 1;
        assert!(empty.validate().is_err());
    }
}
