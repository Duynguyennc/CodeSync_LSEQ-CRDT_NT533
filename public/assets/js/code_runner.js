/**
 * CodeSync Multi-Language Code Runner (6 languages — Hybrid Server + Browser)
 * - HTML/CSS   : Sandbox iframe Live Preview (auto Bootstrap 5 wrapper, relative assets, console/error bridge)
 * - JavaScript : Node.js v24 Local Sandbox (server, multi-file) -> fallback Blob Web Worker (6s timeout)
 * - SQL        : SQLite WebAssembly (sql.js) with 8-table CodeSync schema + MySQL compatibility helpers
 * - Python     : Python 3 Local Sandbox (server, multi-file, UTF-8) -> fallback Pyodide WASM
 * - PHP        : XAMPP PHP 8.2 Local Sandbox (ob_start preload, 7s timeout, 256 KB cap)
 * - C++        : 3-tier failover: Local g++ (C++20) -> Godbolt GCC 14.2 (C++23) -> Wandbox IPv4
 */
(function (root) {
  'use strict';

  const SQLJS_VERSION = '1.12.0';
  const SQLJS_CDN = `https://cdn.jsdelivr.net/npm/sql.js@${SQLJS_VERSION}/dist`;
  const PYODIDE_CDN = 'https://cdn.jsdelivr.net/pyodide/v0.26.4/full';

  let sqlJsPromise = null;
  let pyodidePromise = null;

  function loadScriptOnce(src) {
    return new Promise((resolve, reject) => {
      const existing = document.querySelector(`script[src="${src}"]`);
      if (existing) {
        if (existing.dataset.loaded === '1') return resolve();
        existing.addEventListener('load', () => resolve());
        existing.addEventListener('error', () => reject(new Error(`Không tải được thư viện: ${src}`)));
        return;
      }
      const s = document.createElement('script');
      s.src = src;
      s.async = true;
      s.onload = () => {
        s.dataset.loaded = '1';
        resolve();
      };
      s.onerror = () => reject(new Error(`Không tải được thư viện: ${src}`));
      document.head.appendChild(s);
    });
  }

  function detectRunnerKind(slug, filename) {
    const ext = (filename || '').split('.').pop().toLowerCase();
    if (ext === 'py') return 'python';
    if (ext === 'js' || ext === 'mjs' || ext === 'cjs') return 'javascript';
    if (ext === 'php' || ext === 'phtml') return 'php';
    if (['cpp', 'cc', 'cxx', 'c', 'h', 'hpp'].includes(ext)) return 'cpp';
    if (ext === 'sql') return 'sql';
    if (['html', 'htm', 'css'].includes(ext)) return 'html';

    const s = String(slug || '').toLowerCase();
    if (s === 'python') return 'python';
    if (s === 'javascript') return 'javascript';
    if (s === 'php') return 'php';
    if (s === 'cpp') return 'cpp';
    if (s === 'sql') return 'sql';
    if (s === 'html' || s === 'html/css') return 'html';
    return 'unknown';
  }

  function normalizePath(p) {
    return String(p || '').replace(/\\/g, '/').replace(/^\/+/, '');
  }

  function resolveRelativePath(baseFile, targetHref) {
    const baseParts = normalizePath(baseFile).split('/');
    baseParts.pop(); // directory of entry file
    const rawParts = normalizePath(targetHref.split('?')[0].split('#')[0]).split('/');
    const out = baseParts.filter(Boolean);
    for (const part of rawParts) {
      if (!part || part === '.') continue;
      if (part === '..') {
        out.pop();
      } else {
        out.push(part);
      }
    }
    return out.join('/');
  }

  // 1. HTML/CSS Live Preview (auto Bootstrap 5 wrapper for fragments, relative paths, console/error bridge)
  function runHtmlPreview({ code, entryPath, roomFiles }) {
    const start = performance.now();
    const isCss = /\.css$/i.test(entryPath || '');
    const rawCode = String(code || '');

    let html;
    if (isCss) {
      html = `<!DOCTYPE html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>${rawCode}</style></head><body style="padding:16px;"><div class="card"><h3>CodeSync CSS Preview</h3><p>Đang xem trước CSS: ${entryPath}</p></div></body></html>`;
    } else if (/<html\b|<!doctype\b/i.test(rawCode)) {
      html = rawCode;
    } else {
      html = `<!DOCTYPE html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" /><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" /></head><body class="p-3">${rawCode}</body></html>`;
    }

    if (Array.isArray(roomFiles) && roomFiles.length > 0 && !isCss) {
      const byPath = new Map();
      const byName = new Map();
      roomFiles.forEach((f) => {
        const p = normalizePath(f.path || f.name);
        byPath.set(p.toLowerCase(), f.content || '');
        byName.set(String(f.name || '').toLowerCase(), f.content || '');
      });

      const resolveAsset = (href) => {
        const relResolved = resolveRelativePath(entryPath || 'index.html', href);
        if (byPath.has(relResolved.toLowerCase())) return byPath.get(relResolved.toLowerCase());
        const clean = normalizePath(href.split('?')[0].split('#')[0]).replace(/^\.\//, '');
        if (byPath.has(clean.toLowerCase())) return byPath.get(clean.toLowerCase());
        const base = clean.split('/').pop().toLowerCase();
        if (byName.has(base)) return byName.get(base);
        return null;
      };

      html = html.replace(/<link[^>]+href=["']([^"']+\.css(?:\?[^"']*)?)["'][^>]*>/gi, (match, href) => {
        if (/^(?:https?:)?\/\//i.test(href)) return match;
        const css = resolveAsset(href);
        return css !== null ? `<style>/* ${href} */\n${css}\n</style>` : match;
      });
      html = html.replace(/<script[^>]+src=["']([^"']+\.js(?:\?[^"']*)?)["'][^>]*>\s*<\/script>/gi, (match, src) => {
        if (/^(?:https?:)?\/\//i.test(src)) return match;
        const js = resolveAsset(src);
        return js !== null ? `<script>/* ${src} */\n${js}\n<\/script>` : match;
      });
    }

    // Console & runtime error bridge back to parent IDE Console
    const consoleBridge = `<script>(function(){var send=function(level,args){try{var txt=Array.prototype.map.call(args,function(a){if(typeof a==='string')return a;try{return JSON.stringify(a);}catch(_){return String(a);}}).join(' ');parent.postMessage({type:'codesync_preview_log',level:level,text:txt},'*');}catch(_){}};['log','info','warn','error'].forEach(function(fn){var orig=console[fn];console[fn]=function(){send(fn,arguments);if(orig)orig.apply(console,arguments);};});window.addEventListener('error',function(e){send('error',[e.message+(e.lineno?' (line '+e.lineno+')':'')]);});window.addEventListener('unhandledrejection',function(e){send('error',['Unhandled Promise Rejection: '+String(e.reason)]);});})();<\/script>`;
    if (/<\/head>/i.test(html)) {
      html = html.replace(/<\/head>/i, `${consoleBridge}</head>`);
    } else if (/<body[^>]*>/i.test(html)) {
      html = html.replace(/<body[^>]*>/i, (m) => `${m}${consoleBridge}`);
    } else {
      html = consoleBridge + html;
    }

    return {
      ok: true,
      mode: 'html',
      engine: 'HTML/CSS Sandbox Preview (Bootstrap 5)',
      html,
      stdout: '',
      stderr: '',
      exit_code: 0,
      time_ms: Math.round(performance.now() - start),
    };
  }

  // 2. JavaScript Web Worker Sandbox (fallback when Node.js server is unavailable — 6s timeout)
  function runJavaScriptWorker({ code, stdin }) {
    return new Promise((resolve) => {
      const start = performance.now();
      const workerCode = `
        'use strict';
        const logs = [];
        const errs = [];
        const fmt = (args) => args.map((a) => {
          if (typeof a === 'string') return a;
          try { return JSON.stringify(a, null, 2); } catch (_) { return String(a); }
        }).join(' ');
        const console = {
          log: (...a) => logs.push(fmt(a)),
          info: (...a) => logs.push(fmt(a)),
          table: (data) => logs.push(typeof data === 'object' ? JSON.stringify(data, null, 2) : String(data)),
          warn: (...a) => errs.push('[WARN] ' + fmt(a)),
          error: (...a) => errs.push('[ERROR] ' + fmt(a)),
        };
        const __stdinLines = ${JSON.stringify(String(stdin || '').split(/\r?\n/))};
        let __stdinIdx = 0;
        const prompt = () => (__stdinIdx < __stdinLines.length ? __stdinLines[__stdinIdx++] : '');
        const readline = prompt;
        self.onmessage = async (ev) => {
          try {
            const AsyncFn = Object.getPrototypeOf(async function(){}).constructor;
            const fn = new AsyncFn('console', 'prompt', 'readline', ev.data.code);
            const ret = await fn(console, prompt, readline);
            if (ret !== undefined) logs.push(String(ret));
            self.postMessage({ ok: true, stdout: logs.join('\\n'), stderr: errs.join('\\n'), exit_code: 0 });
          } catch (err) {
            errs.push(err && err.stack ? err.stack : String(err));
            self.postMessage({ ok: true, stdout: logs.join('\\n'), stderr: errs.join('\\n'), exit_code: 1 });
          }
        };
      `;

      const blob = new Blob([workerCode], { type: 'application/javascript' });
      const workerUrl = URL.createObjectURL(blob);
      const worker = new Worker(workerUrl);

      let finished = false;
      const timer = setTimeout(() => {
        if (finished) return;
        finished = true;
        worker.terminate();
        URL.revokeObjectURL(workerUrl);
        resolve({
          ok: true,
          mode: 'text',
          engine: 'JS Web Worker Sandbox',
          stdout: '',
          stderr: '⏱ Quá thời gian thực thi (giới hạn 6s — nghi ngờ vòng lặp vô hạn).',
          exit_code: 124,
          time_ms: Math.round(performance.now() - start),
        });
      }, 6000);

      worker.onmessage = (ev) => {
        if (finished) return;
        finished = true;
        clearTimeout(timer);
        worker.terminate();
        URL.revokeObjectURL(workerUrl);
        resolve({
          ...ev.data,
          mode: 'text',
          engine: 'JS Web Worker Sandbox',
          time_ms: Math.round(performance.now() - start),
        });
      };

      worker.onerror = (err) => {
        if (finished) return;
        finished = true;
        clearTimeout(timer);
        worker.terminate();
        URL.revokeObjectURL(workerUrl);
        resolve({
          ok: true,
          mode: 'text',
          engine: 'JS Web Worker Sandbox',
          stdout: '',
          stderr: err.message || 'Lỗi cú pháp JavaScript.',
          exit_code: 1,
          time_ms: Math.round(performance.now() - start),
        });
      };

      worker.postMessage({ code: String(code || '') });
    });
  }

  // 3. SQLite WASM (sql.js) with full 8-table CodeSync schema + MySQL compatibility helpers
  async function ensureSqlJs() {
    if (sqlJsPromise) return sqlJsPromise;
    sqlJsPromise = (async () => {
      await loadScriptOnce(`${SQLJS_CDN}/sql-wasm.js`);
      if (!root.initSqlJs) throw new Error('Không khởi tạo được sql.js');
      return root.initSqlJs({ locateFile: (file) => `${SQLJS_CDN}/${file}` });
    })();
    return sqlJsPromise;
  }

  const SQL_SEED = `
    CREATE TABLE roles (
      id INTEGER PRIMARY KEY,
      name TEXT,
      description TEXT,
      created_at TEXT
    );
    INSERT INTO roles VALUES
      (1, 'admin', 'Quan tri vien', '2026-12-01 08:00:00'),
      (2, 'user', 'Thanh vien', '2026-12-01 08:00:00');

    CREATE TABLE users (
      id INTEGER PRIMARY KEY,
      role_id INTEGER,
      full_name TEXT,
      email TEXT,
      status TEXT,
      created_at TEXT
    );
    INSERT INTO users VALUES
      (1, 1, 'Quản trị viên Hệ thống', 'admin@codesync.uit.edu.vn', 'active', '2026-12-01 08:10:00'),
      (2, 2, 'Nguyễn Đức Duy', 'duynd@codesync.uit.edu.vn', 'active', '2026-12-02 09:00:00'),
      (3, 2, 'Đinh Nguyễn Tường Duy', 'duydnt@codesync.uit.edu.vn', 'active', '2026-12-02 09:30:00'),
      (4, 2, 'Trần Minh Khoa', 'sinhvien@codesync.uit.edu.vn', 'active', '2026-12-03 10:00:00');

    CREATE TABLE languages (
      id INTEGER PRIMARY KEY,
      name TEXT,
      slug TEXT,
      file_ext TEXT,
      created_at TEXT
    );
    INSERT INTO languages VALUES
      (1, 'Python', 'python', '.py', '2026-12-01 08:00:00'),
      (2, 'JavaScript', 'javascript', '.js', '2026-12-01 08:00:00'),
      (3, 'PHP', 'php', '.php', '2026-12-01 08:00:00'),
      (4, 'C++', 'cpp', '.cpp', '2026-12-01 08:00:00'),
      (5, 'SQL', 'sql', '.sql', '2026-12-01 08:00:00'),
      (6, 'HTML/CSS', 'html', '.html', '2026-12-01 08:00:00');

    CREATE TABLE rooms (
      id INTEGER PRIMARY KEY,
      room_code TEXT,
      title TEXT,
      language_id INTEGER,
      owner_id INTEGER,
      visibility TEXT,
      status TEXT,
      created_at TEXT,
      updated_at TEXT
    );
    INSERT INTO rooms VALUES
      (1, 'lseq-crdt-01', 'Sequence CRDT LSEQ Core (Python)', 1, 2, 'public', 'active', '2026-12-15 16:28:00', '2026-12-18 16:28:00'),
      (2, 'php-auth-02', 'Xác thực Session & Cookie (PHP)', 3, 2, 'public', 'active', '2026-12-16 10:00:00', '2026-12-17 11:00:00'),
      (3, 'js-ws-03', 'Client WebSocket & CRDT Diff', 2, 3, 'public', 'active', '2026-12-16 14:00:00', '2026-12-18 09:00:00'),
      (4, 'sql-3nf-04', 'Truy vấn Thống kê CSDL 3NF', 5, 3, 'public', 'active', '2026-12-17 15:00:00', '2026-12-18 16:28:00'),
      (5, 'cpp-algo-05', 'Ôn tập Cấu trúc Dữ liệu', 4, 2, 'private', 'active', '2026-12-18 08:00:00', '2026-12-18 08:30:00'),
      (6, 'ui-grid-06', 'Layout Bootstrap 5 Landing', 6, 4, 'public', 'active', '2026-12-19 10:00:00', '2026-12-19 10:30:00');

    CREATE TABLE room_members (
      room_id INTEGER,
      user_id INTEGER,
      permission TEXT,
      joined_at TEXT
    );
    INSERT INTO room_members VALUES
      (1,2,'owner','2026-12-15 16:28:00'),(1,3,'editor','2026-12-15 16:30:00'),(1,4,'viewer','2026-12-16 09:00:00'),
      (2,2,'owner','2026-12-16 10:00:00'),(2,3,'editor','2026-12-16 10:15:00'),
      (3,3,'owner','2026-12-16 14:00:00'),(3,2,'editor','2026-12-16 14:20:00'),
      (4,3,'owner','2026-12-17 15:00:00'),(4,2,'viewer','2026-12-17 15:10:00'),
      (5,2,'owner','2026-12-18 08:00:00'),(5,3,'editor','2026-12-18 08:05:00'),
      (6,4,'owner','2026-12-19 10:00:00');

    CREATE TABLE snapshots (
      id INTEGER PRIMARY KEY,
      room_id INTEGER,
      file_id INTEGER,
      created_by INTEGER,
      version_label TEXT,
      char_count INTEGER,
      created_at TEXT
    );
    INSERT INTO snapshots VALUES
      (1, 1, 1, 2, 'v1.0 - Khởi tạo', 332, '2026-12-15 16:28:00'),
      (2, 1, 1, 3, 'v1.1 - So sánh atom', 452, '2026-12-18 16:28:00'),
      (3, 2, 2, 2, 'v1.0 - Session Cookie', 325, '2026-12-16 10:00:00'),
      (4, 3, 3, 3, 'v1.0 - WebSocket Client', 202, '2026-12-16 14:00:00'),
      (5, 4, 4, 3, 'v1.0 - Query thống kê', 165, '2026-12-18 16:28:00');

    CREATE TABLE room_files (
      id INTEGER PRIMARY KEY,
      room_id INTEGER,
      parent_id INTEGER,
      name TEXT,
      node_type TEXT,
      language_id INTEGER,
      created_by INTEGER,
      created_at TEXT,
      updated_at TEXT
    );
    INSERT INTO room_files VALUES
      (1, 1, NULL, 'main.py', 'file', 1, 2, '2026-12-15 16:28:00', '2026-12-18 16:28:00'),
      (2, 2, NULL, 'main.php', 'file', 3, 2, '2026-12-16 10:00:00', '2026-12-16 10:00:00'),
      (3, 3, NULL, 'main.js', 'file', 2, 3, '2026-12-16 14:00:00', '2026-12-16 14:00:00'),
      (4, 4, NULL, 'main.sql', 'file', 5, 3, '2026-12-17 15:00:00', '2026-12-17 15:00:00'),
      (5, 5, NULL, 'main.cpp', 'file', 4, 2, '2026-12-18 08:00:00', '2026-12-18 08:00:00'),
      (6, 6, NULL, 'main.html', 'file', 6, 4, '2026-12-19 10:00:00', '2026-12-19 10:00:00');

    CREATE TABLE invitations (
      id INTEGER PRIMARY KEY,
      room_id INTEGER,
      inviter_id INTEGER,
      invitee_email TEXT,
      permission TEXT,
      status TEXT,
      created_at TEXT
    );
    INSERT INTO invitations VALUES
      (1, 5, 2, 'duydnt@codesync.uit.edu.vn', 'editor', 'accepted', '2026-12-18 08:01:00');
  `;

  function registerMysqlCompatFunctions(db) {
    const pad2 = (n) => String(n).padStart(2, '0');
    const formatNow = () => {
      const d = new Date();
      return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())} ${pad2(d.getHours())}:${pad2(d.getMinutes())}:${pad2(d.getSeconds())}`;
    };
    const parseDate = (s) => {
      const d = new Date(String(s || '').replace(' ', 'T'));
      return Number.isNaN(d.getTime()) ? null : d;
    };

    db.create_function('NOW', () => formatNow());
    db.create_function('CURDATE', () => formatNow().slice(0, 10));
    db.create_function('CONCAT', (...args) => args.map((v) => (v === null || v === undefined ? '' : String(v))).join(''));
    db.create_function('CONCAT_WS', (sep, ...args) => args.filter((v) => v !== null && v !== undefined).map(String).join(sep == null ? '' : String(sep)));
    db.create_function('IF', (cond, a, b) => (cond ? a : b));
    db.create_function('LEFT', (str, n) => String(str ?? '').slice(0, Math.max(0, Number(n) || 0)));
    db.create_function('RIGHT', (str, n) => {
      const s = String(str ?? '');
      const k = Math.max(0, Number(n) || 0);
      return k === 0 ? '' : s.slice(-k);
    });
    db.create_function('YEAR', (val) => { const d = parseDate(val); return d ? d.getFullYear() : null; });
    db.create_function('MONTH', (val) => { const d = parseDate(val); return d ? d.getMonth() + 1 : null; });
    db.create_function('DAY', (val) => { const d = parseDate(val); return d ? d.getDate() : null; });
    db.create_function('DATEDIFF', (a, b) => {
      const da = parseDate(a);
      const db2 = parseDate(b);
      if (!da || !db2) return null;
      return Math.round((da.getTime() - db2.getTime()) / 86400000);
    });
    db.create_function('CHAR_LENGTH', (str) => (str === null || str === undefined ? null : String(str).length));
    db.create_function('IFNULL', (a, b) => (a === null || a === undefined ? b : a));
  }

  function preprocessMysqlToSqlite(rawSql) {
    let sql = String(rawSql || '');
    // SHOW TABLES -> sqlite_master
    sql = sql.replace(/\bSHOW\s+TABLES\b/gi, "SELECT name AS Tables_in_codesync_db FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
    // DESCRIBE / DESC <table> -> PRAGMA table_info(<table>)
    sql = sql.replace(/\b(?:DESCRIBE|DESC)\s+`?([a-zA-Z_][a-zA-Z0-9_]*)`?(?=\s*(?:;|$))/gi, 'PRAGMA table_info($1)');
    // Strip common MySQL DDL clauses
    sql = sql.replace(/\bUNSIGNED\b/gi, '');
    sql = sql.replace(/\bON\s+UPDATE\s+CURRENT_TIMESTAMP\b/gi, '');
    sql = sql.replace(/\bENUM\s*\([^)]*\)/gi, 'TEXT');
    sql = sql.replace(/\bINT\s+NOT\s+NULL\s+AUTO_INCREMENT\s+PRIMARY\s+KEY\b/gi, 'INTEGER PRIMARY KEY AUTOINCREMENT');
    sql = sql.replace(/\bAUTO_INCREMENT\b/gi, 'AUTOINCREMENT');
    sql = sql.replace(/\)\s*ENGINE\s*=\s*\w+[^;]*/gi, ')');
    sql = sql.replace(/\bDEFAULT\s+CHARSET\s*=\s*[\w-]+/gi, '');
    sql = sql.replace(/\bCOLLATE\s*=\s*[\w-]+/gi, '');
    return sql;
  }

  async function runSql({ code }) {
    const start = performance.now();
    try {
      const SQL = await ensureSqlJs();
      const db = new SQL.Database();
      registerMysqlCompatFunctions(db);
      db.run(SQL_SEED);
      const processedSql = preprocessMysqlToSqlite(code);
      const results = db.exec(processedSql);
      const modified = typeof db.getRowsModified === 'function' ? db.getRowsModified() : 0;
      db.close();
      const tables = results.map((r) => ({ columns: r.columns, values: r.values }));
      return {
        ok: true,
        mode: 'sql',
        engine: 'SQLite WASM + MySQL Compat (8 bảng mẫu)',
        tables,
        stdout: tables.length
          ? ''
          : `Thực thi câu lệnh SQL thành công${modified > 0 ? ` (${modified} dòng bị ảnh hưởng)` : ' (không có tập kết quả trả về)'}.`,
        stderr: '',
        exit_code: 0,
        time_ms: Math.round(performance.now() - start),
      };
    } catch (err) {
      return {
        ok: true,
        mode: 'sql',
        engine: 'SQLite WASM (sql.js)',
        tables: [],
        stdout: '',
        stderr: err && err.message ? err.message : String(err),
        exit_code: 1,
        time_ms: Math.round(performance.now() - start),
      };
    }
  }

  // 4. Python 3 WebAssembly (Pyodide fallback when server Python 3 is unavailable)
  async function ensurePyodide(onStatus) {
    if (pyodidePromise) return pyodidePromise;
    pyodidePromise = (async () => {
      if (onStatus) onStatus('Đang tải Python WebAssembly (Pyodide) lần đầu (~8s)...');
      await loadScriptOnce(`${PYODIDE_CDN}/pyodide.js`);
      if (!root.loadPyodide) throw new Error('Không khởi tạo được Pyodide.');
      return root.loadPyodide({ indexURL: `${PYODIDE_CDN}/` });
    })();
    return pyodidePromise;
  }

  async function runPythonWasm({ code, stdin, entryPath, roomFiles, onStatus }) {
    const start = performance.now();
    try {
      const py = await ensurePyodide(onStatus);
      py.runPython(`
import os, sys, shutil
ws = '/workspace'
if os.path.exists(ws):
    shutil.rmtree(ws)
os.makedirs(ws, exist_ok=True)
if ws not in sys.path:
    sys.path.insert(0, ws)
`);

      if (Array.isArray(roomFiles)) {
        for (const f of roomFiles) {
          const rel = normalizePath(f.path || f.name);
          if (!rel || !/\.py$/i.test(rel) || rel.includes('..')) continue;
          const full = `/workspace/${rel}`;
          const parent = full.slice(0, full.lastIndexOf('/'));
          py.FS.mkdirTree(parent);
          py.FS.writeFile(full, String(f.content || ''), { encoding: 'utf8' });
        }
      }

      const normEntry = normalizePath(entryPath || 'main.py');
      const fullEntry = `/workspace/${normEntry}`;
      const entryParent = fullEntry.slice(0, fullEntry.lastIndexOf('/'));
      py.FS.mkdirTree(entryParent);
      py.FS.writeFile(fullEntry, String(code || ''), { encoding: 'utf8' });

      py.globals.set('__codesync_code__', String(code || ''));
      py.globals.set('__codesync_stdin__', String(stdin || ''));
      py.globals.set('__codesync_entry__', fullEntry);
      py.globals.set('__codesync_entry_dir__', entryParent);

      const resProxy = await py.runPythonAsync(`
import io, sys, traceback
_old_out, _old_err, _old_in = sys.stdout, sys.stderr, sys.stdin
_out_buf, _err_buf = io.StringIO(), io.StringIO()
sys.stdout, sys.stderr, sys.stdin = _out_buf, _err_buf, io.StringIO(__codesync_stdin__)
if __codesync_entry_dir__ not in sys.path:
    sys.path.insert(0, __codesync_entry_dir__)
_exit = 0
try:
    _ns = {"__name__": "__main__", "__file__": __codesync_entry__}
    exec(compile(__codesync_code__, __codesync_entry__, "exec"), _ns)
except SystemExit as e:
    _exit = e.code if isinstance(e.code, int) else 0
except Exception:
    _exit = 1
    traceback.print_exc(file=_err_buf)
finally:
    sys.stdout, sys.stderr, sys.stdin = _old_out, _old_err, _old_in
{"stdout": _out_buf.getvalue(), "stderr": _err_buf.getvalue(), "exit_code": _exit}
`);
      const out = resProxy.toJs({ dict_converter: Object.fromEntries });
      resProxy.destroy();

      return {
        ok: true,
        mode: 'text',
        engine: 'Python 3 WASM (Pyodide)',
        stdout: out.stdout || '',
        stderr: out.stderr || '',
        exit_code: Number(out.exit_code || 0),
        time_ms: Math.round(performance.now() - start),
      };
    } catch (err) {
      return {
        ok: true,
        mode: 'text',
        engine: 'Python 3 WASM (Pyodide)',
        stdout: '',
        stderr: err && err.message ? err.message : String(err),
        exit_code: 1,
        time_ms: Math.round(performance.now() - start),
      };
    }
  }

  // 5. Server-side runner (PHP / C++ / Python 3 / Node.js) with optional client fallback flag
  async function runServerSide({ language, code, stdin, entryPath, apiBase, roomCode, csrfToken }) {
    const resp = await fetch(`${apiBase}/rooms/${encodeURIComponent(roomCode)}/run`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrfToken,
      },
      body: JSON.stringify({
        language,
        code,
        stdin,
        entry_path: entryPath,
      }),
    });
    const data = await resp.json();
    if (!data.ok && data.fallback_client) {
      return { ok: false, fallback_client: true, message: data.message || '' };
    }
    if (!data.ok && data.message) {
      return {
        ok: false,
        mode: 'text',
        engine: data.engine || language.toUpperCase(),
        stdout: '',
        stderr: data.message,
        exit_code: -1,
        time_ms: 0,
      };
    }
    return {
      ok: true,
      mode: 'text',
      engine: data.engine || language.toUpperCase(),
      stdout: data.stdout || '',
      stderr: data.stderr || '',
      exit_code: Number(data.exit_code || 0),
      time_ms: Number(data.time_ms || 0),
    };
  }

  async function run(opts) {
    const kind = detectRunnerKind(opts.slug, opts.entryPath);
    if (kind === 'html') return runHtmlPreview(opts);
    if (kind === 'sql') return runSql(opts);

    if (kind === 'python') {
      try {
        const srv = await runServerSide({ ...opts, language: 'python' });
        if (!srv.fallback_client) return srv;
      } catch (_) {
        // Network/server issue -> seamlessly fallback to Pyodide WASM
      }
      return runPythonWasm(opts);
    }

    if (kind === 'javascript') {
      try {
        const srv = await runServerSide({ ...opts, language: 'javascript' });
        if (!srv.fallback_client) return srv;
      } catch (_) {
        // Network/server issue -> seamlessly fallback to Web Worker
      }
      return runJavaScriptWorker(opts);
    }

    if (kind === 'php' || kind === 'cpp') {
      return runServerSide({ ...opts, language: kind });
    }

    return {
      ok: false,
      mode: 'text',
      engine: 'Unsupported',
      stdout: '',
      stderr: `Chưa hỗ trợ chạy trực tiếp cho định dạng tệp: ${opts.entryPath || opts.slug}`,
      exit_code: -1,
      time_ms: 0,
    };
  }

  root.CodeSyncRunner = { run, detectRunnerKind };
})(window);
