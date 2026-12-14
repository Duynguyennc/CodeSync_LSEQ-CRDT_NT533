'use strict';

const fs = require('fs');
const os = require('os');
const path = require('path');
const http = require('http');
const crypto = require('crypto');
const assert = require('assert');
const { WebSocket } = require('ws');

const { createRelayServer } = require('./server');
const { CRDTEngine } = require('../public/assets/js/crdt_lseq');

const SECRET = 'test_jwt_secret_codesync_2026';

function b64Url(objOrBuf) {
  const buf = Buffer.isBuffer(objOrBuf) ? objOrBuf : Buffer.from(JSON.stringify(objOrBuf), 'utf8');
  return buf.toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
}

function signJwt(payload, secret = SECRET) {
  const header = b64Url({ alg: 'HS256', typ: 'JWT' });
  const body = b64Url(payload);
  const sig = b64Url(crypto.createHmac('sha256', secret).update(`${header}.${body}`).digest());
  return `${header}.${body}.${sig}`;
}

function httpGetJson(url) {
  return new Promise((resolve, reject) => {
    http
      .get(url, (res) => {
        let data = '';
        res.on('data', (chunk) => (data += chunk));
        res.on('end', () => {
          try {
            resolve({ status: res.statusCode, body: JSON.parse(data) });
          } catch (err) {
            reject(err);
          }
        });
      })
      .on('error', reject);
  });
}

function connectClient(port, token) {
  return new Promise((resolve, reject) => {
    const messages = [];
    const waiters = [];
    const ws = new WebSocket(`ws://127.0.0.1:${port}/ws?token=${encodeURIComponent(token)}`);

    ws.on('message', (raw) => {
      const msg = JSON.parse(raw.toString('utf8'));
      const idx = waiters.findIndex((w) => w.pred(msg));
      if (idx !== -1) {
        const w = waiters.splice(idx, 1)[0];
        clearTimeout(w.timer);
        w.resolve(msg);
      } else {
        messages.push(msg);
      }
    });

    function nextMessage(pred = () => true, timeoutMs = 3000) {
      const existingIdx = messages.findIndex(pred);
      if (existingIdx !== -1) {
        return Promise.resolve(messages.splice(existingIdx, 1)[0]);
      }
      return new Promise((res, rej) => {
        const timer = setTimeout(() => {
          const i = waiters.findIndex((w) => w.resolve === res);
          if (i !== -1) waiters.splice(i, 1);
          rej(new Error('Timed out waiting for WS message'));
        }, timeoutMs);
        waiters.push({ pred, resolve: res, timer });
      });
    }

    ws.on('open', () => resolve({ ws, nextMessage }));
    ws.on('error', reject);
  });
}

function expectCloseCode(port, token) {
  return new Promise((resolve, reject) => {
    const ws = new WebSocket(`ws://127.0.0.1:${port}/ws?token=${encodeURIComponent(token)}`);
    const timer = setTimeout(() => reject(new Error('Expected close event')), 3000);
    ws.on('close', (code) => {
      clearTimeout(timer);
      resolve(code);
    });
    ws.on('error', () => {});
  });
}

async function measureOffline() {
  const stateDir = fs.mkdtempSync(path.join(os.tmpdir(), 'codesync-offline-'));
  const relay = createRelayServer({
    port: 0,
    host: '127.0.0.1',
    jwtSecret: SECRET,
    stateDir,
    persistDebounceMs: 0,
    silent: true,
  });

  try {
    const server = await relay.start();
    const port = server.address().port;
    const token = (name) => signJwt({
      sub: name,
      name,
      room_code: 'benchmark-offline',
      permission: 'editor',
      exp: Math.floor(Date.now() / 1000) + 300,
    });

    const alice = await connectClient(port, token('Alice'));
    let bob = await connectClient(port, token('Bob'));
    const aliceDoc = new CRDTEngine('Alice', 4);
    const bobDoc = new CRDTEngine('Bob', 4);
    aliceDoc.loadBaseSnapshot('hello');
    bobDoc.loadBaseSnapshot('hello');

    alice.ws.send(JSON.stringify({ relay_cmd: 'init_snapshot', text: 'hello' }));
    alice.ws.send(JSON.stringify({ relay_cmd: 'sync', from_offset: 0 }));
    const initial = await alice.nextMessage((m) => m.relay_cmd === 'sync_batch');
    assert.strictEqual(initial.base_snapshot, 'hello');

    await new Promise((resolve) => {
      bob.ws.once('close', resolve);
      bob.ws.close();
    });

    const pending = JSON.stringify(bobDoc.localInsert('?', 0));
    const alicePacket = JSON.stringify(aliceDoc.localInsert('!', 5));
    alice.ws.send(alicePacket);
    await alice.nextMessage((m) => m.relay_cmd === 'ack');

    const startedAt = performance.now();
    bob = await connectClient(port, token('Bob'));
    bob.ws.send(JSON.stringify({
      relay_cmd: 'sync',
      from_offset: initial.current_offset,
      epoch: initial.epoch,
    }));
    const sync = await bob.nextMessage((m) => m.relay_cmd === 'sync_batch');
    for (const packet of sync.packets) {
      bobDoc.applyRemoteOp(typeof packet === 'string' ? JSON.parse(packet) : packet);
    }

    bob.ws.send(pending);
    const received = await alice.nextMessage((m) => m.payload?.action === 'insert');
    aliceDoc.applyRemoteOp(received.payload);
    const elapsedMs = performance.now() - startedAt;

    const passed = aliceDoc.getText() === '?hello!' && bobDoc.getText() === '?hello!';
    const result = {
      scenario: 'offline_reconnect',
      clients: 2,
      operations: 2,
      passed,
      latency_ms: passed ? Number(elapsedMs.toFixed(3)) : null,
      sent_payload_bytes: Buffer.byteLength(alicePacket) + Buffer.byteLength(pending),
      alice_text: aliceDoc.getText(),
      bob_text: bobDoc.getText(),
    };

    const outputDir = path.join(__dirname, '..', 'storage', 'benchmarks');
    fs.mkdirSync(outputDir, { recursive: true });
    fs.writeFileSync(path.join(outputDir, 'offline-first.json'), JSON.stringify(result, null, 2));
    console.log(result);
    if (!passed) process.exitCode = 1;
  } finally {
    await relay.stop();
    fs.rmSync(stateDir, { recursive: true, force: true });
  }
}

measureOffline().catch((err) => {
  console.error('[FAIL]', err.message);
  process.exitCode = 1;
});
