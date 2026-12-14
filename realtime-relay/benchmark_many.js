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

async function manyTrial(secret, count, runNumber) {
  const room = `many-${count}-${runNumber}`;
  const base = '0123456789'.repeat(1000);
  const expected = [...base];
  const clients = [];

  try {
    for (let i = 0; i < count; i++) {
      const name = `Client-${i + 1}`;
      const link = await connectRelay('127.0.0.1', sign(secret, room, name));
      const doc = new CRDTEngine(name);
      clients.push({ link, doc, ops: [] });

      if (i === 0) send(link.ws, { relay_cmd: 'init_snapshot', text: base });
      const snapshot = await sync(link);
      assert.equal(snapshot.base_snapshot, base);
      doc.loadBaseSnapshot(snapshot.base_snapshot);
    }

    for (let i = 0; i < 50; i++) {
      const client = clients[i % count];
      const index = i * 200 + 100;
      const char = String.fromCharCode(65 + i % 26);
      expected[index] = char;
      const deletion = client.doc.localDelete(index);
      assert.ok(deletion);
      client.ops.push(deletion, client.doc.localInsert(char, index));
    }

    const expectedText = expected.join('');
    const startedAt = performance.now();
    const deliveries = Promise.all(clients.map(({ link, doc, ops }) =>
      receive(link, doc, 100 - ops.length)
    ));

    let bytes = 0;
    for (const client of clients) bytes += sendEdits(client.link, client.ops);
    await deliveries;
    for (const { doc } of clients) assert.equal(doc.getText(), expectedText, 'Document mismatch');

    return {
      latency_ms: Number((performance.now() - startedAt).toFixed(3)),
      sent_payload_bytes: bytes,
    };
  } finally {
    for (const { link } of clients) link.ws.terminate();
  }
}

async function main() {
  const repeats = Number(process.argv[2] ?? 1);
  assert.ok(Number.isInteger(repeats) && repeats >= 1 && repeats <= 100, 'Use 1 to 100 runs.');
  const secret = crypto.randomBytes(24).toString('hex');
  const relay = createRelayServer({
    host: '127.0.0.1', port: relayPort, jwtSecret: secret,
    enablePersistence: false, silent: true,
  });
  relay.server.on('error', (err) => {
    console.error(err.message);
    process.exit(1);
  });

  const folder = path.join(__dirname, '..', 'storage', 'benchmarks');
  fs.mkdirSync(folder, { recursive: true });
  await relay.start();

  try {
    for (const count of [2, 5, 10, 20, 50]) {
      const runs = [];
      for (let run = 1; run <= repeats; run++) {
        try {
          runs.push({ run, passed: true, ...(await manyTrial(secret, count, run)) });
        } catch (err) {
          runs.push({ run, passed: false, latency_ms: null, error: err.message });
        }
      }

      const ms = runs.filter((item) => item.passed).map((item) => item.latency_ms).sort((a, b) => a - b);
      const percentile = (q) => ms.length ? ms[Math.ceil(ms.length * q) - 1] : null;
      const name = `many-local-${count}`;
      const report = {
        scenario: name,
        clients: count,
        document_chars: 10000,
        operations: 100,
        total_runs: runs.length,
        passed_runs: ms.length,
        pass_rate_pct: Number((100 * ms.length / runs.length).toFixed(1)),
        p50_ms: percentile(0.50),
        p95_ms: percentile(0.95),
        runs,
      };

      const file = path.join(folder, `${name}.json`);
      fs.writeFileSync(`${file}.tmp`, JSON.stringify(report, null, 2));
      fs.renameSync(`${file}.tmp`, file);
      console.log(`${count} clients: ${ms.length}/${runs.length} PASS | p50 ${report.p50_ms} ms | p95 ${report.p95_ms} ms`);
    }
  } finally {
    await relay.stop();
  }
}

main().catch((err) => {
  console.error(err.message);
  process.exitCode = 1;
});
