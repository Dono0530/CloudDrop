"""Integration test for the local CloudDrop sync service.

Use Python 3.10+, the MariaDB command-line client and an isolated MySQL/MariaDB
database named *_test on 127.0.0.1. Import config/schema.sql and
config/migrations/20261229_sync.sql, then start the server on this same database.
Set DATABASE_URL explicitly, e.g. mysql://tester:password@127.0.0.1:3306/cd_test.
Set MARIADB to the mariadb executable if not on PATH and SYNC_TEST_PORT to
override port 8787. Run from the repository root:

    python -m pip install zstandard blake3
    python sync/tests/server.py

Only randomly named fixture accounts are removed, via foreign key cascades.
"""

import hashlib
import http.client
import json
import os
import re
import secrets
import subprocess
import unittest
from urllib.parse import unquote, urlsplit

import blake3
import zstandard


def sql(statement):
    db = urlsplit(os.environ["DATABASE_URL"])
    if (db.scheme != "mysql" or db.hostname != "127.0.0.1" or not db.username
            or not re.fullmatch(r"/[A-Za-z0-9_]+_test", db.path)):
        raise ValueError("Set DATABASE_URL to a disposable local mysql://...@127.0.0.1/..._test")
    return subprocess.run(
        [os.environ.get("MARIADB", "mariadb"), "--no-defaults", "--protocol=tcp",
         "--host=127.0.0.1", f"--port={db.port or 3306}", "--batch", "--skip-column-names",
         "--user=" + unquote(db.username), "--database=" + db.path[1:]],
        env=dict(os.environ, MYSQL_PWD=unquote(db.password or "")),
        input=statement, text=True, stdout=subprocess.PIPE, check=True, timeout=15,
    ).stdout.strip()


def token():
    return "cds_" + secrets.token_hex(32)


def digest(key):
    return hashlib.sha256(key.encode()).hexdigest()


class SyncApi(unittest.TestCase):
    def setUp(self):
        self.a, self.b, self.other = token(), token(), token()
        owner = "sync_fixture_" + secrets.token_hex(12)
        self.addCleanup(sql, f"DELETE FROM users WHERE pseudo IN ('{owner}', '{owner}_2');")
        # No raw access tokens go to MySQL. Dummy accounts have no password login.
        group = sql(f"""
            START TRANSACTION;
            INSERT INTO users (pseudo,mdp,password_auth_enabled,email,email_verified_at)
              VALUES ('{owner}','!',0,'{owner}@example.invalid',NOW());
            SET @uid = LAST_INSERT_ID();
            INSERT INTO users (pseudo,mdp,password_auth_enabled,email,email_verified_at)
              VALUES ('{owner}_2','!',0,'{owner}_2@example.invalid',NOW());
            SET @other = LAST_INSERT_ID();
            INSERT INTO sync_devices (user_id,name,token_hash,session_version) VALUES
              (@uid,'A','{digest(self.a)}',0), (@uid,'B','{digest(self.b)}',0),
              (@other,'X','{digest(self.other)}',0);
            INSERT INTO sync_groups (user_id,name) VALUES (@uid,'Documents');
            SET @gid = LAST_INSERT_ID();
            INSERT INTO sync_members (user_id,group_id,device_id)
              SELECT @uid,@gid,id FROM sync_devices WHERE user_id=@uid;
            COMMIT;
            SELECT @gid;
        """)
        self.group = int(group)

    def request(self, key, method, route, body=None, expect=(200,)):
        path = "/sync/v1/groups" + (f"/{self.group}/{route}" if route else "")
        headers = {"Authorization": f"Bearer {key}"} if key else {}
        if isinstance(body, bytes):
            headers["Content-Type"] = "application/octet-stream"
        elif body is not None:
            headers["Content-Type"] = "application/json"
            body = json.dumps(body).encode()
        client = http.client.HTTPConnection("127.0.0.1", int(os.getenv("SYNC_TEST_PORT", "8787")),
                                           timeout=15)
        try:
            client.request(method, path, body=body, headers=headers)
            response = client.getresponse()
            payload = response.read()
            self.assertIn(response.status, expect, f"{method} {path}: {payload[:200]!r}")
            if response.status not in (200, 409) or not payload:
                return None
            if route.startswith("blocks/"):
                return payload
            return json.loads(payload)
        finally:
            client.close()

    def test_guest_rights(self):
        key = self.other
        group = self.group
        guest = f"(SELECT user_id FROM sync_devices WHERE token_hash='{digest(key)}')"
        sql(f"INSERT INTO sync_invitations VALUES ({group},{guest},'read','accepted');"
            f"INSERT INTO sync_guests(group_id,user_id,device_id) SELECT {group},user_id,id FROM sync_devices WHERE token_hash='{digest(key)}';")
        self.assertTrue(self.request(key, "GET", "")[0]["read_only"])
        content = b"demo"
        block = blake3.blake3(content).hexdigest()
        payload = zstandard.ZstdCompressor().compress(content)
        change = {"path":"test.txt","base":0,"manifest":{"size":4,"blocks":[block],"deleted":False}}
        self.request(key,"PUT","blocks/"+block,payload,expect=(403,))
        self.request(self.a,"PUT","blocks/"+block,payload,expect=(200,201,204))
        self.request(key,"POST","commit",change,expect=(403,))
        entry = self.request(self.a,"POST","commit",change)
        self.assertEqual(self.request(key,"GET","pending"),[entry])
        sql(f"UPDATE sync_invitations SET permission='write' WHERE group_id={group}")
        self.request(key,"POST","commit",dict(change,path="guest.txt"))
        sql(f"DELETE FROM sync_invitations WHERE group_id={group}")
        self.request(key,"GET","pending",expect=(403,))
        self.request(key,"GET","blocks/"+block,expect=(403,))
        self.assertEqual(self.request(key,"GET",""),[])

    def test_delivery(self):
        a, b, outsider = self.a, self.b, self.other
        self.request(None, "GET", "", expect=(401,))
        self.request(token(), "GET", "", expect=(401,))
        self.assertEqual(self.request(a, "GET", ""), [
            {"id": self.group, "name": "Documents", "file_name": None}
        ])
        self.assertEqual(self.request(outsider, "GET", ""), [])
        self.request(outsider, "GET", "pending", expect=(403, 404))
        self.assertEqual(self.request(b, "GET", "pending"), [])

        # Simulate a disconnect after the first full block. Only the tail is missing.
        first = b"x" * (4 * 1024 * 1024)
        tail = b"first revision"
        replacement = b"second revision"
        h1, h2, h3 = [blake3.blake3(data).hexdigest() for data in (first, tail, replacement)]
        compress = zstandard.ZstdCompressor().compress
        self.request(a, "PUT", f"blocks/{h1}", compress(tail), expect=(400, 422))
        self.assertCountEqual(self.request(a, "POST", "missing", [h1, h2]), [h1, h2])
        self.request(a, "PUT", f"blocks/{h1}", compress(first), expect=(200, 201, 204))
        self.assertEqual(self.request(a, "POST", "missing", [h1, h2]), [h2])
        self.request(a, "PUT", f"blocks/{h2}", compress(tail), expect=(200, 201, 204))
        self.request(outsider, "GET", f"blocks/{h1}", expect=(403, 404))
        self.request(outsider, "POST", "missing", [h1], expect=(403, 404))

        write = {"path": "docs/rapport.txt", "base": 0, "manifest": {
            "size": len(first) + len(tail), "deleted": False, "blocks": [h1, h2]
        }}
        self.request(outsider, "POST", "commit", write, expect=(403, 404))
        old = self.request(a, "POST", "commit", write)
        self.assertEqual(old["manifest"], write["manifest"])
        self.assertEqual(old["path"], write["path"])
        self.assertEqual(self.request(a, "POST", "commit", write), old)
        self.assertEqual(self.request(a, "GET", "pending"), [])
        self.assertEqual(self.request(b, "GET", "pending"), [old])
        read = zstandard.ZstdDecompressor().decompress
        downloaded = b"".join(read(self.request(b, "GET", f"blocks/{h}"))
                              for h in old["manifest"]["blocks"])
        self.assertEqual(downloaded, first + tail)

        self.request(a, "PUT", f"blocks/{h3}", compress(replacement), expect=(200, 201, 204))
        update = dict(write, base=old["revision"], manifest={
            "size": len(first) + len(replacement), "deleted": False, "blocks": [h1, h3]
        })
        current = self.request(a, "POST", "commit", update)
        self.assertGreater(current["revision"], old["revision"])
        self.assertEqual(current["id"], old["id"])
        stale = dict(write, base=old["revision"])
        self.assertEqual(self.request(b, "POST", "commit", stale, expect=(409,)), current)
        self.assertEqual(self.request(b, "GET", "pending"), [current])

        def ack(entry):
            payload = {"id": entry["id"], "revision": entry["revision"]}
            self.request(b, "POST", "ack", payload, expect=(204,))

        ack(old)
        self.assertEqual(self.request(b, "GET", "pending"), [current])
        ack(current)
        self.assertEqual(self.request(b, "GET", "pending"), [])
        deletion = dict(write, base=current["revision"],
                        manifest={"size": 0, "deleted": True, "blocks": []})
        removed = self.request(a, "POST", "commit", deletion)
        self.assertTrue(removed["manifest"]["deleted"])
        self.assertGreater(removed["revision"], current["revision"])
        self.assertEqual(self.request(b, "GET", "pending"), [removed])
        ack(removed)
        self.assertEqual(self.request(b, "GET", "pending"), [])
        self.request(b, "POST", "status", {"ok": True}, expect=(204,))
        sql("UPDATE users SET session_version=session_version+1 WHERE id="
            f"(SELECT user_id FROM sync_groups WHERE id={self.group});")
        self.request(b, "GET", "", expect=(401,))


if __name__ == "__main__":
    unittest.main(verbosity=2)
