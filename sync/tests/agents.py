"""End-to-end tests with two real agents, each with a separate root and SQLite state.

Use the isolated local server, database and Python dependencies from server.py.
Set SYNC_AGENT to the path of the compiled native agent, then run:

    python sync/tests/agents.py

The test manages its own agent processes and temporary folders. It never uses
an installed agent's configuration or account.
"""

import http.client
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import subprocess
import tempfile
import threading
import time
import unittest

import server


class Agents(unittest.TestCase):
    request = server.SyncApi.request

    def setUp(self):
        self.exe = Path(os.environ["SYNC_AGENT"]).resolve(strict=True)
        server.SyncApi.setUp(self)
        tmp = tempfile.TemporaryDirectory(prefix="clouddrop-sync-")
        self.addCleanup(tmp.cleanup)
        self.work = Path(tmp.name).resolve()
        port = int(os.getenv("SYNC_TEST_PORT", "8787"))
        for device, token in (("A", self.a), ("B", self.b)):
            base = self.work / device
            root = base / "shared"
            root.mkdir(parents=True)
            key = base / "token"
            key.write_text(token, encoding="ascii")
            key.chmod(0o600)
            config = {
                "server": f"http://127.0.0.1:{port}",
                "token_file": str(key),
                "state_dir": str(base / "state"),
                "folders": [{"group_id": self.group, "root": str(root)}],
            }
            (base / "config.json").write_text(json.dumps(config), encoding="utf-8")
        self.left = self.work / "A" / "shared"
        self.right = self.work / "B" / "shared"

    def command(self, device, mode):
        return [self.exe, "--config", self.work / device / "config.json", mode]

    def once(self, device):
        subprocess.run(self.command(device, "once"), check=True, timeout=60, cwd=self.work)

    def pending(self):
        return self.request(self.b, "GET", "pending")

    @unittest.skipUnless(os.getenv("SYNC_TEST_SERVER"), "requires dedicated local server binary")
    def test_server_restart(self):
        # A second instance on a dedicated test port shares the disposable DB.
        port = 18973
        cfg = self.work / "A" / "config.json"
        config = json.loads(cfg.read_text())
        config["server"] = f"http://127.0.0.1:{port}"
        cfg.write_text(json.dumps(config))

        def start():
            proc = subprocess.Popen([os.environ["SYNC_TEST_SERVER"]],
                                    env=dict(os.environ, SYNC_LISTEN=f"127.0.0.1:{port}"))
            self.addCleanup(proc.wait, timeout=5)
            self.addCleanup(proc.terminate)
            time.sleep(1)
            self.assertIsNone(proc.poll())
            return proc

        server_process = start()
        worker = subprocess.Popen(self.command("A", "run"))
        self.addCleanup(worker.wait, timeout=5)
        self.addCleanup(worker.terminate)
        for hour in range(6):
            if hour in (1, 4):
                server_process.terminate()
                server_process.wait(timeout=5)
            (self.left / "clock.txt").write_text(str(hour))
            if hour in (1, 4):
                time.sleep(2)
                server_process = start()
            for _ in range(100):
                self.assertIsNone(worker.poll())
                if self.pending():
                    break
                time.sleep(.2)
            self.once("B")
            self.assertEqual((self.right / "clock.txt").read_text(), str(hour))

    def test_read_only_guest(self):
        key = server.digest(self.other)
        server.sql(f"INSERT INTO sync_invitations SELECT {self.group},user_id,'read','accepted' FROM sync_devices WHERE token_hash='{key}';"
                   f"INSERT INTO sync_guests(group_id,user_id,device_id) SELECT {self.group},user_id,id FROM sync_devices WHERE token_hash='{key}';")
        (self.work / "B" / "token").write_text(self.other)
        (self.left / "doc.txt").write_text("original")
        self.once("A")
        self.once("B")
        (self.right / "doc.txt").write_text("local")
        self.once("B")
        self.assertEqual((self.right / "doc.txt").read_text(), "original")
        self.assertIn("local", [p.read_text() for p in self.right.glob(".clouddrop-conflit-*")])
        self.assertEqual(self.request(self.a, "GET", "pending"), [])

    def test_selected_files_in_one_directory(self):
        server.sql(f"UPDATE sync_groups SET file_name='one.txt' WHERE id={self.group};")
        (self.left / "one.txt").write_bytes(b"first")
        (self.left / "two.txt").write_bytes(b"second")
        (self.left / "private.txt").write_bytes(b"private A")
        (self.right / "private.txt").write_bytes(b"private B")
        self.once("A")
        self.assertEqual([item["path"] for item in self.pending()], ["one.txt"])
        self.once("B")
        self.assertEqual((self.right / "one.txt").read_bytes(), b"first")
        self.assertFalse((self.right / "two.txt").exists())

        # A second group maps a different file under the very same local root.
        other = int(server.sql(f"""
            START TRANSACTION;
            INSERT INTO sync_groups (user_id,name,file_name)
              SELECT user_id,'Notes','two.txt' FROM sync_groups WHERE id={self.group};
            SET @gid = LAST_INSERT_ID();
            INSERT INTO sync_members (user_id,group_id,device_id)
              SELECT user_id,@gid,device_id FROM sync_members WHERE group_id={self.group};
            COMMIT;
            SELECT @gid;
        """))
        for root in (self.left, self.right):
            cfg = root.parent / "config.json"
            settings = json.loads(cfg.read_text(encoding="utf-8"))
            settings["folders"].append({"group_id": other, "root": str(root)})
            cfg.write_text(json.dumps(settings), encoding="utf-8")
        (self.left / "one.txt").write_bytes(b"updated first")
        self.once("A")
        self.once("B")
        self.assertEqual((self.right / "one.txt").read_bytes(), b"updated first")
        self.assertEqual((self.right / "two.txt").read_bytes(), b"second")
        self.assertEqual((self.left / "private.txt").read_bytes(), b"private A")
        self.assertEqual((self.right / "private.txt").read_bytes(), b"private B")
        paths = server.sql(f"SELECT relative_path FROM sync_entries WHERE group_id "
                           f"IN ({self.group},{other}) ORDER BY relative_path;")
        self.assertEqual(paths.splitlines(), ["one.txt", "two.txt"])

    def test_offline_edit_conflict_delete(self):
        source = self.left / "été.bin"
        target = self.right / source.name
        prefix = b"x" * (4 * 1024 * 1024)
        source.write_bytes(prefix + b"initial")
        self.once("A")
        self.assertFalse(target.exists())
        first, = self.pending()
        self.assertEqual(len(first["manifest"]["blocks"]), 2)
        self.once("B")
        self.assertTrue(target.read_bytes() == source.read_bytes())
        self.assertEqual(self.pending(), [])

        # A partial edit only changes the last block while B is offline.
        with source.open("r+b") as handle:
            handle.seek(len(prefix))
            handle.write(b"updated content")
        self.once("A")
        second, = self.pending()
        original, revised = first["manifest"]["blocks"], second["manifest"]["blocks"]
        self.assertEqual(original[0], revised[0])
        self.assertNotEqual(original[1], revised[1])
        self.assertTrue(target.read_bytes() == prefix + b"initial")
        self.once("B")
        self.assertTrue(target.read_bytes() == prefix + b"updated content")

        source.write_bytes(b"version A")
        target.write_bytes(b"independent version B")
        self.once("A")
        self.once("B")
        self.assertEqual(target.read_bytes(), b"version A")
        conflicts = list(self.right.glob(".clouddrop-conflit-*"))
        self.assertEqual(len(conflicts), 1)
        self.assertEqual(conflicts[0].read_bytes(), b"independent version B")
        self.assertEqual(self.request(self.a, "GET", "pending"), [])

        source.unlink()
        self.once("A")
        removal, = self.pending()
        self.assertTrue(removal["manifest"]["deleted"])
        self.once("B")
        self.assertFalse(target.exists())
        self.assertEqual(conflicts[0].read_bytes(), b"independent version B")
        self.assertEqual(self.pending(), [])
        self.assertEqual(self.request(self.a, "GET", "pending"), [])

    def test_resume_download(self):
        data = (b"x" * (4 * 1024 * 1024)) + b"second block"
        (self.left / "resume.bin").write_bytes(data)
        self.once("A")
        entry, = self.pending()
        first, second = entry["manifest"]["blocks"]
        downloads = []
        upstream = int(os.getenv("SYNC_TEST_PORT", "8787"))
        expected_auth = "Bearer " + self.b

        class CutOnce(BaseHTTPRequestHandler):
            """Forward device B's requests, truncating only the initial tail response."""
            def log_message(self, *args):
                pass

            def forward(self):
                if self.headers.get("Authorization") != expected_auth:
                    return self.send_error(403)
                client = http.client.HTTPConnection("127.0.0.1", upstream, timeout=15)
                try:
                    headers = {"Authorization": expected_auth}
                    if "Content-Type" in self.headers:
                        headers["Content-Type"] = self.headers["Content-Type"]
                    body = self.rfile.read(int(self.headers.get("Content-Length", 0)))
                    client.request(self.command, self.path, body, headers)
                    reply = client.getresponse()
                    payload = reply.read()
                    self.send_response(reply.status)
                    self.send_header("Content-Length", str(len(payload)))
                    self.end_headers()
                    if self.command == "GET" and "/blocks/" in self.path:
                        digest = self.path.rsplit("/", 1)[1]
                        downloads.append(digest)
                        if digest == second and downloads.count(second) == 1:
                            payload = payload[:1]
                    self.wfile.write(payload)
                finally:
                    client.close()

            do_GET = do_POST = do_PUT = forward

        with ThreadingHTTPServer(("127.0.0.1", 0), CutOnce) as proxy:
            cfg = self.work / "B" / "config.json"
            settings = json.loads(cfg.read_text(encoding="utf-8"))
            settings["server"] = f"http://127.0.0.1:{proxy.server_port}"
            cfg.write_text(json.dumps(settings), encoding="utf-8")
            thread = threading.Thread(target=proxy.serve_forever)
            thread.start()
            try:
                interrupted = subprocess.run(self.command("B", "once"), timeout=60, cwd=self.work,
                                             stderr=subprocess.PIPE)
                self.assertNotEqual(interrupted.returncode, 0)
                self.assertCountEqual(downloads, [first, second])
                self.assertFalse((self.right / "resume.bin").exists())
                self.assertEqual(self.pending(), [entry])
                self.once("B")
                self.assertCountEqual(downloads, [first, second, second])
                self.assertTrue((self.right / "resume.bin").read_bytes() == data)
                self.assertEqual(self.pending(), [])
            finally:
                proxy.shutdown()
                thread.join()

    def test_rate_limits(self):
        for side in ("A","B"):
            cfg=self.work/side/"config.json"
            cfg.write_text(json.dumps(dict(json.loads(cfg.read_text()),upload_kib=128,download_kib=128)))
        payload=os.urandom(160*1024)
        (self.left/"pace.bin").write_bytes(payload)
        for side in ("A","B"):
            start=time.monotonic()
            self.once(side)
            self.assertGreater(time.monotonic()-start,1.1)
        self.assertEqual((self.right/"pace.bin").read_bytes(),payload)

    def test_live_pair(self):
        agents = [subprocess.Popen(self.command(side, "run"), cwd=self.work) for side in ("A","B")]
        def until(predicate):
            deadline=time.monotonic()+8
            while not predicate():
                self.assertLess(time.monotonic(),deadline)
                time.sleep(.05)
        try:
            until(lambda: server.sql(f"SELECT COUNT(*) FROM sync_members WHERE group_id={self.group} AND last_sync IS NOT NULL;")=="2")
            src=self.left/"live.txt"
            dst=self.right/src.name
            start=time.monotonic()
            src.write_bytes(b"live")
            until(lambda: dst.exists() and dst.read_bytes()==b"live")
            print("Live transfer seconds",round(time.monotonic()-start,3))
            until(lambda: not self.pending())
            src.unlink()
            until(lambda: not dst.exists() and not self.pending())
            if os.name=="nt":
                self.assertFalse(list(self.right.glob(".clouddrop-corbeille-*")))
        finally:
            for proc in agents:
                proc.terminate()
                proc.wait(timeout=5)

    def test_background_change(self):
        with subprocess.Popen(self.command("A", "run"), cwd=self.work) as agent:
            def wait_for(condition, message):
                start = time.monotonic()
                while not condition():
                    self.assertIsNone(agent.poll(), "Agent quit before detecting the edit")
                    if time.monotonic() - start > 20:
                        self.fail(message)
                    time.sleep(0.25)

            try:
                # Create the file after the initial reconciliation, not during startup.
                wait_for(lambda: server.sql(
                    f"SELECT COUNT(*) FROM sync_members WHERE group_id={self.group} "
                    "AND last_sync IS NOT NULL;"
                ) == "1", "No initial sync status from agent A")
                (self.left / "note.txt").write_bytes(b"watched file")
                wait_for(self.pending, "No queue entry for a new file while A was running")
                self.once("B")
                self.assertEqual((self.right / "note.txt").read_bytes(), b"watched file")
                self.assertEqual(self.pending(), [])
            finally:
                if agent.poll() is None:
                    agent.terminate()
                    try:
                        agent.wait(timeout=5)
                    except subprocess.TimeoutExpired:
                        agent.kill()


if __name__ == "__main__":
    unittest.main(verbosity=2)
