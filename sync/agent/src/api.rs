//! HTTP transport. The sync loop owns retries and verifies decompressed blocks.
use anyhow::{ensure, Result};
use commun::{
    valid_hash, valid_path, Ack, Commit, Entry, Group, Status, MAX_BLOCKS, PREFIX, WIRE_LIMIT,
};
use reqwest::{header, Client, RequestBuilder, Response, StatusCode, Url};
use serde::de::DeserializeOwned;
use std::{collections::HashSet, time::Duration};

// Each compact manifest contains at most MAX_BLOCKS quoted hashes and a short path.
const ENTRY_LIMIT: usize = MAX_BLOCKS * 68 + 8192;
const PAGE_SIZE: usize = 8;

#[derive(Clone)]
pub struct Api {
    client: Client,
    groups_url: String,
    up: Pace,
    down: Pace,
}

#[derive(Default, Clone)]
struct Pace(u32, std::sync::Arc<tokio::sync::Mutex<()>>);
impl Pace {
    async fn wait(&self, n: usize) {
        if self.0 == 0 {
            return;
        }
        let _guard = self.1.lock().await;
        tokio::time::sleep(Duration::from_secs_f64(n as f64 / (1024. * self.0 as f64))).await;
    }
}
pub enum Outcome {
    Applied(Entry),
    Conflict(Entry),
}

fn validate(entry: &Entry) -> Result<()> {
    ensure!(
        entry.id > 0 && entry.revision > 0 && valid_path(&entry.path),
        "invalid sync entry"
    );
    entry.manifest.validate()
}

async fn bounded(mut response: Response, limit: usize) -> Result<Vec<u8>> {
    let advertised = response.content_length().unwrap_or(0);
    ensure!(advertised <= limit as u64, "oversized sync response");
    let mut data = Vec::with_capacity(advertised as usize);
    while let Some(chunk) = response.chunk().await? {
        ensure!(chunk.len() <= limit - data.len(), "oversized sync response");
        data.extend_from_slice(&chunk);
    }
    Ok(data)
}

async fn send(request: RequestBuilder, expected: StatusCode) -> Result<Response> {
    let response = request.send().await?;
    #[cfg(feature = "native")]
    eprintln!("SYNC_PROGRESS");
    ensure!(
        response.status() == expected,
        "CloudDrop HTTP {}",
        response.status()
    );
    Ok(response)
}

async fn json<T: DeserializeOwned>(request: RequestBuilder, limit: usize) -> Result<T> {
    let response = send(request, StatusCode::OK).await?;
    Ok(serde_json::from_slice(&bounded(response, limit).await?)?)
}

impl Api {
    pub fn new(server: &str, token: &str) -> Result<Self> {
        let url = Url::parse(server)?;
        let local = matches!(url.host_str(), Some("127.0.0.1" | "localhost"));
        ensure!(
            url.scheme() == "https" || (local && url.scheme() == "http"),
            "HTTPS required"
        );
        ensure!(
            url.username().is_empty()
                && url.password().is_none()
                && url.query().is_none()
                && url.fragment().is_none()
                && url.path() == "/",
            "expected server origin only"
        );
        ensure!(
            token.strip_prefix("cds_").is_some_and(valid_hash),
            "invalid device token"
        );
        let mut auth = header::HeaderValue::from_str(&format!("Bearer {token}"))?;
        auth.set_sensitive(true);
        let mut headers = header::HeaderMap::new();
        headers.insert(header::AUTHORIZATION, auth);
        let mut builder = Client::builder()
            .default_headers(headers)
            .redirect(reqwest::redirect::Policy::none())
            .retry(reqwest::retry::never())
            .connect_timeout(Duration::from_secs(10))
            .timeout(Duration::from_secs(120));
        if local {
            builder = builder.no_proxy();
        }
        Ok(Self {
            client: builder.build()?,
            up: Pace::default(),
            down: Pace::default(),
            groups_url: format!("{}{PREFIX}/groups", url.origin().ascii_serialization()),
        })
    }

    pub fn limits(mut self, up: u32, down: u32) -> Self {
        self.up.0 = up;
        self.down.0 = down;
        self
    }
    pub async fn changes(&self, ids: &str) {
        let res = self
            .client
            .get(format!("{}/changes", self.groups_url))
            .query(&[("ids", ids)])
            .timeout(Duration::from_secs(29))
            .send()
            .await;
        if !matches!(res,Ok(r) if r.status()==StatusCode::NO_CONTENT) {
            tokio::time::sleep(Duration::from_secs(3)).await;
        }
    }
    fn endpoint(&self, g: i64, route: &str) -> String {
        format!("{}/{g}/{route}", self.groups_url)
    }

    pub async fn groups(&self) -> Result<Vec<Group>> {
        let groups: Vec<Group> = json(self.client.get(&self.groups_url), ENTRY_LIMIT).await?;
        for group in &groups {
            ensure!(
                group.id > 0 && !group.name.chars().any(char::is_control),
                "invalid group"
            );
            if let Some(name) = &group.file_name {
                ensure!(
                    valid_path(name) && !name.contains('/'),
                    "invalid group filename"
                );
            }
        }
        Ok(groups)
    }

    pub async fn pending(&self, g: i64) -> Result<Vec<Entry>> {
        let page: Vec<Entry> = json(
            self.client.get(self.endpoint(g, "pending")),
            PAGE_SIZE * ENTRY_LIMIT,
        )
        .await?;
        ensure!(page.len() <= PAGE_SIZE, "oversized sync page");
        for entry in &page {
            validate(entry)?;
        }
        Ok(page)
    }

    pub async fn missing(&self, g: i64, hashes: &[String]) -> Result<Vec<String>> {
        ensure!(
            hashes.len() <= MAX_BLOCKS && hashes.iter().all(|h| valid_hash(h)),
            "invalid hashes"
        );
        let missing: Vec<String> = json(
            self.client.post(self.endpoint(g, "missing")).json(hashes),
            ENTRY_LIMIT,
        )
        .await?;
        let mut requested: HashSet<_> = hashes.iter().map(String::as_str).collect();
        ensure!(
            missing.iter().all(|h| requested.remove(h.as_str())),
            "unexpected missing block"
        );
        Ok(missing)
    }

    pub async fn upload(
        &self,
        g: i64,
        hash: &str,
        wire: Vec<u8>,
        progress: crate::progress::Block,
    ) -> Result<()> {
        ensure!(
            valid_hash(hash) && !wire.is_empty() && wire.len() <= WIRE_LIMIT,
            "invalid block"
        );
        let length = wire.len();
        let request = self
            .client
            .put(self.endpoint(g, &format!("blocks/{hash}")))
            .header(header::CONTENT_TYPE, "application/zstd")
            .timeout(Duration::from_secs(
                120 + if self.up.0 == 0 {
                    0
                } else {
                    4 * WIRE_LIMIT as u64 / (1024 * self.up.0 as u64)
                },
            ))
            .header(header::CONTENT_LENGTH, length);
        let request = if self.up.0 == 0 && !cfg!(feature = "native") {
            request.body(wire)
        } else {
            let pace = self.up.clone();
            let stream = futures::stream::unfold(
                (wire, 0, pace, progress),
                |(data, pos, pace, mut progress)| async move {
                    if pos >= data.len() {
                        return None;
                    }
                    let end = (pos + if pace.0 == 0 { 65536 } else { 16384 }).min(data.len());
                    pace.wait(end - pos).await;
                    progress.advance(end - pos, end, data.len());
                    let part = data[pos..end].to_vec();
                    Some((Ok::<_, std::io::Error>(part), (data, end, pace, progress)))
                },
            );
            request.body(reqwest::Body::wrap_stream(stream))
        };
        send(request, StatusCode::NO_CONTENT).await?;
        Ok(())
    }

    pub async fn download(
        &self,
        g: i64,
        hash: &str,
        mut progress: crate::progress::Block,
    ) -> Result<Vec<u8>> {
        ensure!(valid_hash(hash), "invalid block hash");
        let request = self.client.get(self.endpoint(g, &format!("blocks/{hash}")));
        let mut r = send(
            request.timeout(Duration::from_secs(
                120 + if self.down.0 == 0 {
                    0
                } else {
                    4 * WIRE_LIMIT as u64 / (1024 * self.down.0 as u64)
                },
            )),
            StatusCode::OK,
        )
        .await?;
        let length = r.content_length().unwrap_or_default() as usize;
        let mut buf = Vec::new();
        while let Some(c) = r.chunk().await? {
            ensure!(buf.len() + c.len() <= WIRE_LIMIT, "oversized block");
            self.down.wait(c.len()).await;
            buf.extend_from_slice(&c);
            progress.advance(c.len(), buf.len(), length);
        }
        progress.advance(0, 1, 1);
        Ok(buf)
    }

    pub async fn commit(&self, g: i64, change: &Commit) -> Result<Outcome> {
        ensure!(
            valid_path(&change.path) && change.base >= 0,
            "invalid local change"
        );
        change.manifest.validate()?;
        let response = self
            .client
            .post(self.endpoint(g, "commit"))
            .json(change)
            .send()
            .await?;
        let code = response.status();
        ensure!(
            matches!(code, StatusCode::OK | StatusCode::CONFLICT),
            "CloudDrop HTTP {code}"
        );
        let entry: Entry = serde_json::from_slice(&bounded(response, ENTRY_LIMIT).await?)?;
        validate(&entry)?;
        ensure!(entry.path == change.path, "unexpected commit path");
        if code == StatusCode::CONFLICT {
            Ok(Outcome::Conflict(entry))
        } else {
            ensure!(
                entry.manifest == change.manifest,
                "unexpected committed manifest"
            );
            Ok(Outcome::Applied(entry))
        }
    }

    pub async fn ack(&self, g: i64, entry: &Entry) -> Result<()> {
        let ack = Ack {
            id: entry.id,
            revision: entry.revision,
        };
        send(
            self.client.post(self.endpoint(g, "ack")).json(&ack),
            StatusCode::NO_CONTENT,
        )
        .await?;
        Ok(())
    }

    pub async fn status(&self, g: i64, ok: bool) -> Result<()> {
        send(
            self.client
                .post(self.endpoint(g, "status"))
                .json(&Status { ok }),
            StatusCode::NO_CONTENT,
        )
        .await?;
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use commun::Manifest;

    #[test]
    fn device_credentials_only_go_to_an_origin() {
        let token = format!("cds_{}", "a".repeat(64));
        for origin in [
            "https://example.test/",
            "http://127.0.0.1:8787",
            "http://localhost",
        ] {
            assert!(Api::new(origin, &token).is_ok());
        }
        for origin in [
            "http://example.test",
            "http://localhost.example.test",
            "https://u@example.test",
            "https://example.test/path",
            "https://example.test/?x",
            "https://example.test/#x",
        ] {
            assert!(Api::new(origin, &token).is_err());
        }
        assert!(Api::new("https://example.test", "bad").is_err());
    }

    #[test]
    fn invalid_queue_entries_are_rejected() {
        let mut entry = Entry {
            id: 1,
            revision: 1,
            path: "documents/note.txt".into(),
            manifest: Manifest::tombstone(),
        };
        assert!(validate(&entry).is_ok());
        entry.path = "../note.txt".into();
        assert!(validate(&entry).is_err());
        entry.path = "note.txt".into();
        entry.manifest.size = 10;
        assert!(validate(&entry).is_err());
    }
}
