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

async function runTests() {
  const tempStateDir = fs.mkdtempSync(path.join(os.tmpdir(), 'codesync-relay-test-'));
  let relay = createRelayServer({
    port: 0,
    host: '127.0.0.1',
    jwtSecret: SECRET,
    stateDir: tempStateDir,
    persistDebounceMs: 0,
    silent: true,
  });

  try {
    const srv = await relay.start();
    const port = srv.address().port;

    // 1. Health endpoint
    const health = await httpGetJson(`http://127.0.0.1:${port}/health`);
    assert.strictEqual(health.status, 200);
    assert.strictEqual(health.body.status, 'ok');

    // 2. Reject missing, invalid, and expired JWT with 4001
    assert.strictEqual(await expectCloseCode(port, ''), 4001);
    assert.strictEqual(await expectCloseCode(port, 'bad.jwt.token'), 4001);
    const expiredToken = signJwt({
      sub: 'user_9',
      name: 'Expired',
      room_code: 'room-01',
      permission: 'editor',
      exp: Math.floor(Date.now() / 1000) - 60,
    });
    assert.strictEqual(await expectCloseCode(port, expiredToken), 4001);

    // 3. Editor + Viewer collaboration, write restriction, cursor & packet validation
    const now = Math.floor(Date.now() / 1000);
    const ownerToken = signJwt({ sub: 'u1', name: 'Alice', room_code: 'room-a', permission: 'owner', exp: now + 300 });
    const viewerToken = signJwt({ sub: 'u2', name: 'Bob', room_code: 'room-a', permission: 'viewer', exp: now + 300 });

    const aliceConn = await connectClient(port, ownerToken);
    const alicePresence = await aliceConn.nextMessage((m) => m.relay_cmd === 'presence');
    assert.strictEqual(alicePresence.members.length, 1);
    assert.ok(alicePresence.members[0].color);
    assert.ok(alicePresence.members[0].client_id);

    const bobConn = await connectClient(port, viewerToken);
    const bobPresence = await bobConn.nextMessage((m) => m.relay_cmd === 'presence');
    assert.strictEqual(bobPresence.members.length, 2);

    // Init base snapshot from Alice
    aliceConn.ws.send(JSON.stringify({ relay_cmd: 'init_snapshot', text: 'hello' }));
    const aliceCrdt = new CRDTEngine('Alice', 4);
    aliceCrdt.loadBaseSnapshot('hello');

    // Viewer cannot insert or reset snapshot
    bobConn.ws.send(
      JSON.stringify({
        action: 'insert',
        client_id: 'Bob',
        atom: { pos: [8], clock: 1, value: '!' },
      })
    );
    const viewerErr = await bobConn.nextMessage((m) => m.relay_cmd === 'error');
    assert.ok(viewerErr.message.includes('Viewer'));

    bobConn.ws.send(JSON.stringify({ relay_cmd: 'reset_snapshot', text: 'hacked' }));
    const resetErr = await bobConn.nextMessage((m) => m.relay_cmd === 'error');
    assert.ok(resetErr.message.includes('Xem'));

    // Invalid CRDT packet rejected even from owner
    aliceConn.ws.send(JSON.stringify({ action: 'insert', client_id: 'Alice', atom: { pos: 'bad', clock: -1, value: '' } }));
    const badPacketErr = await aliceConn.nextMessage((m) => m.relay_cmd === 'error');
    assert.ok(badPacketErr.message.includes('không hợp lệ'));

    // Valid CRDT insert from Alice -> relayed to Bob & acked to Alice
    const op = aliceCrdt.localInsert('!', 5);
    aliceConn.ws.send(JSON.stringify(op));
    const ack = await aliceConn.nextMessage((m) => m.relay_cmd === 'ack');
    assert.strictEqual(ack.relay_seq, 1);
    const relayed = await bobConn.nextMessage((m) => m.payload && m.payload.action === 'insert');
    assert.strictEqual(relayed.relay_seq, 1);

    // Cursor broadcast + cursor_leave
    aliceConn.ws.send(JSON.stringify({ relay_cmd: 'cursor', index: 3, anchor: 1 }));
    const cursorMsg = await bobConn.nextMessage((m) => m.relay_cmd === 'cursor');
    assert.strictEqual(cursorMsg.name, 'Alice');
    assert.strictEqual(cursorMsg.index, 3);
    assert.strictEqual(cursorMsg.anchor, 1);

    aliceConn.ws.close();
    const leaveMsg = await bobConn.nextMessage((m) => m.relay_cmd === 'cursor_leave');
    assert.strictEqual(leaveMsg.client_id, cursorMsg.client_id);
    bobConn.ws.close();

    // 4. Restart relay and verify disk persistence + late-joiner sync convergence
    await relay.stop();
    relay = createRelayServer({
      port: 0,
      host: '127.0.0.1',
      jwtSecret: SECRET,
      stateDir: tempStateDir,
      persistDebounceMs: 0,
      silent: true,
    });
    const srv2 = await relay.start();
    const port2 = srv2.address().port;

    const charlieToken = signJwt({ sub: 'u3', name: 'Charlie', room_code: 'room-a', permission: 'editor', exp: now + 300 });
    const charlieConn = await connectClient(port2, charlieToken);
    charlieConn.ws.send(JSON.stringify({ relay_cmd: 'sync', from_offset: 0 }));
    const syncBatch = await charlieConn.nextMessage((m) => m.relay_cmd === 'sync_batch');

    assert.strictEqual(syncBatch.initialized, true);
    assert.strictEqual(syncBatch.base_snapshot, 'hello');
    assert.strictEqual(syncBatch.packets.length, 1);

    const charlieCrdt = new CRDTEngine('Charlie', 4);
    charlieCrdt.loadBaseSnapshot(syncBatch.base_snapshot);
    syncBatch.packets.forEach((raw) => charlieCrdt.applyRemoteOp(JSON.parse(raw)));
    assert.strictEqual(charlieCrdt.getText(), 'hello!');
    assert.strictEqual(syncBatch.epoch, 0);

    // 5. Epoch bump on reset_snapshot + stale-epoch offline client sync + disk persistence
    const aliceConn2 = await connectClient(port2, ownerToken);
    await aliceConn2.nextMessage((m) => m.relay_cmd === 'presence');
    aliceConn2.ws.send(JSON.stringify({ relay_cmd: 'reset_snapshot', text: 'v2' }));
    const resetEvt = await charlieConn.nextMessage((m) => m.relay_cmd === 'base_reset');
    assert.strictEqual(resetEvt.epoch, 1);
    assert.strictEqual(resetEvt.base_snapshot, 'v2');

    const aliceCrdt2 = new CRDTEngine('Alice', 4);
    aliceCrdt2.loadBaseSnapshot('v2');
    const opV2 = aliceCrdt2.localInsert('!', 2);
    aliceConn2.ws.send(JSON.stringify(opV2));
    await aliceConn2.nextMessage((m) => m.relay_cmd === 'ack');

    // Simulate stale offline client from epoch 0 with high from_offset=5 reconnecting
    const staleToken = signJwt({ sub: 'u4', name: 'Dave', room_code: 'room-a', permission: 'editor', exp: now + 300 });
    const daveConn = await connectClient(port2, staleToken);
    daveConn.ws.send(JSON.stringify({ relay_cmd: 'sync', from_offset: 5, epoch: 0 }));
    const daveSync = await daveConn.nextMessage((m) => m.relay_cmd === 'sync_batch');
    assert.strictEqual(daveSync.epoch, 1);
    assert.strictEqual(daveSync.base_snapshot, 'v2');
    assert.strictEqual(daveSync.packets.length, 1);

    const daveCrdt = new CRDTEngine('Dave', 4);
    daveCrdt.loadBaseSnapshot(daveSync.base_snapshot);
    daveSync.packets.forEach((raw) => daveCrdt.applyRemoteOp(JSON.parse(raw)));
    assert.strictEqual(daveCrdt.getText(), 'v2!');

    aliceConn2.ws.close();
    charlieConn.ws.close();
    daveConn.ws.close();

    // Verify epoch=1 persisted across restart
    await relay.stop();
    relay = createRelayServer({
      port: 0,
      host: '127.0.0.1',
      jwtSecret: SECRET,
      stateDir: tempStateDir,
      persistDebounceMs: 0,
      silent: true,
    });
    const srv3 = await relay.start();
    const port3 = srv3.address().port;
    const eveConn = await connectClient(port3, staleToken);
    eveConn.ws.send(JSON.stringify({ relay_cmd: 'sync', from_offset: 0 }));
    const eveSync = await eveConn.nextMessage((m) => m.relay_cmd === 'sync_batch');
    assert.strictEqual(eveSync.epoch, 1);
    assert.strictEqual(eveSync.base_snapshot, 'v2');
    assert.strictEqual(eveSync.packets.length, 1);
    eveConn.ws.close();

    // 6. Multi-file channel isolation (switch_file) & tree_updated broadcast
    const fOwner = await connectClient(port3, ownerToken);
    const fPeer = await connectClient(port3, charlieToken);
    const fViewer = await connectClient(port3, viewerToken);

    fOwner.ws.send(JSON.stringify({ relay_cmd: 'switch_file', file_id: 101 }));
    assert.strictEqual((await fOwner.nextMessage((m) => m.relay_cmd === 'file_switched')).file_id, 101);
    fOwner.ws.send(JSON.stringify({ relay_cmd: 'init_snapshot', text: 'file101' }));

    fPeer.ws.send(JSON.stringify({ relay_cmd: 'switch_file', file_id: 202 }));
    assert.strictEqual((await fPeer.nextMessage((m) => m.relay_cmd === 'file_switched')).file_id, 202);
    fPeer.ws.send(JSON.stringify({ relay_cmd: 'init_snapshot', text: 'file202' }));

    const c101 = new CRDTEngine('Alice', 4);
    c101.loadBaseSnapshot('file101');
    const op101 = c101.localInsert('X', 7);
    fOwner.ws.send(JSON.stringify(op101));
    await fOwner.nextMessage((m) => m.relay_cmd === 'ack');

    // Sync on file 202 must NOT contain file 101's packet
    fPeer.ws.send(JSON.stringify({ relay_cmd: 'sync', from_offset: 0 }));
    const sync202 = await fPeer.nextMessage((m) => m.relay_cmd === 'sync_batch');
    assert.strictEqual(sync202.file_id, 202);
    assert.strictEqual(sync202.base_snapshot, 'file202');
    assert.strictEqual(sync202.packets.length, 0);

    // Switch peer to 101 -> receives file101 + op101
    fPeer.ws.send(JSON.stringify({ relay_cmd: 'switch_file', file_id: 101 }));
    assert.strictEqual((await fPeer.nextMessage((m) => m.relay_cmd === 'file_switched')).file_id, 101);
    fPeer.ws.send(JSON.stringify({ relay_cmd: 'sync', from_offset: 0 }));
    const sync101 = await fPeer.nextMessage((m) => m.relay_cmd === 'sync_batch');
    assert.strictEqual(sync101.file_id, 101);
    assert.strictEqual(sync101.base_snapshot, 'file101');
    assert.strictEqual(sync101.packets.length, 1);

    // Viewer rejected on tree_updated; owner broadcasts to room peers
    fViewer.ws.send(JSON.stringify({ relay_cmd: 'tree_updated', action: 'create' }));
    const treeErr = await fViewer.nextMessage((m) => m.relay_cmd === 'error');
    assert.ok(treeErr.message.includes('Viewer'));

    fOwner.ws.send(JSON.stringify({ relay_cmd: 'tree_updated', action: 'create' }));
    const treeEvt = await fPeer.nextMessage((m) => m.relay_cmd === 'tree_updated');
    assert.strictEqual(treeEvt.actor, 'Alice');
    assert.strictEqual(treeEvt.action, 'create');

    fOwner.ws.close();
    fPeer.ws.close();
    fViewer.ws.close();

    console.log('[OK] All WebSocket Relay integration tests passed!');
  } finally {
    await relay.stop();
    fs.rmSync(tempStateDir, { recursive: true, force: true });
  }
}

runTests().catch((err) => {
  console.error('[FAIL] Relay integration tests failed:', err);
  process.exit(1);
});
