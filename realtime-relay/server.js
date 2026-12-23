/**
 * CodeSync Dumb WebSocket Relay Server (Node.js + ws)
 * - Xac thuc JWT (HS256) do PHP MVC cap phat (Stateless, khong can truy van MySQL).
 * - Trung chuyen goi tin CRDT (insert/delete) co lap theo tung room_code, kiem tra schema hop le.
 * - Kiem tra quyen ghi (owner/editor duoc phep sua; viewer chi duoc xem).
 * - Ho tro con tro tu xa (cursor / cursor_leave) va mau sac cho tung thanh vien.
 * - Luu tru tam thoi trang thai phong ra dia (storage/relay_state) & thu hoi RAM khi phong nhan roi.
 * - Cung cap GET /health de Admin Dashboard kiem tra trang thai he thong.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const http = require('http');
const crypto = require('crypto');
const { URL } = require('url');
const { WebSocketServer, WebSocket } = require('ws');

const CURSOR_PALETTE = [
  '#38bdf8',
  '#34d399',
  '#fbbf24',
  '#f472b6',
  '#a78bfa',
  '#fb7185',
  '#2dd4bf',
  '#fb923c',
];

function base64UrlToBuffer(str) {
  let b64 = str.replace(/-/g, '+').replace(/_/g, '/');
  const pad = b64.length % 4;
  if (pad) b64 += '='.repeat(4 - pad);
  return Buffer.from(b64, 'base64');
}

function verifyJwt(token, jwtSecret) {
  if (!token || typeof token !== 'string') return null;
  const parts = token.split('.');
  if (parts.length !== 3) return null;

  const [headerB64, payloadB64, sigB64] = parts;
  let header;
  let payload;
  try {
    header = JSON.parse(base64UrlToBuffer(headerB64).toString('utf8'));
    payload = JSON.parse(base64UrlToBuffer(payloadB64).toString('utf8'));
  } catch (_) {
    return null;
  }

  if (!header || header.alg !== 'HS256') return null;

  const expectedSig = crypto
    .createHmac('sha256', jwtSecret)
    .update(`${headerB64}.${payloadB64}`)
    .digest();
  const actualSig = base64UrlToBuffer(sigB64);

  if (expectedSig.length !== actualSig.length) return null;
  if (!crypto.timingSafeEqual(expectedSig, actualSig)) return null;

  const nowSec = Math.floor(Date.now() / 1000);
  if (payload.exp && nowSec >= Number(payload.exp)) {
    return null;
  }
  if (!payload.room_code) return null;

  return payload;
}

function pickMemberColor(seedStr) {
  let hash = 0;
  const s = String(seedStr || 'anon');
  for (let i = 0; i < s.length; i++) {
    hash = (hash * 31 + s.charCodeAt(i)) >>> 0;
  }
  return CURSOR_PALETTE[hash % CURSOR_PALETTE.length];
}

function isValidPosArray(pos) {
  return (
    Array.isArray(pos) &&
    pos.length > 0 &&
    pos.length <= 64 &&
    pos.every((n) => Number.isInteger(n) && n >= 0)
  );
}

function isValidCrdtPacket(parsed) {
  if (!parsed || typeof parsed !== 'object') return false;
  if (typeof parsed.client_id !== 'string' || parsed.client_id.length === 0 || parsed.client_id.length > 128) {
    return false;
  }

  if (parsed.action === 'insert') {
    const atom = parsed.atom;
    if (!atom || typeof atom !== 'object') return false;
    if (!isValidPosArray(atom.pos)) return false;
    if (!Number.isInteger(atom.clock) || atom.clock < 0) return false;
    if (typeof atom.value !== 'string' || atom.value.length < 1 || atom.value.length > 4) return false;
    return true;
  }

  if (parsed.action === 'delete') {
    const target = parsed.target;
    if (!target || typeof target !== 'object') return false;
    if (!isValidPosArray(target.pos)) return false;
    if (typeof target.origin_client !== 'string' || target.origin_client.length === 0) return false;
    if (!Number.isInteger(target.clock) || target.clock < 0) return false;
    return true;
  }

  return false;
}

function sanitizeRoomKey(roomCode) {
  return String(roomCode || '').toLowerCase().replace(/[^a-z0-9_-]/g, '_');
}

function createRelayServer(options = {}) {
  const port = options.port !== undefined ? Number(options.port) : Number(process.env.RELAY_PORT || 8765);
  const host = options.host || process.env.RELAY_HOST || '0.0.0.0';
  const jwtSecret =
    options.jwtSecret ||
    process.env.JWT_SECRET ||
    'codesync_is207_super_secret_key_change_in_prod_2026';
  const enablePersistence = options.enablePersistence !== undefined ? Boolean(options.enablePersistence) : true;
  const stateDir =
    options.stateDir ||
    process.env.RELAY_STATE_DIR ||
    path.join(__dirname, '..', 'storage', 'relay_state');
  const idleTtlMs =
    options.idleTtlMs !== undefined
      ? Number(options.idleTtlMs)
      : Number(process.env.ROOM_IDLE_TTL_MS || 30 * 60 * 1000);
  const persistDebounceMs =
    options.persistDebounceMs !== undefined ? Number(options.persistDebounceMs) : 500;
  const silent = Boolean(options.silent);

  if (enablePersistence && !fs.existsSync(stateDir)) {
    fs.mkdirSync(stateDir, { recursive: true });
  }

  const startedAt = Date.now();
  const rooms = new Map(); // docKey -> { clients, epoch, baseSnapshot, initialized, packetHistory, lastActivityAt, persistTimer }
  const roomMemberships = new Map(); // roomCode -> Set<ws>

  function getOrCreateMembership(roomCode) {
    const key = String(roomCode).toLowerCase();
    if (!roomMemberships.has(key)) {
      roomMemberships.set(key, new Set());
    }
    return roomMemberships.get(key);
  }

  function makeDocKey(roomCode, fileId) {
    const base = String(roomCode).toLowerCase();
    if (Number.isInteger(fileId) && fileId > 0) {
      return `${base}__f${fileId}`;
    }
    return base;
  }

  function getRoomFilePath(roomCode) {
    return path.join(stateDir, `${sanitizeRoomKey(roomCode)}.json`);
  }

  function writeRoomToDisk(roomCode, room) {
    if (!enablePersistence || !room) return;
    if (room.persistTimer) {
      clearTimeout(room.persistTimer);
      room.persistTimer = null;
    }
    try {
      if (!fs.existsSync(stateDir)) {
        fs.mkdirSync(stateDir, { recursive: true });
      }
      const filePath = getRoomFilePath(roomCode);
      const tmpPath = `${filePath}.${process.pid}.${Date.now()}.tmp`;
      const payload = JSON.stringify({
        roomCode,
        epoch: room.epoch || 0,
        initialized: room.initialized,
        baseSnapshot: room.baseSnapshot,
        packetHistory: room.packetHistory,
        updatedAt: Date.now(),
      });
      fs.writeFileSync(tmpPath, payload, 'utf8');
      fs.renameSync(tmpPath, filePath);
    } catch (err) {
      if (!silent) {
        console.error(`[RELAY:${roomCode}] Failed to persist state:`, err.message);
      }
    }
  }

  function schedulePersist(roomCode, room) {
    if (!enablePersistence || !room) return;
    if (persistDebounceMs <= 0) {
      writeRoomToDisk(roomCode, room);
      return;
    }
    if (room.persistTimer) return;
    room.persistTimer = setTimeout(() => {
      room.persistTimer = null;
      writeRoomToDisk(roomCode, room);
    }, persistDebounceMs);
    if (typeof room.persistTimer.unref === 'function') {
      room.persistTimer.unref();
    }
  }

  function flushPersistence() {
    for (const [roomCode, room] of rooms.entries()) {
      if (room.initialized || room.packetHistory.length > 0) {
        writeRoomToDisk(roomCode, room);
      }
    }
  }

  function loadRoomFromDisk(roomCode) {
    if (!enablePersistence) return null;
    const filePath = getRoomFilePath(roomCode);
    if (!fs.existsSync(filePath)) return null;
    try {
      const raw = fs.readFileSync(filePath, 'utf8');
      const data = JSON.parse(raw);
      return {
        epoch: Number(data.epoch || 0),
        initialized: Boolean(data.initialized),
        baseSnapshot: String(data.baseSnapshot || ''),
        packetHistory: Array.isArray(data.packetHistory) ? data.packetHistory : [],
      };
    } catch (_) {
      return null;
    }
  }

  function getOrCreateRoom(roomCode) {
    const key = String(roomCode).toLowerCase();
    if (!rooms.has(key)) {
      const saved = loadRoomFromDisk(key);
      rooms.set(key, {
        clients: new Set(),
        epoch: saved ? saved.epoch : 0,
        baseSnapshot: saved ? saved.baseSnapshot : '',
        initialized: saved ? saved.initialized : false,
        packetHistory: saved ? saved.packetHistory : [],
        lastActivityAt: Date.now(),
        persistTimer: null,
      });
    }
    return rooms.get(key);
  }

  function buildMembersList(memberSet) {
    const seen = new Map();
    for (const client of memberSet) {
      if (client.readyState === WebSocket.OPEN && client.meta) {
        seen.set(client.meta.sub + ':' + client.meta.name, {
          client_id: client.meta.clientId,
          name: client.meta.name,
          permission: client.meta.permission,
          color: client.meta.color,
          file_id: client.meta.fileId || null,
        });
      }
    }
    return Array.from(seen.values());
  }

  function broadcastToSet(clientSet, msgObj, excludeWs = null) {
    if (!clientSet) return;
    const raw = typeof msgObj === 'string' ? msgObj : JSON.stringify(msgObj);
    for (const peer of clientSet) {
      if (peer !== excludeWs && peer.readyState === WebSocket.OPEN) {
        peer.send(raw);
      }
    }
  }

  function broadcastToRoom(room, msgObj, excludeWs = null) {
    broadcastToSet(room && room.clients, msgObj, excludeWs);
  }

  function broadcastPresence(roomCode) {
    const memberSet = roomMemberships.get(roomCode);
    if (!memberSet) return;
    broadcastToSet(memberSet, {
      relay_cmd: 'presence',
      room_code: roomCode,
      members: buildMembersList(memberSet),
    });
  }

  const server = http.createServer((req, res) => {
    res.setHeader('Access-Control-Allow-Origin', '*');
    res.setHeader('Access-Control-Allow-Methods', 'GET, OPTIONS');

    if (req.method === 'OPTIONS') {
      res.writeHead(204);
      res.end();
      return;
    }

    const parsedUrl = new URL(req.url || '/', `http://${req.headers.host || 'localhost'}`);
    if (parsedUrl.pathname === '/health') {
      let totalConnections = 0;
      for (const memberSet of roomMemberships.values()) {
        totalConnections += memberSet.size;
      }
      res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
      res.end(
        JSON.stringify({
          status: 'ok',
          service: 'CodeSync Dumb WebSocket Relay',
          uptime_sec: Math.floor((Date.now() - startedAt) / 1000),
          active_rooms: roomMemberships.size,
          active_channels: rooms.size,
          total_connections: totalConnections,
        })
      );
      return;
    }

    res.writeHead(200, { 'Content-Type': 'text/plain; charset=utf-8' });
    res.end('CodeSync WebSocket Relay is running. Connect via /ws?token=<JWT>\n');
  });

  const wss = new WebSocketServer({ noServer: true });

  server.on('upgrade', (request, socket, head) => {
    const parsedUrl = new URL(request.url || '/', `http://${request.headers.host || 'localhost'}`);
    if (parsedUrl.pathname !== '/ws') {
      socket.destroy();
      return;
    }

    wss.handleUpgrade(request, socket, head, (ws) => {
      const token = parsedUrl.searchParams.get('token') || '';
      const claims = verifyJwt(token, jwtSecret);
      if (!claims) {
        ws.close(4001, 'Invalid or expired JWT token');
        return;
      }

      const roomCode = String(claims.room_code).toLowerCase();
      const sub = String(claims.sub || claims.name || 'anon');
      const name = String(claims.name || 'Anonymous');
      const clientId = `${sub}:${crypto.randomBytes(3).toString('hex')}`;
      ws.meta = {
        clientId,
        sub,
        name,
        permission: String(claims.permission || 'viewer'),
        color: pickMemberColor(sub + ':' + name),
        roomCode,
      };

      wss.emit('connection', ws, request);
    });
  });

  wss.on('connection', (ws) => {
    const { roomCode, name, permission, clientId, color, sub } = ws.meta;
    ws.meta.fileId = null;
    const memberSet = getOrCreateMembership(roomCode);
    memberSet.add(ws);

    let currentDocKey = makeDocKey(roomCode, null);
    let room = getOrCreateRoom(currentDocKey);
    room.clients.add(ws);
    room.lastActivityAt = Date.now();

    if (!silent) {
      console.log(`[RELAY:${roomCode}] + '${name}' (${permission}) joined. Peers=${memberSet.size}`);
    }
    broadcastPresence(roomCode);

    ws.on('message', (data) => {
      const rawText = data.toString('utf8');
      let parsed;
      try {
        parsed = JSON.parse(rawText);
      } catch (_) {
        return;
      }

      room.lastActivityAt = Date.now();

      // 0a. Switch active file channel inside the same room without reconnecting WS
      if (parsed.relay_cmd === 'switch_file') {
        const nextFileId = Number(parsed.file_id || 0);
        const normalizedFileId = Number.isInteger(nextFileId) && nextFileId > 0 ? nextFileId : null;
        const nextDocKey = makeDocKey(roomCode, normalizedFileId);

        if (nextDocKey !== currentDocKey) {
          room.clients.delete(ws);
          broadcastToRoom(room, {
            relay_cmd: 'cursor_leave',
            room_code: roomCode,
            client_id: clientId,
          });
          if (room.clients.size === 0 && room.packetHistory.length === 0) {
            if (room.persistTimer) {
              clearTimeout(room.persistTimer);
              room.persistTimer = null;
            }
            rooms.delete(currentDocKey);
          }

          currentDocKey = nextDocKey;
          room = getOrCreateRoom(currentDocKey);
          room.clients.add(ws);
          room.lastActivityAt = Date.now();
          ws.meta.fileId = normalizedFileId;
          broadcastPresence(roomCode);
        }

        ws.send(
          JSON.stringify({
            relay_cmd: 'file_switched',
            room_code: roomCode,
            file_id: normalizedFileId,
          })
        );
        return;
      }

      // 0b. File tree changed notification (create/rename/delete/import folder)
      if (parsed.relay_cmd === 'tree_updated') {
        if (permission === 'viewer') {
          ws.send(
            JSON.stringify({
              relay_cmd: 'error',
              message: 'Quyền Viewer không được phép thay đổi cây thư mục.',
            })
          );
          return;
        }
        broadcastToSet(
          memberSet,
          {
            relay_cmd: 'tree_updated',
            room_code: roomCode,
            actor: name,
            action: String(parsed.action || 'refresh'),
          },
          ws
        );
        return;
      }

      // 1. Sync request from client (new joiner or reconnect after offline)
      if (parsed.relay_cmd === 'sync') {
        const clientEpoch =
          parsed.epoch !== undefined && parsed.epoch !== null ? Number(parsed.epoch) : null;
        const roomEpoch = room.epoch || 0;
        const effectiveOffset =
          clientEpoch !== null && clientEpoch !== roomEpoch
            ? 0
            : Math.max(0, Number(parsed.from_offset || 0));
        const missed = room.packetHistory.slice(effectiveOffset);
        ws.send(
          JSON.stringify({
            relay_cmd: 'sync_batch',
            room_code: roomCode,
            file_id: ws.meta.fileId,
            epoch: roomEpoch,
            initialized: room.initialized,
            base_snapshot: room.baseSnapshot,
            current_offset: room.packetHistory.length,
            packets: missed,
          })
        );
        return;
      }

      // 2. Initialize base snapshot if room is brand new in relay RAM
      if (parsed.relay_cmd === 'init_snapshot') {
        if (permission === 'viewer') return;
        if (!room.initialized && room.packetHistory.length === 0) {
          room.baseSnapshot = String(parsed.text || '');
          room.initialized = true;
          schedulePersist(currentDocKey, room);
        }
        return;
      }

      // 3. Reset room snapshot (when owner/editor restores a previous Snapshot from MySQL)
      if (parsed.relay_cmd === 'reset_snapshot') {
        if (permission === 'viewer') {
          ws.send(
            JSON.stringify({
              relay_cmd: 'error',
              message: 'Bạn chỉ có quyền Xem, không thể khôi phục Snapshot.',
            })
          );
          return;
        }
        room.epoch = (room.epoch || 0) + 1;
        room.baseSnapshot = String(parsed.text || '');
        room.packetHistory = [];
        room.initialized = true;
        schedulePersist(currentDocKey, room);

        broadcastToRoom(room, {
          relay_cmd: 'base_reset',
          room_code: roomCode,
          file_id: ws.meta.fileId,
          epoch: room.epoch,
          base_snapshot: room.baseSnapshot,
          current_offset: 0,
          actor: name,
        });
        return;
      }

      // 4. Remote cursor broadcast (ephemeral, not persisted)
      if (parsed.relay_cmd === 'cursor') {
        if (!Number.isInteger(parsed.index) || parsed.index < 0) return;
        const anchor = Number.isInteger(parsed.anchor) && parsed.anchor >= 0 ? parsed.anchor : parsed.index;
        broadcastToRoom(
          room,
          {
            relay_cmd: 'cursor',
            room_code: roomCode,
            file_id: ws.meta.fileId,
            client_id: clientId,
            sub,
            name,
            permission,
            color,
            index: parsed.index,
            anchor,
          },
          ws
        );
        return;
      }

      // 5. CRDT operation (insert / delete)
      if (parsed.action === 'insert' || parsed.action === 'delete') {
        if (permission === 'viewer') {
          ws.send(
            JSON.stringify({
              relay_cmd: 'error',
              message: 'Quyền Viewer không được phép chỉnh sửa nội dung.',
            })
          );
          return;
        }

        if (!isValidCrdtPacket(parsed)) {
          ws.send(
            JSON.stringify({
              relay_cmd: 'error',
              message: 'Gói tin CRDT không hợp lệ.',
            })
          );
          return;
        }

        if (!room.initialized) {
          room.initialized = true;
        }

        const seqId = room.packetHistory.length + 1;
        room.packetHistory.push(rawText);
        schedulePersist(currentDocKey, room);

        broadcastToRoom(
          room,
          {
            relay_seq: seqId,
            room_code: roomCode,
            file_id: ws.meta.fileId,
            payload: parsed,
          },
          ws
        );

        ws.send(
          JSON.stringify({
            relay_cmd: 'ack',
            relay_seq: seqId,
          })
        );
      }
    });

    ws.on('close', () => {
      memberSet.delete(ws);
      room.clients.delete(ws);
      room.lastActivityAt = Date.now();
      if (!silent) {
        console.log(`[RELAY:${roomCode}] - '${name}' left. Peers=${memberSet.size}`);
      }
      broadcastToRoom(room, {
        relay_cmd: 'cursor_leave',
        room_code: roomCode,
        client_id: clientId,
      });

      if (room.clients.size === 0 && room.packetHistory.length === 0) {
        if (room.persistTimer) {
          clearTimeout(room.persistTimer);
          room.persistTimer = null;
        }
        rooms.delete(currentDocKey);
      }

      if (memberSet.size === 0) {
        roomMemberships.delete(roomCode);
      } else {
        broadcastPresence(roomCode);
      }
    });
  });

  const sweepIntervalMs = Math.max(1000, Math.min(idleTtlMs, 60 * 1000));
  const sweepTimer = setInterval(() => {
    const now = Date.now();
    for (const [roomCode, room] of rooms.entries()) {
      if (room.clients.size === 0 && now - room.lastActivityAt > idleTtlMs) {
        if (room.initialized || room.packetHistory.length > 0) {
          writeRoomToDisk(roomCode, room);
        }
        if (room.persistTimer) {
          clearTimeout(room.persistTimer);
          room.persistTimer = null;
        }
        rooms.delete(roomCode);
      }
    }
  }, sweepIntervalMs);
  if (typeof sweepTimer.unref === 'function') {
    sweepTimer.unref();
  }

  function start() {
    return new Promise((resolve) => {
      server.listen(port, host, () => {
        if (!silent) {
          const addr = server.address();
          const activePort = addr && typeof addr === 'object' ? addr.port : port;
          console.log('==============================================================');
          console.log(`  CODESYNC DUMB WEBSOCKET RELAY LISTENING ON ws://${host}:${activePort}/ws`);
          console.log(`  Health check endpoint: http://${host}:${activePort}/health`);
          console.log('==============================================================');
        }
        resolve(server);
      });
    });
  }

  function stop() {
    clearInterval(sweepTimer);
    flushPersistence();
    return new Promise((resolve) => {
      for (const client of wss.clients) {
        try {
          client.terminate();
        } catch (_) {}
      }
      wss.close(() => {
        server.close(() => resolve());
      });
    });
  }

  return { server, wss, rooms, start, stop, flushPersistence };
}

if (require.main === module) {
  const relay = createRelayServer();
  relay.start();

  const shutdown = async () => {
    await relay.stop();
    process.exit(0);
  };
  process.on('SIGINT', shutdown);
  process.on('SIGTERM', shutdown);
}

module.exports = {
  createRelayServer,
  verifyJwt,
  isValidCrdtPacket,
};
