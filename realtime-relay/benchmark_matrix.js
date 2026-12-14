'use strict';

const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const { setTimeout: sleep } = require('node:timers/promises');
const { WebSocket, WebSocketServer } = require('ws');
const { createRelayServer } = require('./server');
const { CRDTEngine } = require('../public/assets/js/crdt_lseq');

const [mode, address, third, fourth, fifth] = process.argv.slice(2);
const relayPort = 8876;
const controlPort = 8877;
const hash = (text) => crypto.createHash('sha256').update(text).digest('hex');

function send(ws, data) {
  const packet = JSON.stringify(data);
  ws.send(packet);
  return Buffer.byteLength(packet, 'utf8');
}

function sendEdits(link, ops) {
  return ops.reduce((bytes, op) => bytes + send(link.ws, op), 0);
}

function inbox(ws) {
  const messages = [];
  const waiters = new Set();

  ws.on('error', () => {});
  ws.on('message', (raw) => {
    const msg = JSON.parse(raw.toString('utf8'));
    const waiter = [...waiters].find((item) => item.match(msg));
    if (waiter) waiter.finish(null, msg);
    else messages.push(msg);
  });
  ws.on('close', () => {
    for (const waiter of waiters) waiter.finish(new Error('WebSocket closed'));
  });

  return {
    ws,
    next(match) {
      const index = messages.findIndex(match);
      if (index >= 0) return Promise.resolve(messages.splice(index, 1)[0]);
      if (ws.readyState !== WebSocket.OPEN) {
        return Promise.reject(new Error('WebSocket closed'));
      }
      return new Promise((resolve, reject) => {
        const waiter = {
          match,
          finish(error, msg) {
            clearTimeout(timer);
            waiters.delete(waiter);
            if (error) reject(error);
            else resolve(msg);
          },
        };
        const timer = setTimeout(() => waiter.finish(new Error('Timeout')), 15000);
        waiters.add(waiter);
      });
    },
  };
}

async function connect(url) {
  const ws = new WebSocket(url, { handshakeTimeout: 5000 });
  const link = inbox(ws);
  await new Promise((resolve, reject) => {
    ws.once('open', resolve);
    ws.once('error', reject);
  });
  return link;
}

function connectRelay(host, token) {
  return connect(`ws://${host}:${relayPort}/ws?token=${encodeURIComponent(token)}`);
}

function sign(secret, room, name) {
  const encode = (value) => Buffer.from(JSON.stringify(value)).toString('base64url');
  const header = encode({ alg: 'HS256', typ: 'JWT' });
  const body = encode({
    sub: name,
    name,
    room_code: room,
    permission: 'editor',
    exp: Math.floor(Date.now() / 1000) + 900,
  });
  const input = `${header}.${body}`;
  const signature = crypto.createHmac('sha256', secret).update(input).digest('base64url');
  return `${input}.${signature}`;
}

function edits(doc, size, side) {
  const ops = [];
  for (let i = 0; i < 25; i++) {
    const index = side === 'left' ? i : size - 1 - i;
    const char = side === 'left' ? 'A' : 'B';
    ops.push(doc.localDelete(index), doc.localInsert(char, index));
  }
  return ops;
}

async function sync(link, from = 0, epoch = null) {
  send(link.ws, { relay_cmd: 'sync', from_offset: from, epoch });
  return link.next((msg) => msg.relay_cmd === 'sync_batch');
}

async function receive(link, doc, count) {
  for (let i = 0; i < count; i++) {
    const msg = await link.next((item) => Boolean(item.payload));
    assert.ok(doc.applyRemoteOp(msg.payload));
  }
}

async function worker() {
  const control = await connect(`ws://${address}:${controlPort}/benchmark?key=${third}`);
  let link, doc, token, initial, pending;
  control.ws.once('close', () => link?.ws.terminate());

  while (control.ws.readyState === WebSocket.OPEN) {
    const request = await control.next(() => true).catch(() => null);
    if (!request) break;
    const { id, type, data } = request;
    let bytes = 0;

    try {
      if (type === 'setup') {
        link?.ws.terminate();
        token = data.token;
        link = await connectRelay(address, token);
        initial = await sync(link);
        assert.ok(initial.initialized);
        doc = new CRDTEngine('Bob');
        doc.loadBaseSnapshot(initial.base_snapshot);
      } else if (type === 'online') {
        if (data.delay > 0) await sleep(data.delay);
        await receive(link, doc, 100);
      } else if (type === 'disconnect') {
        await new Promise((resolve) => {
          link.ws.once('close', resolve);
          link.ws.close();
        });
        pending = edits(doc, data.size, 'right');
      } else if (type === 'reconnect') {
        link = await connectRelay(address, token);
        const batch = await sync(link, initial.current_offset, initial.epoch);
        assert.equal(batch.epoch, initial.epoch);
        assert.equal(batch.packets.length, 50);
        if (data.delay > 0) await sleep(data.delay);
        for (const packet of batch.packets) {
          const op = typeof packet === 'string' ? JSON.parse(packet) : packet;
          assert.ok(doc.applyRemoteOp(op));
        }
        bytes = sendEdits(link, pending);
      }
      send(control.ws, { id, hash: hash(doc.getText()), bytes });
    } catch (err) {
      send(control.ws, { id, error: err.message });
    }
  }
}

async function run(rpc, secret, sequence, size, scenario, delay) {
  const room = `benchmark-${sequence}`;
  const alice = await connectRelay(address, sign(secret, room, 'Alice'));

  try {
    const base = '0123456789'.repeat(size / 10);
    const expected = 'A'.repeat(25) + base.slice(25, -25) + 'B'.repeat(25);
    const doc = new CRDTEngine('Alice');
    doc.loadBaseSnapshot(base);
    send(alice.ws, { relay_cmd: 'init_snapshot', text: base });
    assert.ok((await sync(alice)).initialized);
    await rpc('setup', { token: sign(secret, room, 'Bob') });

    let remote, startedAt, bytes;
    if (scenario === 'online') {
      const ops = [...edits(doc, size, 'left'), ...edits(doc, size, 'right')];
      startedAt = performance.now();
      bytes = sendEdits(alice, ops);
      remote = await rpc('online', { delay });
    } else {
      await rpc('disconnect', { size });
      bytes = sendEdits(alice, edits(doc, size, 'left'));
      await alice.next((msg) => msg.relay_cmd === 'ack' && msg.relay_seq === 50);

      startedAt = performance.now();
      [remote] = await Promise.all([
        rpc('reconnect', { delay }),
        receive(alice, doc, 50),
      ]);
    }

    const duration = performance.now() - startedAt;
    assert.equal(doc.getText(), expected);
    if (remote.matches === undefined) {
  assert.equal(remote.hash, hash(expected));
} else {
  assert.equal(remote.matches, true, 'Bob browser document mismatch');
}
    return {
      latency_ms: Number(duration.toFixed(3)),
      sent_payload_bytes: bytes + remote.bytes,
    };
  } finally {
    alice.ws.terminate();
  }
}

function save(environment, scenario, size, delay, runs) {
  const ms = runs.filter((r) => r.passed).map((r) => r.latency_ms).sort((a, b) => a - b);
  const percentile = (q) => ms.length ? ms[Math.ceil(ms.length * q) - 1] : null;
  const name = `matrix-${environment}-${scenario}-${size}-${delay}ms`;
  const report = {
    scenario: name,
    test_case: scenario,
    environment,
    document_chars: size,
    clients: 2,
    operations: 100,
    delay_ms: delay,
    total_runs: runs.length,
    passed_runs: ms.length,
    pass_rate_pct: Number((100 * ms.length / runs.length).toFixed(1)),
    p50_ms: percentile(0.50),
    p95_ms: percentile(0.95),
    runs,
  };
  const dir = path.join(__dirname, '..', 'storage', 'benchmarks');
  fs.mkdirSync(dir, { recursive: true });
  const file = path.join(dir, `${name}.json`);
  fs.writeFileSync(`${file}.tmp`, JSON.stringify(report, null, 2));
  fs.renameSync(`${file}.tmp`, file);
  console.log(name, `${ms.length}/${runs.length} PASS`, 'p50', report.p50_ms, 'p95', report.p95_ms);
}

async function coordinator() {
  const environment = third;
  const repeats = Number(fourth ?? 20);
  const delay = Number(fifth ?? 0);
  assert.ok(['local', 'lan', 'iphone-wifi', 'iphone-cell'].includes(environment));
  assert.ok(Number.isInteger(repeats) && repeats >= 1 && repeats <= 100);
  assert.ok(Number.isInteger(delay) && delay >= 0 && delay <= 1000);

  const secret = crypto.randomBytes(24).toString('hex');
  const key = crypto.randomBytes(12).toString('hex');
  const relay = createRelayServer({
    host: address, port: relayPort, jwtSecret: secret, enablePersistence: false, silent: true,
  });
  const controlServer = new WebSocketServer({
    host: address,
    port: controlPort,
    verifyClient: ({ req }) => req.url === `/benchmark?key=${key}`,
  });
  const fatal = (err) => {
    console.error(err.message);
    process.exit(1);
  };
  relay.server.on('error', fatal);
  controlServer.on('error', fatal);
  const ready = new Promise((resolve) => {
    controlServer.once('connection', (ws) => resolve(inbox(ws)));
  });

  try {
    await relay.start();
    console.log(`Run on Bob: node .\\benchmark_matrix.js worker ${address} ${key}`);
    const control = await ready;
    let id = 0;
    const rpc = async (type, data = {}) => {
      const requestId = ++id;
      const reply = control.next((msg) => msg.id === requestId);
      send(control.ws, { id: requestId, type, data });
      const result = await reply;
      if (result.error) throw new Error(result.error);
      return result;
    };

    let sequence = 0;
    for (const size of [1000, 10000, 50000]) {
      for (const scenario of ['online', 'offline']) {
        const runs = [];
        for (let trial = 1; trial <= repeats; trial++) {
          try {
            const result = await run(rpc, secret, ++sequence, size, scenario, delay);
            runs.push({ run: trial, passed: true, ...result });
          } catch (err) {
            runs.push({ run: trial, passed: false, latency_ms: null, error: err.message });
          }
        }
        save(environment, scenario, size, delay, runs);
      }
    }
  } finally {
    for (const ws of controlServer.clients) ws.terminate();
    controlServer.close();
    await relay.stop();
  }
}

async function main() {
  if (mode === 'host') return coordinator();
  if (mode === 'worker') return worker();
  throw new Error('Use host or worker');
}

main().catch((err) => {
  console.error(err.message);
  process.exitCode = 1;
});