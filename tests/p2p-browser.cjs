// Run from the repository root with Playwright, Chromium and PHP CLI.
// Stub the site's login/bootstrap only. Use the actual PHP room store and WebRTC.
const { chromium } = require('playwright');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { randomBytes } = require('node:crypto');

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH });
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'cd-peer-'));
    const html = fs.readFileSync('php/p2p.php', 'utf8').split('<section')[1].split('</section>')[0];
    const pageFor = async user => {
        const page = await browser.newPage();
        page.setDefaultTimeout(15000);
        page.on('pageerror', console.error);
        await page.route('http://localhost/p2p*', route => {
            if (route.request().method() === 'GET') {
                return route.fulfill({ contentType: 'text/html; charset=utf-8', body: '<section' +
                    html.replace(/<\?[^]*?\?>/g, '').replace('data-member=""', 'data-member="' + user + '"') + '</section>' });
            }
            const result = JSON.parse(execFileSync(process.env.PHP || 'php', ['-r',
                'require "includes/PeerRooms.php"; echo json_encode((new PeerRooms($argv[1]))->request(json_decode(stream_get_contents(STDIN),true), (int)$argv[2], time()));',
                dir, String(user)], { input: route.request().postData() }));
            return route.fulfill({ status: result.error || 200, json: result });
        });
        return async url => {
            await page.goto(url);
            await page.addScriptTag({ path: 'js/p2p.js' });
            return page;
        };
    };
    try {
        const sender = await (await pageFor(1))('http://localhost/p2p');
        assert.ok(await sender.isDisabled('#create'));
        const buffer = randomBytes(2097155);
        await sender.setInputFiles('#file', { name: 'essai.bin', mimeType: 'application/octet-stream', buffer });
        await sender.click('#create');
        await sender.waitForSelector('#url');
        assert.equal(await sender.textContent('#filename'), 'essai.bin');
        assert.match(await sender.textContent('#remaining'), /^Expire dans \d+:\d\d$/);
        const url = await sender.inputValue('#url');
        const receive = async (link, user) => {
            const peer = await (await pageFor(user))(link);
            await peer.click('#join');
            await peer.click('#accept');
            const pending = peer.waitForEvent('download');
            await peer.click('#save');
            const download = await pending;
            assert.equal(download.suggestedFilename(), 'essai.bin');
            assert.ok(fs.readFileSync(await download.path()).equals(buffer));
            return peer;
        };
        const [relay] = await Promise.all([receive(url, 1), receive(url, 0)]);
        await sender.waitForSelector('#peers .done:nth-child(2)');
        assert.equal(await sender.textContent('#count'), '2 / 4');
        await sender.click('#stop');
        await relay.click('#relay');
        await relay.waitForSelector('#url');
        await receive(await relay.inputValue('#url'), 0);
        console.log('P2P OK: two receivers and a relay, byte-for-byte');
    } finally {
        await browser.close();
        for (const name of fs.readdirSync(dir)) fs.unlinkSync(path.join(dir, name));
        fs.rmdirSync(dir);
    }
})();
