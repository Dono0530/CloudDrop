import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import {readFileSync} from 'node:fs';
import {webcrypto} from 'node:crypto';

const source = readFileSync(new URL('../js/upload.js', import.meta.url), 'utf8');
const context = { performance, crypto: webcrypto, atob, document: {
    querySelector: () => null,
    getElementById: () => ({textContent:'{"adaptive":true}'})
}};
vm.runInNewContext(source.slice(0, source.indexOf('class UploadQueue')) +
    'globalThis.api = {ChunkBudget, unpackChunks, UploadItem};', context);
const {ChunkBudget, unpackChunks} = context.api;

test('resume uses the original file only while authorized, unchanged and unexpired', async () => {
    const file = { name: 'test.txt', size: 12, lastModified: 37 };
    const transfer = { name: file.name, size: file.size, id: 'a'.repeat(64), deadline: Date.now() + 60000 };
    const handle = { queryPermission: async () => 'granted', getFile: async () => file };
    const saved = { handle, modified: 37, expires: transfer.deadline };
    const sandbox = { document: context.document, saved };
    vm.runInNewContext(source.slice(0, source.indexOf('class UploadQueue')) +
        'withHandles = async () => saved; globalThis.restore = restoreSource;', sandbox);
    assert.equal(await sandbox.restore(transfer), file);
    saved.modified++;
    assert.equal(await sandbox.restore(transfer), null);
    saved.modified--;
    handle.queryPermission = async () => 'prompt';
    handle.requestPermission = async () => 'denied';
    assert.equal(await sandbox.restore(transfer), null);
    handle.requestPermission = async () => 'granted';
    assert.equal(await sandbox.restore(transfer), file);
    saved.expires = Date.now() - 1;
    assert.equal(await sandbox.restore(transfer), null);
});

test('parallel notifications, retries and resumed bytes do not inflate speed', () => {
    const item = new context.api.UploadItem({size: 100e6},0,0);
    Object.assign(item, { status: 'uploading', confirmedBytes: 50e6, sentBytes: 0,
        sentByIndex: new Map(), samples: [{time: 0, bytes: 0}] });
    item._recordSent(6, 4e6);
    item.sampleSpeed(250);
    item._recordSent(7, 4e6);
    item.sampleSpeed(250.001);
    assert.equal(item.speed,0);
    item._recordSent(6, 1e6);
    item._recordSent(6, 4e6);
    item._updateProgress();
    item.sampleSpeed(1000);
    assert.equal(item.speed,8e6);
    assert.equal(item.eta,6.25);
    for (let t=1250;t<=7000;t+=250) item.sampleSpeed(t);
    assert.equal(item.speed,0);
    assert.equal(item.eta,0);
    assert.ok(item.samples.length <= 25);
});

test('a single latency spike does not serialize the transfer', async () => {
    const budget = new ChunkBudget(4);
    for (const ms of [100,350,100]) {
        await budget.acquire();
        budget.release(true,ms,1024);
    }
    assert.equal(budget.limit,2);
    await budget.acquire();
    budget.release(false,100,0);
    assert.equal(budget.limit,1);
    budget.reset();
    assert.equal(budget.limit,2);
});

test('413 stops retries, 429 honors Retry-After and retries reuse the digest', async () => {
    let status = 429, hashes = 0;
    context.XMLHttpRequest = class {
        upload = {};
        open() {}
        setRequestHeader() {}
        getResponseHeader() { return '3'; }
        send() { this.status = status; this.onload(); }
    };
    const item = new context.api.UploadItem(new File(['abc'],'x.txt'),0,0);
    item.status = 'uploading';
    item.pendingHashes = new Map();
    item._digest = async () => { hashes++; return 'a'.repeat(64); };
    const busy = await item._sendChunk(0);
    assert.equal(busy.retryMs,3000);
    assert.equal(busy.fatal,false);
    status = 413;
    assert.equal((await item._sendChunk(0)).fatal,true);
    assert.equal(hashes,1);
});

test('cancel during hashing prevents a new request', async () => {
    const item = new context.api.UploadItem(new File(['abc'],'x.txt'),0,0);
    item.status = 'uploading';
    item.pendingHashes = new Map();
    item._digest = async () => { item.status = 'cancelled'; return 'b'.repeat(64); };
    context.XMLHttpRequest = class { constructor() { throw new Error('unexpected request'); } };
    assert.equal((await item._sendChunk(0)).ok,false);
});

test('compact resume preserves holes and rejects duplicate or out-of-range indices', () => {
    const record = Buffer.alloc(36, 0xab);
    record.writeUInt32BE(3);
    const encoded = record.toString('base64');
    const [chunk] = unpackChunks(encoded,4);
    assert.equal(chunk.index,3);
    assert.equal(chunk.sha256,'ab'.repeat(32));
    assert.throws(() => unpackChunks(encoded,3));
    assert.throws(() => unpackChunks(encoded+encoded,4));
    assert.throws(() => unpackChunks('AA==',4));
});

test('shared budget queues fairly and backs off on pressure', async () => {
    const budget = new ChunkBudget(4);
    const order = [];
    await Promise.all([budget.acquire(),budget.acquire()]);
    const third = budget.acquire().then(() => order.push(3));
    const fourth = budget.acquire().then(() => order.push(4));
    budget.release(false,100,0);
    assert.equal(budget.limit,1);
    assert.equal(budget.waiting.length,2);
    budget.release(true,100,100);
    await third;
    assert.deepEqual(order,[3]);
    budget.release(true,100,100);
    await fourth;
    budget.release(true,100,100);
    assert.equal(budget.active,0);
    assert.deepEqual(order,[3,4]);
});
