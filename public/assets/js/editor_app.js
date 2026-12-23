/**
 * CodeSync Collaborative Editor Client
 * Ket hop CodeMirror 5 + Browser LSEQ CRDT Engine + WebSocket Relay + Remote Cursors + Snapshot Diff/AJAX
 */
(function () {
  'use strict';

  const cfg = window.CODESYNC_EDITOR_CONFIG;
  if (!cfg || !window.CodeSyncCRDT) return;

  function makeSiteSuffix() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
      return window.crypto.randomUUID().slice(0, 8);
    }
    return Math.random().toString(36).slice(2, 10).padEnd(8, '0');
  }

  const { CRDTEngine, computeDiff } = window.CodeSyncCRDT;
  const siteId = cfg.displayName + '#' + makeSiteSuffix();
  const engine = new CRDTEngine(siteId, 4);
  engine.loadBaseSnapshot(cfg.initialCode || '');

  // Network / Offline simulation states
  let ws = null;
  let relayConnected = false;
  let isOfflineMode = false;
  let networkDelayMs = 0;
  let lastRelaySeq = 0;
  let localEpoch = null;
  let hasSyncedOnce = false;
  let pendingOutgoing = [];
  let isApplyingProgrammatic = false;
  let lastSyncedText = engine.getText();
  let reconnectDelayMs = 2500;
  let reconnectTimer = null;
  let isRefreshingToken = false;
  const packetLogs = [];
  const remoteCursors = new Map(); // clientId -> { bookmark, mark, color, name }

  // UI elements
  const textareaEl = document.getElementById('codeEditorArea');
  const statusBadgeEl = document.getElementById('wsStatusBadge');
  const saveStateBadgeEl = document.getElementById('saveStateBadge');
  const pendingBadgeEl = document.getElementById('pendingOpsBadge');
  const presenceListEl = document.getElementById('onlineMembersList');
  const offlineToggleEl = document.getElementById('toggleOfflineBtn');
  const delaySelectEl = document.getElementById('networkDelaySelect');
  const downloadCodeBtn = document.getElementById('downloadCodeBtn');
  const runCodeBtn = document.getElementById('runCodeBtn');
  const saveSnapshotBtn = document.getElementById('saveSnapshotBtn');
  const snapshotLabelInput = document.getElementById('snapshotLabelInput');
  const snapshotListEl = document.getElementById('snapshotListContainer');
  const atomCountEl = document.getElementById('crdtAtomCount');
  const tombstoneCountEl = document.getElementById('crdtTombstoneCount');
  const atomTableBodyEl = document.getElementById('crdtAtomTableBody');
  const packetLogEl = document.getElementById('crdtPacketLog');
  const toastContainerEl = document.getElementById('editorToastArea');
  const diffModalEl = document.getElementById('snapshotDiffModal');
  const diffBaseLabelEl = document.getElementById('diffBaseLabel');
  const diffCompareTargetEl = document.getElementById('diffCompareTarget');
  const diffSummaryBarEl = document.getElementById('diffSummaryBar');
  const diffTableBodyEl = document.getElementById('diffTableBody');
  const treeContainerEl = document.getElementById('ideTreeContainer');
  const selectedFolderLabelEl = document.getElementById('selectedFolderLabel');
  const breadcrumbEl = document.getElementById('activeFileBreadcrumb');
  const activeLangBadgeEl = document.getElementById('activeLangBadge');
  const btnNewFile = document.getElementById('btnNewFile');
  const btnNewFolder = document.getElementById('btnNewFolder');
  const btnImportFolder = document.getElementById('btnImportFolder');
  const importFolderInput = document.getElementById('importFolderInput');
  const consoleTextOutputEl = document.getElementById('consoleTextOutput');
  const consoleSqlOutputEl = document.getElementById('consoleSqlOutput');
  const consoleHtmlPreviewEl = document.getElementById('consoleHtmlPreview');
  const consolePreviewLogsEl = document.getElementById('consolePreviewLogs');
  const openPreviewTabBtn = document.getElementById('openPreviewTabBtn');
  const consoleStdinInputEl = document.getElementById('consoleStdinInput');
  const runnerEngineBadgeEl = document.getElementById('runnerEngineBadge');
  const runnerMetaBadgeEl = document.getElementById('runnerMetaBadge');
  const clearConsoleBtn = document.getElementById('clearConsoleBtn');

  // Multi-file Explorer state
  let roomFiles = Array.isArray(cfg.roomFiles) ? cfg.roomFiles : [];
  let activeFileId = Number(cfg.activeFileId || 0) || null;
  let activeFileName = cfg.activeFileName || ('main' + (cfg.fileExt || '.txt'));
  let activeFilePath = cfg.activeFilePath || activeFileName;
  let activeLanguageSlug = cfg.languageSlug || 'python';
  let activeFileExt = cfg.fileExt || '.txt';
  let selectedFolderId = null;
  const expandedFolders = new Set();
  let autoSaveTimer = null;
  let isDirtyFile = false;
  let lastConsoleSummary = '';
  let lastPreviewHtml = '';

  // Auto-expand folders containing the initially active file
  (function expandAncestors() {
    const byId = new Map(roomFiles.map((n) => [Number(n.id), n]));
    const activeNode = byId.get(Number(activeFileId));
    if (activeNode) {
      let pid = activeNode.parent_id ? Number(activeNode.parent_id) : null;
      let guard = 0;
      while (pid && byId.has(pid) && guard < 32) {
        expandedFolders.add(pid);
        const parent = byId.get(pid);
        pid = parent.parent_id ? Number(parent.parent_id) : null;
        guard += 1;
      }
    }
  })();

  // Initialize CodeMirror 5 (with graceful fallback to plain textarea)
  let cm = null;
  if (window.CodeMirror && textareaEl) {
    cm = window.CodeMirror.fromTextArea(textareaEl, {
      mode: cfg.codemirrorMode || 'python',
      theme: 'material-darker',
      lineNumbers: true,
      indentUnit: 4,
      tabSize: 4,
      lineWrapping: true,
      readOnly: cfg.canEdit ? false : 'nocursor',
    });
    cm.setValue(lastSyncedText);
  } else if (textareaEl) {
    textareaEl.value = lastSyncedText;
    if (!cfg.canEdit) textareaEl.readOnly = true;
  }

  function getEditorText() {
    return cm ? cm.getValue() : textareaEl.value;
  }

  function setEditorTextPreservingCursor(newText, opInfo) {
    isApplyingProgrammatic = true;
    if (cm) {
      const prevCursor = cm.getCursor();
      let cursorIndex = cm.indexFromPos(prevCursor);
      const scrollInfo = cm.getScrollInfo();

      if (opInfo && opInfo.applied) {
        if (opInfo.action === 'insert' && opInfo.visible_index <= cursorIndex) {
          cursorIndex += 1;
        } else if (opInfo.action === 'delete' && opInfo.visible_index < cursorIndex) {
          cursorIndex = Math.max(0, cursorIndex - 1);
        }
      }

      cm.setValue(newText);
      const safeIndex = Math.min(cursorIndex, newText.length);
      cm.setCursor(cm.posFromIndex(safeIndex));
      cm.scrollTo(scrollInfo.left, scrollInfo.top);
    } else if (textareaEl) {
      let start = textareaEl.selectionStart || 0;
      if (opInfo && opInfo.applied) {
        if (opInfo.action === 'insert' && opInfo.visible_index <= start) {
          start += 1;
        } else if (opInfo.action === 'delete' && opInfo.visible_index < start) {
          start = Math.max(0, start - 1);
        }
      }
      textareaEl.value = newText;
      textareaEl.setSelectionRange(start, start);
    }
    lastSyncedText = newText;
    isApplyingProgrammatic = false;
  }

  function applyRemoteOpToEditor(op, opInfo) {
    const expectedText = engine.getText();
    if (!cm) {
      setEditorTextPreservingCursor(expectedText, opInfo);
      return;
    }

    isApplyingProgrammatic = true;
    try {
      if (opInfo.action === 'insert' && op && op.atom) {
        const pos = cm.posFromIndex(opInfo.visible_index);
        cm.replaceRange(String(op.atom.value), pos, pos, '+remote');
      } else if (opInfo.action === 'delete') {
        const from = cm.posFromIndex(opInfo.visible_index);
        const to = cm.posFromIndex(opInfo.visible_index + 1);
        cm.replaceRange('', from, to, '+remote');
      }

      if (cm.getValue() !== expectedText) {
        isApplyingProgrammatic = false;
        setEditorTextPreservingCursor(expectedText, opInfo);
        return;
      }
      lastSyncedText = expectedText;
    } catch (_) {
      isApplyingProgrammatic = false;
      setEditorTextPreservingCursor(expectedText, opInfo);
      return;
    }
    isApplyingProgrammatic = false;
  }

  function clearRemoteCursor(clientId) {
    const entry = remoteCursors.get(clientId);
    if (!entry) return;
    if (entry.bookmark && typeof entry.bookmark.clear === 'function') {
      try {
        entry.bookmark.clear();
      } catch (_) {}
    }
    if (entry.mark && typeof entry.mark.clear === 'function') {
      try {
        entry.mark.clear();
      } catch (_) {}
    }
    remoteCursors.delete(clientId);
  }

  function clearAllRemoteCursors() {
    for (const cid of Array.from(remoteCursors.keys())) {
      clearRemoteCursor(cid);
    }
  }

  function renderRemoteCursor(data) {
    if (!cm || !data || !data.client_id) return;
    clearRemoteCursor(data.client_id);

    const docLen = cm.getValue().length;
    const headIdx = Math.max(0, Math.min(Number(data.index || 0), docLen));
    const anchorIdx = Math.max(0, Math.min(Number(data.anchor ?? headIdx), docLen));
    const color = data.color || '#38bdf8';
    const name = data.name || 'Peer';

    const cursorEl = document.createElement('span');
    cursorEl.className = 'cs-remote-cursor';
    cursorEl.style.borderLeftColor = color;

    const labelEl = document.createElement('span');
    labelEl.className = 'cs-remote-cursor-label';
    labelEl.style.backgroundColor = color;
    labelEl.textContent = name;
    cursorEl.appendChild(labelEl);

    const headPos = cm.posFromIndex(headIdx);
    const bookmark = cm.setBookmark(headPos, {
      widget: cursorEl,
      insertLeft: true,
    });

    let mark = null;
    if (anchorIdx !== headIdx) {
      const fromIdx = Math.min(anchorIdx, headIdx);
      const toIdx = Math.max(anchorIdx, headIdx);
      mark = cm.markText(cm.posFromIndex(fromIdx), cm.posFromIndex(toIdx), {
        className: 'cs-remote-selection',
        css: `background-color: ${color}33;`,
      });
    }

    remoteCursors.set(data.client_id, { bookmark, mark, color, name });
  }

  function showToast(msg, type = 'info') {
    if (!toastContainerEl) return;
    const div = document.createElement('div');
    div.className = `alert alert-${type} alert-dismissible fade show py-2 px-3 small mb-2 shadow-sm`;
    div.innerHTML = `${escapeHtml(msg)}<button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>`;
    toastContainerEl.appendChild(div);
    setTimeout(() => div.remove(), 4000);
  }

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function addLog(direction, summary, payload) {
    packetLogs.unshift({
      time: new Date().toLocaleTimeString('vi-VN'),
      direction,
      summary,
      payload,
    });
    if (packetLogs.length > 40) packetLogs.pop();
    renderInspector();
  }

  function updateConnectionUI() {
    if (statusBadgeEl) {
      if (isOfflineMode) {
        statusBadgeEl.className = 'badge bg-warning text-dark';
        statusBadgeEl.innerHTML = '<i class="bi bi-wifi-off me-1"></i>Đang giả lập Offline';
      } else if (relayConnected) {
        statusBadgeEl.className = 'badge bg-success';
        statusBadgeEl.innerHTML = '<i class="bi bi-broadcast me-1"></i>Đã kết nối Real-time';
      } else {
        statusBadgeEl.className = 'badge bg-danger';
        statusBadgeEl.innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i>Mất kết nối Relay';
      }
    }
    if (pendingBadgeEl) {
      pendingBadgeEl.textContent = pendingOutgoing.length;
      pendingBadgeEl.classList.toggle('d-none', pendingOutgoing.length === 0);
    }
  }

  function renderPresence(members) {
    if (!presenceListEl) return;
    const activeIds = new Set((members || []).map((m) => m.client_id).filter(Boolean));
    for (const cid of Array.from(remoteCursors.keys())) {
      if (!activeIds.has(cid)) {
        clearRemoteCursor(cid);
      }
    }

    if (!members || !members.length) {
      presenceListEl.innerHTML = '<span class="text-muted small">Chưa có ai trực tuyến</span>';
      return;
    }
    presenceListEl.innerHTML = members
      .map((m) => {
        const badgeColor =
          m.permission === 'owner'
            ? 'primary'
            : m.permission === 'editor'
            ? 'success'
            : 'secondary';
        const dotStyle = m.color ? `style="color:${escapeHtml(m.color)};"` : '';
        return `<span class="badge rounded-pill text-bg-${badgeColor} me-1 mb-1">
          <i class="bi bi-circle-fill me-1" ${dotStyle}></i>${escapeHtml(m.name)} (${escapeHtml(m.permission)})
        </span>`;
      })
      .join('');
  }

  function renderInspector() {
    const atoms = engine.getDebugState();
    const tombstones = atoms.filter((a) => a.is_deleted).length;
    if (atomCountEl) atomCountEl.textContent = String(atoms.length);
    if (tombstoneCountEl) tombstoneCountEl.textContent = String(tombstones);

    if (atomTableBodyEl) {
      const slice = atoms.slice(-30);
      atomTableBodyEl.innerHTML = slice
        .map(
          (a) => `<tr class="${a.is_deleted ? 'text-decoration-line-through text-danger opacity-75' : ''}">
            <td><code>[${a.pos.join(',')}]</code></td>
            <td><code>${escapeHtml(a.value === '\n' ? '\\n' : a.value === ' ' ? '␣' : a.value)}</code></td>
            <td>${escapeHtml(a.site_id)}#${a.clock}</td>
            <td>${a.is_deleted ? 'Tombstone' : 'Live'}</td>
          </tr>`
        )
        .join('');
    }

    if (packetLogEl) {
      packetLogEl.innerHTML = packetLogs
        .slice(0, 15)
        .map((l) => {
          const badge =
            l.direction === 'OUT'
              ? 'primary'
              : l.direction === 'IN'
              ? 'success'
              : 'secondary';
          return `<div class="border-bottom border-secondary-subtle py-1 small">
            <span class="badge text-bg-${badge} me-1">${l.direction}</span>
            <span class="text-muted">[${l.time}]</span>
            <span>${escapeHtml(l.summary)}</span>
          </div>`;
        })
        .join('');
    }
  }

  function sendOpToRelay(op) {
    const dispatch = () => {
      if (isOfflineMode || !ws || ws.readyState !== WebSocket.OPEN) {
        pendingOutgoing.push(op);
        updateConnectionUI();
        addLog('SYS', `Đang Offline -> Xếp hàng chờ (${pendingOutgoing.length} gói)`, op);
        return;
      }
      ws.send(JSON.stringify(op));
      const detail = op.action === 'insert' ? op.atom.value : `clock=${op.target.clock}`;
      addLog('OUT', `Gửi ${op.action.toUpperCase()} (${JSON.stringify(detail)})`, op);
    };

    if (networkDelayMs > 0) {
      setTimeout(dispatch, networkDelayMs);
    } else {
      dispatch();
    }
  }

  function flushPendingOps() {
    if (!pendingOutgoing.length || isOfflineMode || !ws || ws.readyState !== WebSocket.OPEN) {
      return;
    }
    const queue = pendingOutgoing.slice();
    pendingOutgoing = [];
    queue.forEach((op) => {
      ws.send(JSON.stringify(op));
      addLog('OUT', `[Reconnect Flush] Đẩy gói ${op.action.toUpperCase()}`, op);
    });
    updateConnectionUI();
  }

  let cursorSendTimer = null;
  function sendLocalCursor() {
    if (!cm || isApplyingProgrammatic || isOfflineMode || !ws || ws.readyState !== WebSocket.OPEN) {
      return;
    }
    if (cursorSendTimer) return;
    cursorSendTimer = setTimeout(() => {
      cursorSendTimer = null;
      if (!ws || ws.readyState !== WebSocket.OPEN || isOfflineMode) return;
      const head = cm.indexFromPos(cm.getCursor('head'));
      const anchor = cm.indexFromPos(cm.getCursor('anchor'));
      ws.send(JSON.stringify({ relay_cmd: 'cursor', index: head, anchor }));
    }, 80);
  }

  function handleLocalChange() {
    if (isApplyingProgrammatic || !cfg.canEdit) return;
    const currentText = getEditorText();
    if (currentText === lastSyncedText) return;

    const diff = computeDiff(lastSyncedText, currentText);
    const generatedOps = [];

    for (let i = 0; i < diff.deleteCount; i++) {
      const op = engine.localDelete(diff.index);
      if (op) generatedOps.push(op);
    }
    for (let i = 0; i < diff.insertText.length; i++) {
      const op = engine.localInsert(diff.insertText[i], diff.index + i);
      generatedOps.push(op);
    }

    lastSyncedText = engine.getText();
    renderInspector();
    generatedOps.forEach(sendOpToRelay);
    scheduleAutoSave();
  }

  if (cm) {
    cm.on('change', handleLocalChange);
    cm.on('cursorActivity', sendLocalCursor);
  } else if (textareaEl) {
    textareaEl.addEventListener('input', handleLocalChange);
  }

  async function refreshWsToken() {
    if (isRefreshingToken) return false;
    isRefreshingToken = true;
    try {
      const resp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/ws-token`);
      const data = await resp.json();
      if (data.ok && data.wsToken) {
        cfg.wsToken = data.wsToken;
        addLog('SYS', 'Đã làm mới JWT xác thực WebSocket thành công.', null);
        return true;
      }
      showToast(data.message || 'Phiên làm việc đã hết hạn, vui lòng tải lại trang.', 'warning');
      return false;
    } catch (_) {
      return false;
    } finally {
      isRefreshingToken = false;
    }
  }

  function scheduleReconnect() {
    if (isOfflineMode || reconnectTimer) return;
    const delay = reconnectDelayMs;
    reconnectDelayMs = Math.min(reconnectDelayMs * 2, 10000);
    reconnectTimer = setTimeout(() => {
      reconnectTimer = null;
      connectWebSocket();
    }, delay);
  }

  function connectWebSocket() {
    if (isOfflineMode) return;
    if (reconnectTimer) {
      clearTimeout(reconnectTimer);
      reconnectTimer = null;
    }
    try {
      ws = new WebSocket(`${cfg.relayWsUrl}?token=${encodeURIComponent(cfg.wsToken)}`);
    } catch (err) {
      relayConnected = false;
      updateConnectionUI();
      scheduleReconnect();
      return;
    }

    ws.onopen = () => {
      relayConnected = true;
      reconnectDelayMs = 2500;
      updateConnectionUI();
      addLog('SYS', `Đã kết nối Relay phòng ${cfg.roomCode}`, null);
      if (activeFileId) {
        ws.send(JSON.stringify({ relay_cmd: 'switch_file', file_id: activeFileId }));
      }
      ws.send(JSON.stringify({ relay_cmd: 'sync', from_offset: lastRelaySeq, epoch: localEpoch }));
    };

    ws.onmessage = (evt) => {
      let data;
      try {
        data = JSON.parse(evt.data);
      } catch (_) {
        return;
      }

      if (data.relay_cmd === 'presence') {
        renderPresence(data.members || []);
        return;
      }

      if (data.relay_cmd === 'file_switched') {
        return;
      }

      if (data.relay_cmd === 'tree_updated') {
        refreshFileTree();
        showToast(`${data.actor || 'Thành viên'} đã cập nhật cây thư mục.`, 'info');
        return;
      }

      if (data.relay_cmd === 'cursor') {
        renderRemoteCursor(data);
        return;
      }

      if (data.relay_cmd === 'cursor_leave') {
        clearRemoteCursor(data.client_id);
        return;
      }

      if (data.relay_cmd === 'ack') {
        if (Number(data.relay_seq) > lastRelaySeq) {
          lastRelaySeq = Number(data.relay_seq);
        }
        return;
      }

      if (data.relay_cmd === 'error') {
        showToast(data.message || 'Thao tác bị từ chối bởi Relay.', 'danger');
        return;
      }

      if (data.relay_cmd === 'sync_batch') {
        const serverEpoch = Number(data.epoch || 0);
        const epochChanged = localEpoch !== null && serverEpoch !== localEpoch;
        const packets = data.packets || [];

        if (epochChanged) {
          pendingOutgoing = [];
          clearAllRemoteCursors();
          engine.loadBaseSnapshot(data.base_snapshot || '');
          lastRelaySeq = 0;
          packets.forEach((raw) => {
            const op = typeof raw === 'string' ? JSON.parse(raw) : raw;
            const res = engine.applyRemoteOpWithInfo(op);
            if (res.applied) {
              addLog('IN', `[Sync] Nạp ${op.action.toUpperCase()} từ ${op.client_id}`, op);
            }
          });
          localEpoch = serverEpoch;
          hasSyncedOnce = true;
          lastRelaySeq = Math.max(lastRelaySeq, Number(data.current_offset || 0));
          setEditorTextPreservingCursor(engine.getText(), null);
          renderInspector();
          updateConnectionUI();
          showToast('Phòng đã được khôi phục về Snapshot mới trong lúc bạn ngoại tuyến.', 'info');
          return;
        }

        if (!data.initialized && cfg.canEdit && (cfg.initialCode || '').length > 0) {
          ws.send(JSON.stringify({ relay_cmd: 'init_snapshot', text: cfg.initialCode }));
        } else if (data.initialized && !hasSyncedOnce) {
          engine.loadBaseSnapshot(data.base_snapshot || '');
        }

        packets.forEach((raw) => {
          const op = typeof raw === 'string' ? JSON.parse(raw) : raw;
          const res = engine.applyRemoteOpWithInfo(op);
          if (res.applied) {
            addLog('IN', `[Sync] Nạp ${op.action.toUpperCase()} từ ${op.client_id}`, op);
          }
        });

        if (data.initialized && !hasSyncedOnce && pendingOutgoing.length > 0) {
          pendingOutgoing.forEach((op) => {
            engine.applyRemoteOpWithInfo(op);
          });
        }

        localEpoch = serverEpoch;
        hasSyncedOnce = true;
        lastRelaySeq = Math.max(lastRelaySeq, Number(data.current_offset || 0));
        setEditorTextPreservingCursor(engine.getText(), null);
        renderInspector();
        flushPendingOps();
        return;
      }

      if (data.relay_cmd === 'base_reset') {
        pendingOutgoing = [];
        clearAllRemoteCursors();
        engine.loadBaseSnapshot(data.base_snapshot || '');
        localEpoch = Number(data.epoch || 0);
        hasSyncedOnce = true;
        lastRelaySeq = 0;
        setEditorTextPreservingCursor(engine.getText(), null);
        renderInspector();
        updateConnectionUI();
        showToast(`${data.actor || 'Thành viên'} đã khôi phục Snapshot mới.`, 'info');
        return;
      }

      if (data.payload) {
        if (Number(data.relay_seq) > lastRelaySeq) {
          lastRelaySeq = Number(data.relay_seq);
        }
        const op = data.payload;
        const res = engine.applyRemoteOpWithInfo(op);
        if (res.applied) {
          applyRemoteOpToEditor(op, res);
          addLog('IN', `Nhận ${op.action.toUpperCase()} từ ${op.client_id}`, op);
        }
      }
    };

    ws.onclose = async (ev) => {
      relayConnected = false;
      clearAllRemoteCursors();
      updateConnectionUI();
      if (isOfflineMode) return;

      if (ev && ev.code === 4001) {
        addLog('SYS', 'JWT hết hạn (4001), đang xin cấp lại token...', null);
        const refreshed = await refreshWsToken();
        if (refreshed) {
          connectWebSocket();
          return;
        }
      }

      addLog('SYS', `Mất kết nối Relay, thử kết nối lại sau ${Math.round(reconnectDelayMs / 1000)}s...`, null);
      scheduleReconnect();
    };
  }

  // Toggle offline simulation button
  if (offlineToggleEl) {
    offlineToggleEl.addEventListener('click', () => {
      isOfflineMode = !isOfflineMode;
      offlineToggleEl.classList.toggle('btn-warning', isOfflineMode);
      offlineToggleEl.classList.toggle('btn-outline-warning', !isOfflineMode);
      offlineToggleEl.innerHTML = isOfflineMode
        ? '<i class="bi bi-wifi me-1"></i>Kết nối lại mạng'
        : '<i class="bi bi-wifi-off me-1"></i>Giả lập Ngắt mạng';

      if (isOfflineMode) {
        if (reconnectTimer) {
          clearTimeout(reconnectTimer);
          reconnectTimer = null;
        }
        if (ws) ws.close();
        relayConnected = false;
        addLog('SYS', 'Đã bật chế độ Offline cục bộ (gói tin được xếp hàng chờ)', null);
      } else {
        addLog('SYS', 'Đang kết nối lại Relay và đồng bộ...', null);
        reconnectDelayMs = 2500;
        connectWebSocket();
      }
      updateConnectionUI();
    });
  }

  if (delaySelectEl) {
    delaySelectEl.addEventListener('change', () => {
      networkDelayMs = Number(delaySelectEl.value || 0);
      addLog('SYS', `Độ trễ mạng giả lập: ${networkDelayMs} ms`, null);
    });
  }

  // Download code file
  if (downloadCodeBtn) {
    downloadCodeBtn.addEventListener('click', () => {
      const text = getEditorText();
      const blob = new Blob([text], { type: 'text/plain;charset=utf-8' });
      const blobUrl = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = blobUrl;
      a.download = activeFileName || `${cfg.roomCode || 'codesync'}${activeFileExt || '.txt'}`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(blobUrl);
      showToast(`Đã tải xuống tệp ${a.download}`, 'success');
    });
  }

  // Import single source code file (toolbar button + drag-and-drop)
  const MAX_IMPORT_BYTES = 512 * 1024;
  const importCodeBtn = document.getElementById('importCodeBtn');
  const importCodeFileInput = document.getElementById('importCodeFileInput');
  const editorCardEl = document.getElementById('editorCard');

  async function handleImportSingleFile(file) {
    if (!cfg.canEdit || !file) return;
    if (file.size > MAX_IMPORT_BYTES) {
      showToast('File quá lớn (tối đa 512 KB). Vui lòng chọn file mã nguồn nhỏ hơn.', 'danger');
      return;
    }

    let normalized;
    try {
      const buffer = await file.arrayBuffer();
      const bytes = new Uint8Array(buffer);
      for (let i = 0; i < bytes.length; i++) {
        if (bytes[i] === 0) {
          showToast('Không hỗ trợ file nhị phân. Vui lòng chọn file mã nguồn văn bản (UTF-8).', 'danger');
          return;
        }
      }
      const decoder = new TextDecoder('utf-8', { fatal: true });
      normalized = decoder.decode(bytes);
    } catch (_) {
      showToast('File phải sử dụng bảng mã UTF-8 hợp lệ.', 'danger');
      return;
    }

    if (normalized.charCodeAt(0) === 0xFEFF) {
      normalized = normalized.slice(1);
    }
    normalized = normalized.replace(/\r\n/g, '\n').replace(/\r/g, '\n');

    const ok = window.confirm(
      `Import file "${file.name}" (${normalized.length} ký tự) sẽ thay thế toàn bộ mã nguồn hiện tại cho cả phòng và tự lưu Snapshot mới. Tiếp tục?`
    );
    if (!ok) return;

    if (ws && ws.readyState === WebSocket.OPEN && !isOfflineMode) {
      ws.send(JSON.stringify({ relay_cmd: 'reset_snapshot', text: normalized }));
    } else {
      pendingOutgoing = [];
      clearAllRemoteCursors();
      engine.loadBaseSnapshot(normalized);
      setEditorTextPreservingCursor(engine.getText(), null);
      renderInspector();
      updateConnectionUI();
    }

    try {
      const resp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/snapshots`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': cfg.csrfToken,
        },
        body: JSON.stringify({
          version_label: `Import: ${file.name.slice(0, 80)}`,
          content: normalized,
        }),
      });
      const data = await resp.json();
      if (data.ok) {
        showToast(`Đã import "${file.name}" và lưu Snapshot thành công!`, 'success');
        refreshSnapshotsList();
      } else {
        showToast(`Đã nạp "${file.name}" vào Editor nhưng chưa lưu được Snapshot: ${data.message || ''}`, 'warning');
      }
    } catch (_) {
      showToast(`Đã nạp "${file.name}" vào Editor nhưng gặp lỗi khi lưu Snapshot xuống MySQL.`, 'warning');
    }
  }

  if (importCodeBtn && importCodeFileInput) {
    importCodeBtn.addEventListener('click', () => {
      importCodeFileInput.click();
    });
    importCodeFileInput.addEventListener('change', async () => {
      const file = importCodeFileInput.files && importCodeFileInput.files[0];
      importCodeFileInput.value = '';
      if (file) {
        await handleImportSingleFile(file);
      }
    });
  }

  if (cfg.canEdit && editorCardEl) {
    let dragDepth = 0;
    editorCardEl.addEventListener('dragenter', (ev) => {
      ev.preventDefault();
      dragDepth += 1;
      editorCardEl.classList.add('editor-drop-active');
    });
    editorCardEl.addEventListener('dragover', (ev) => {
      ev.preventDefault();
      if (ev.dataTransfer) ev.dataTransfer.dropEffect = 'copy';
    });
    editorCardEl.addEventListener('dragleave', (ev) => {
      ev.preventDefault();
      dragDepth = Math.max(0, dragDepth - 1);
      if (dragDepth === 0) {
        editorCardEl.classList.remove('editor-drop-active');
      }
    });
    editorCardEl.addEventListener('drop', async (ev) => {
      ev.preventDefault();
      dragDepth = 0;
      editorCardEl.classList.remove('editor-drop-active');
      const files = ev.dataTransfer && ev.dataTransfer.files;
      if (!files || !files.length) return;
      if (files.length > 1) {
        showToast('Chỉ hỗ trợ import 1 file code mỗi lần kéo thả.', 'warning');
        return;
      }
      await handleImportSingleFile(files[0]);
    });
  }

  // Save snapshot via AJAX
  if (saveSnapshotBtn) {
    saveSnapshotBtn.addEventListener('click', async () => {
      const label = snapshotLabelInput ? snapshotLabelInput.value.trim() : '';
      saveSnapshotBtn.disabled = true;
      try {
        const resp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/snapshots`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': cfg.csrfToken,
          },
          body: JSON.stringify({
            version_label: label,
            content: getEditorText(),
            file_id: activeFileId,
          }),
        });
        const data = await resp.json();
        if (data.ok) {
          showToast(data.message, 'success');
          if (snapshotLabelInput) snapshotLabelInput.value = '';
          refreshSnapshotsList();
        } else {
          showToast(data.message || 'Không thể lưu Snapshot.', 'danger');
        }
      } catch (e) {
        showToast('Lỗi kết nối máy chủ khi lưu Snapshot.', 'danger');
      } finally {
        saveSnapshotBtn.disabled = false;
      }
    });
  }

  async function refreshSnapshotsList() {
    if (!snapshotListEl) return;
    try {
      const resp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/snapshots`);
      const data = await resp.json();
      if (!data.ok) return;
      if (!data.snapshots.length) {
        snapshotListEl.innerHTML = '<div class="text-muted small">Chưa có Snapshot nào.</div>';
        return;
      }
      snapshotListEl.innerHTML = data.snapshots
        .map((s) => {
          const canDelete =
            !cfg.isArchived &&
            (cfg.isOwner || (Number(cfg.currentUserId) > 0 && Number(s.created_by) === Number(cfg.currentUserId)));
          return `<div class="border rounded p-2 mb-2 bg-body-tertiary">
            <div class="d-flex justify-content-between align-items-start gap-2">
              <div>
                <div class="fw-semibold small">${escapeHtml(s.version_label)}</div>
                <div class="text-muted" style="font-size:11px;">${escapeHtml(s.author_name)} • ${s.char_count} ký tự • ${escapeHtml(s.created_at)}</div>
              </div>
              <div class="btn-group btn-group-sm">
                <a class="btn btn-outline-secondary" target="_blank" href="${cfg.baseUrl}rooms/${encodeURIComponent(cfg.roomCode)}/print?snapshot_id=${s.id}" title="In phiên bản này"><i class="bi bi-printer"></i></a>
                <button type="button" class="btn btn-outline-info btn-diff-snap" data-id="${s.id}" data-label="${escapeHtml(s.version_label)}" title="So sánh với Editor"><i class="bi bi-file-diff"></i></button>
                ${
                  cfg.canEdit
                    ? `<button type="button" class="btn btn-outline-primary btn-restore-snap" data-id="${s.id}" title="Khôi phục"><i class="bi bi-arrow-counterclockwise"></i></button>`
                    : ''
                }
                ${
                  canDelete
                    ? `<button type="button" class="btn btn-outline-danger btn-delete-snap" data-id="${s.id}" title="Xóa Snapshot"><i class="bi bi-trash"></i></button>`
                    : ''
                }
              </div>
            </div>
          </div>`;
        })
        .join('');
    } catch (_) {}
  }

  // Line-by-line LCS Diff helper for Snapshot comparison
  function computeLineDiff(oldText, newText) {
    const a = String(oldText || '').replace(/\r\n/g, '\n').split('\n');
    const b = String(newText || '').replace(/\r\n/g, '\n').split('\n');
    const m = a.length;
    const n = b.length;

    // Fallback for huge files to keep browser responsive
    if (m * n > 250000) {
      const rows = [];
      a.forEach((line, i) => rows.push({ type: 'del', oldLn: i + 1, newLn: '', text: line }));
      b.forEach((line, j) => rows.push({ type: 'add', oldLn: '', newLn: j + 1, text: line }));
      return rows;
    }

    const dp = Array.from({ length: m + 1 }, () => new Uint32Array(n + 1));
    for (let i = m - 1; i >= 0; i--) {
      for (let j = n - 1; j >= 0; j--) {
        if (a[i] === b[j]) {
          dp[i][j] = 1 + dp[i + 1][j + 1];
        } else {
          dp[i][j] = dp[i + 1][j] >= dp[i][j + 1] ? dp[i + 1][j] : dp[i][j + 1];
        }
      }
    }

    const rows = [];
    let i = 0;
    let j = 0;
    while (i < m && j < n) {
      if (a[i] === b[j]) {
        rows.push({ type: 'ctx', oldLn: i + 1, newLn: j + 1, text: a[i] });
        i += 1;
        j += 1;
      } else if (dp[i + 1][j] >= dp[i][j + 1]) {
        rows.push({ type: 'del', oldLn: i + 1, newLn: '', text: a[i] });
        i += 1;
      } else {
        rows.push({ type: 'add', oldLn: '', newLn: j + 1, text: b[j] });
        j += 1;
      }
    }
    while (i < m) {
      rows.push({ type: 'del', oldLn: i + 1, newLn: '', text: a[i] });
      i += 1;
    }
    while (j < n) {
      rows.push({ type: 'add', oldLn: '', newLn: j + 1, text: b[j] });
      j += 1;
    }
    return rows;
  }

  let activeDiffBaseContent = '';

  function renderDiffTable(baseContent, targetContent) {
    if (!diffTableBodyEl) return;
    const rows = computeLineDiff(baseContent, targetContent);
    let added = 0;
    let removed = 0;
    diffTableBodyEl.innerHTML = rows
      .map((r) => {
        if (r.type === 'add') added += 1;
        if (r.type === 'del') removed += 1;
        const rowCls = r.type === 'add' ? 'diff-row-add' : r.type === 'del' ? 'diff-row-del' : 'diff-row-ctx';
        const sign = r.type === 'add' ? '+' : r.type === 'del' ? '-' : ' ';
        return `<tr class="${rowCls}">
          <td class="diff-ln">${r.oldLn}</td>
          <td class="diff-ln">${r.newLn}</td>
          <td class="diff-sign">${sign}</td>
          <td>${escapeHtml(r.text === '' ? ' ' : r.text)}</td>
        </tr>`;
      })
      .join('');

    if (diffSummaryBarEl) {
      diffSummaryBarEl.innerHTML = `<span class="text-success fw-semibold">+${added} dòng thêm</span> • <span class="text-danger fw-semibold">-${removed} dòng xóa</span>`;
    }
  }

  if (diffCompareTargetEl) {
    diffCompareTargetEl.addEventListener('change', async () => {
      const targetVal = diffCompareTargetEl.value;
      if (targetVal === 'editor') {
        renderDiffTable(activeDiffBaseContent, getEditorText());
        return;
      }
      try {
        const resp = await fetch(`${cfg.apiBase}/snapshots/${encodeURIComponent(targetVal)}`);
        const data = await resp.json();
        if (data.ok && data.snapshot) {
          renderDiffTable(activeDiffBaseContent, data.snapshot.content || '');
        }
      } catch (_) {}
    });
  }

  if (snapshotListEl) {
    snapshotListEl.addEventListener('click', async (ev) => {
      const restoreBtn = ev.target.closest('.btn-restore-snap');
      if (restoreBtn) {
        const snapId = restoreBtn.getAttribute('data-id');
        if (!confirm('Khôi phục mã nguồn về phiên bản Snapshot này cho cả phòng?')) return;
        try {
          const resp = await fetch(`${cfg.apiBase}/snapshots/${snapId}`);
          const data = await resp.json();
          if (!data.ok || !data.snapshot) {
            showToast(data.message || 'Không tải được Snapshot.', 'danger');
            return;
          }
          const content = data.snapshot.content || '';
          if (ws && ws.readyState === WebSocket.OPEN) {
            ws.send(JSON.stringify({ relay_cmd: 'reset_snapshot', text: content }));
          } else {
            engine.loadBaseSnapshot(content);
            setEditorTextPreservingCursor(engine.getText(), null);
          }
        } catch (_) {
          showToast('Lỗi khi khôi phục Snapshot.', 'danger');
        }
        return;
      }

      const deleteBtn = ev.target.closest('.btn-delete-snap');
      if (deleteBtn) {
        const snapId = deleteBtn.getAttribute('data-id');
        if (!confirm('Xóa vĩnh viễn phiên bản Snapshot này?')) return;
        deleteBtn.disabled = true;
        try {
          const resp = await fetch(`${cfg.apiBase}/snapshots/${snapId}/delete`, {
            method: 'POST',
            headers: {
              'X-CSRF-Token': cfg.csrfToken,
            },
          });
          const data = await resp.json();
          if (data.ok) {
            showToast(data.message || 'Đã xóa Snapshot.', 'success');
            refreshSnapshotsList();
          } else {
            showToast(data.message || 'Không thể xóa Snapshot.', 'danger');
            deleteBtn.disabled = false;
          }
        } catch (_) {
          showToast('Lỗi kết nối khi xóa Snapshot.', 'danger');
          deleteBtn.disabled = false;
        }
        return;
      }

      const diffBtn = ev.target.closest('.btn-diff-snap');
      if (diffBtn && diffModalEl) {
        const snapId = diffBtn.getAttribute('data-id');
        const snapLabel = diffBtn.getAttribute('data-label') || `#${snapId}`;
        try {
          const [snapResp, listResp] = await Promise.all([
            fetch(`${cfg.apiBase}/snapshots/${snapId}`),
            fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/snapshots`),
          ]);
          const snapData = await snapResp.json();
          const listData = await listResp.json();
          if (!snapData.ok || !snapData.snapshot) {
            showToast(snapData.message || 'Không tải được Snapshot để so sánh.', 'danger');
            return;
          }

          activeDiffBaseContent = snapData.snapshot.content || '';
          if (diffBaseLabelEl) diffBaseLabelEl.textContent = snapLabel;
          if (diffCompareTargetEl) {
            let optionsHtml = '<option value="editor">Mã nguồn hiện tại trong Editor</option>';
            if (listData.ok && Array.isArray(listData.snapshots)) {
              listData.snapshots.forEach((item) => {
                if (String(item.id) !== String(snapId)) {
                  optionsHtml += `<option value="${item.id}">${escapeHtml(item.version_label)}</option>`;
                }
              });
            }
            diffCompareTargetEl.innerHTML = optionsHtml;
            diffCompareTargetEl.value = 'editor';
          }
          renderDiffTable(activeDiffBaseContent, getEditorText());
          if (window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(diffModalEl).show();
          }
        } catch (_) {
          showToast('Lỗi khi tải dữ liệu so sánh Snapshot.', 'danger');
        }
      }
    });
  }

  // Copy room link / code helpers
  const copyLinkBtn = document.getElementById('copyRoomLinkBtn');
  if (copyLinkBtn) {
    copyLinkBtn.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(window.location.href);
        showToast('Đã sao chép đường dẫn phòng!', 'success');
      } catch (_) {}
    });
  }

  // =========================================================================
  // AUTO-SAVE, VS CODE EXPLORER TREE, IMPORT FOLDER & 6-LANGUAGE RUNNER
  // =========================================================================

  function setSaveBadge(text, cls) {
    if (!saveStateBadgeEl) return;
    saveStateBadgeEl.className = `badge ${cls}`;
    saveStateBadgeEl.textContent = text;
    saveStateBadgeEl.classList.remove('d-none');
  }

  async function flushAutoSave() {
    if (autoSaveTimer) {
      clearTimeout(autoSaveTimer);
      autoSaveTimer = null;
    }
    if (!cfg.canEdit || !activeFileId || !isDirtyFile) return;
    isDirtyFile = false;
    setSaveBadge('Đang lưu...', 'bg-warning text-dark');
    try {
      const resp = await fetch(
        `${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/files/${activeFileId}/save`,
        {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': cfg.csrfToken,
          },
          body: JSON.stringify({ content: getEditorText() }),
        }
      );
      const data = await resp.json();
      if (data.ok) {
        setSaveBadge('Đã lưu', 'bg-light text-success border');
      } else {
        setSaveBadge('Chưa lưu', 'bg-danger');
      }
    } catch (_) {
      isDirtyFile = true;
      setSaveBadge('Lỗi lưu', 'bg-danger');
    }
  }

  function scheduleAutoSave() {
    if (!cfg.canEdit || !activeFileId) return;
    isDirtyFile = true;
    setSaveBadge('Chưa lưu...', 'bg-warning-subtle text-dark border');
    if (autoSaveTimer) clearTimeout(autoSaveTimer);
    autoSaveTimer = setTimeout(flushAutoSave, 1500);
  }

  function notifyTreeUpdated(action) {
    if (ws && ws.readyState === WebSocket.OPEN && !isOfflineMode) {
      ws.send(JSON.stringify({ relay_cmd: 'tree_updated', action }));
    }
  }

  function getFileIconClass(filename) {
    const ext = (filename || '').split('.').pop().toLowerCase();
    if (ext === 'py') return 'bi-filetype-py text-warning';
    if (['js', 'mjs', 'cjs', 'ts', 'jsx', 'tsx'].includes(ext)) return 'bi-filetype-js text-warning';
    if (['php', 'phtml'].includes(ext)) return 'bi-filetype-php text-info';
    if (['cpp', 'cc', 'cxx', 'c', 'h', 'hpp'].includes(ext)) return 'bi-file-earmark-code text-primary';
    if (ext === 'sql') return 'bi-filetype-sql text-success';
    if (['html', 'htm'].includes(ext)) return 'bi-filetype-html text-danger';
    if (ext === 'css') return 'bi-filetype-css text-info';
    if (ext === 'json') return 'bi-filetype-json text-warning';
    if (ext === 'md') return 'bi-filetype-md text-light';
    return 'bi-file-earmark-text text-secondary';
  }

  function getFolderPathLabel(folderId) {
    if (!folderId) return '/ (gốc)';
    const byId = new Map(roomFiles.map((n) => [Number(n.id), n]));
    const parts = [];
    let cur = Number(folderId);
    let guard = 0;
    while (cur && byId.has(cur) && guard < 32) {
      const node = byId.get(cur);
      parts.unshift(node.name);
      cur = node.parent_id ? Number(node.parent_id) : 0;
      guard += 1;
    }
    return parts.length ? '/' + parts.join('/') : '/ (gốc)';
  }

  function renderTree() {
    if (!treeContainerEl) return;
    if (selectedFolderLabelEl) {
      selectedFolderLabelEl.textContent = getFolderPathLabel(selectedFolderId);
    }

    const childrenByParent = new Map();
    roomFiles.forEach((n) => {
      const key = n.parent_id ? Number(n.parent_id) : 0;
      if (!childrenByParent.has(key)) childrenByParent.set(key, []);
      childrenByParent.get(key).push(n);
    });
    for (const arr of childrenByParent.values()) {
      arr.sort((a, b) => {
        if (a.node_type !== b.node_type) return a.node_type === 'folder' ? -1 : 1;
        return String(a.name).localeCompare(String(b.name), 'vi');
      });
    }

    function renderBranch(parentId) {
      const list = childrenByParent.get(parentId) || [];
      return list
        .map((node) => {
          const nid = Number(node.id);
          const isFolder = node.node_type === 'folder';
          const isExpanded = expandedFolders.has(nid);
          const isActive = !isFolder && nid === Number(activeFileId);
          const isSelectedFolder = isFolder && nid === Number(selectedFolderId);
          const actionBtns = cfg.canEdit
            ? `<span class="ide-tree-node-actions">
                <button type="button" class="btn-node-rename" data-id="${nid}" data-name="${escapeHtml(node.name)}" title="Đổi tên"><i class="bi bi-pencil"></i></button>
                <button type="button" class="btn-node-delete" data-id="${nid}" data-name="${escapeHtml(node.name)}" data-type="${node.node_type}" title="Xóa"><i class="bi bi-trash"></i></button>
              </span>`
            : '';

          if (isFolder) {
            const chev = isExpanded ? 'bi-chevron-down' : 'bi-chevron-right';
            const folderIcon = isExpanded ? 'bi-folder2-open text-info' : 'bi-folder2 text-info';
            return `<div>
              <div class="ide-tree-row${isSelectedFolder ? ' folder-selected' : ''}" data-id="${nid}" data-type="folder">
                <i class="bi ${chev} small text-secondary"></i>
                <i class="bi ${folderIcon}"></i>
                <span class="ide-tree-label">${escapeHtml(node.name)}</span>
                ${actionBtns}
              </div>
              ${isExpanded ? `<div class="ide-tree-children">${renderBranch(nid)}</div>` : ''}
            </div>`;
          }

          return `<div class="ide-tree-row${isActive ? ' active' : ''}" data-id="${nid}" data-type="file">
            <i class="bi ${getFileIconClass(node.name)} ms-2"></i>
            <span class="ide-tree-label">${escapeHtml(node.name)}</span>
            ${actionBtns}
          </div>`;
        })
        .join('');
    }

    const html = renderBranch(0);
    treeContainerEl.innerHTML = html || '<div class="px-3 py-2 text-secondary small">Thư mục trống</div>';
  }

  async function refreshFileTree() {
    try {
      const resp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/files`);
      const data = await resp.json();
      if (!data.ok || !Array.isArray(data.nodes)) return;
      roomFiles = data.nodes;
      if (selectedFolderId && !roomFiles.some((n) => Number(n.id) === Number(selectedFolderId) && n.node_type === 'folder')) {
        selectedFolderId = null;
      }
      renderTree();
      const stillExists = roomFiles.some((n) => Number(n.id) === Number(activeFileId) && n.node_type === 'file');
      if (!stillExists) {
        const firstFile = roomFiles.find((n) => n.node_type === 'file');
        if (firstFile) switchToFile(Number(firstFile.id), false);
      }
    } catch (_) {}
  }

  async function switchToFile(fileId, flushPrev = true) {
    if (!fileId || Number(fileId) === Number(activeFileId)) return;
    if (flushPrev) {
      await flushAutoSave();
    }
    try {
      const resp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/files/${fileId}`);
      const data = await resp.json();
      if (!data.ok || !data.file) {
        showToast(data.message || 'Không mở được file.', 'danger');
        return;
      }
      const f = data.file;
      activeFileId = Number(f.id);
      activeFileName = f.name;
      activeFilePath = f.path || f.name;
      activeLanguageSlug = f.language_slug || cfg.languageSlug;
      activeFileExt = f.file_ext || cfg.fileExt;
      cfg.initialCode = String(f.content || '');

      if (breadcrumbEl) breadcrumbEl.textContent = activeFilePath;
      if (activeLangBadgeEl) {
        activeLangBadgeEl.textContent = f.language_name || 'Code';
        if (f.badge_color) activeLangBadgeEl.style.backgroundColor = f.badge_color;
      }
      if (cm && f.codemirror_mode) {
        cm.setOption('mode', f.codemirror_mode);
      }

      clearAllRemoteCursors();
      pendingOutgoing = [];
      lastRelaySeq = 0;
      localEpoch = null;
      hasSyncedOnce = false;
      isDirtyFile = false;
      engine.loadBaseSnapshot(cfg.initialCode);
      setEditorTextPreservingCursor(engine.getText(), null);
      renderInspector();
      renderTree();
      setSaveBadge('Đã lưu', 'bg-light text-secondary border');

      if (ws && ws.readyState === WebSocket.OPEN && !isOfflineMode) {
        ws.send(JSON.stringify({ relay_cmd: 'switch_file', file_id: activeFileId }));
        ws.send(JSON.stringify({ relay_cmd: 'sync', from_offset: 0, epoch: null }));
      }
    } catch (_) {
      showToast('Lỗi kết nối khi mở file.', 'danger');
    }
  }

  if (treeContainerEl) {
    treeContainerEl.addEventListener('click', async (ev) => {
      const renameBtn = ev.target.closest('.btn-node-rename');
      if (renameBtn) {
        ev.stopPropagation();
        const id = Number(renameBtn.dataset.id);
        const oldName = renameBtn.dataset.name || '';
        const newName = window.prompt('Nhập tên mới:', oldName);
        if (!newName || newName.trim() === '' || newName.trim() === oldName) return;
        try {
          const resp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/files/${id}/rename`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': cfg.csrfToken },
            body: JSON.stringify({ name: newName.trim() }),
          });
          const data = await resp.json();
          if (!data.ok) {
            showToast(data.message || 'Không thể đổi tên.', 'danger');
            return;
          }
          roomFiles = data.nodes || roomFiles;
          if (id === Number(activeFileId) && data.node) {
            activeFileName = data.node.name;
            activeFilePath = data.node.path || data.node.name;
            activeLanguageSlug = data.node.language_slug || activeLanguageSlug;
            activeFileExt = data.node.file_ext || activeFileExt;
            if (breadcrumbEl) breadcrumbEl.textContent = activeFilePath;
            if (activeLangBadgeEl && data.node.language_name) {
              activeLangBadgeEl.textContent = data.node.language_name;
              if (data.node.badge_color) activeLangBadgeEl.style.backgroundColor = data.node.badge_color;
            }
            if (cm && data.node.codemirror_mode) cm.setOption('mode', data.node.codemirror_mode);
          }
          renderTree();
          notifyTreeUpdated('rename');
          showToast(data.message, 'success');
        } catch (_) {
          showToast('Lỗi khi đổi tên mục.', 'danger');
        }
        return;
      }

      const deleteBtn = ev.target.closest('.btn-node-delete');
      if (deleteBtn) {
        ev.stopPropagation();
        const id = Number(deleteBtn.dataset.id);
        const name = deleteBtn.dataset.name || '';
        const type = deleteBtn.dataset.type || 'file';
        const promptMsg =
          type === 'folder'
            ? `Xóa thư mục "${name}" và toàn bộ file/thư mục con bên trong?`
            : `Xóa file "${name}"?`;
        if (!window.confirm(promptMsg)) return;
        try {
          const resp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/files/${id}/delete`, {
            method: 'POST',
            headers: { 'X-CSRF-Token': cfg.csrfToken },
          });
          const data = await resp.json();
          if (!data.ok) {
            showToast(data.message || 'Không thể xóa mục này.', 'danger');
            return;
          }
          roomFiles = data.nodes || [];
          if (!roomFiles.some((n) => Number(n.id) === Number(activeFileId) && n.node_type === 'file')) {
            const firstFile = roomFiles.find((n) => n.node_type === 'file');
            if (firstFile) await switchToFile(Number(firstFile.id), false);
          }
          if (selectedFolderId === id) selectedFolderId = null;
          renderTree();
          notifyTreeUpdated('delete');
          showToast(data.message, 'success');
        } catch (_) {
          showToast('Lỗi khi xóa mục.', 'danger');
        }
        return;
      }

      const row = ev.target.closest('.ide-tree-row');
      if (!row) return;
      const nodeId = Number(row.dataset.id);
      const nodeType = row.dataset.type;
      if (nodeType === 'folder') {
        if (expandedFolders.has(nodeId)) {
          expandedFolders.delete(nodeId);
        } else {
          expandedFolders.add(nodeId);
        }
        selectedFolderId = selectedFolderId === nodeId ? null : nodeId;
        renderTree();
      } else if (nodeType === 'file') {
        const node = roomFiles.find((n) => Number(n.id) === nodeId);
        selectedFolderId = node && node.parent_id ? Number(node.parent_id) : null;
        await switchToFile(nodeId, true);
      }
    });
  }

  async function createNewNode(nodeType) {
    const label = nodeType === 'folder' ? 'Tên thư mục mới:' : 'Tên file mới (vd: app.py, style.css, main.cpp):';
    const name = window.prompt(label);
    if (!name || !name.trim()) return;
    try {
      const resp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/files`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': cfg.csrfToken },
        body: JSON.stringify({
          name: name.trim(),
          node_type: nodeType,
          parent_id: selectedFolderId,
          content: '',
        }),
      });
      const data = await resp.json();
      if (!data.ok) {
        showToast(data.message || 'Không thể tạo mục mới.', 'danger');
        return;
      }
      roomFiles = data.nodes || roomFiles;
      if (selectedFolderId) expandedFolders.add(Number(selectedFolderId));
      if (nodeType === 'folder' && data.node) {
        expandedFolders.add(Number(data.node.id));
        selectedFolderId = Number(data.node.id);
      }
      renderTree();
      notifyTreeUpdated('create');
      if (nodeType === 'file' && data.node) {
        await switchToFile(Number(data.node.id), true);
      }
      showToast(data.message, 'success');
    } catch (_) {
      showToast('Lỗi khi tạo file/thư mục.', 'danger');
    }
  }

  if (btnNewFile) btnNewFile.addEventListener('click', () => createNewNode('file'));
  if (btnNewFolder) btnNewFolder.addEventListener('click', () => createNewNode('folder'));

  // Import entire folder (webkitdirectory) with junk-dir & binary filtering
  if (btnImportFolder && importFolderInput) {
    const SKIP_DIRS = new Set(['node_modules', '.git', '__pycache__', 'vendor', 'dist', 'build', '.vscode', '.idea', '.next']);
    btnImportFolder.addEventListener('click', () => importFolderInput.click());
    importFolderInput.addEventListener('change', async () => {
      const rawList = Array.from(importFolderInput.files || []);
      importFolderInput.value = '';
      if (!rawList.length) return;

      const payloadFiles = [];
      let skipped = 0;
      for (const file of rawList) {
        const rel = String(file.webkitRelativePath || file.name).replace(/\\/g, '/');
        const parts = rel.split('/');
        if (parts.some((p, idx) => idx < parts.length - 1 && SKIP_DIRS.has(p.toLowerCase()))) {
          skipped += 1;
          continue;
        }
        if (file.size > MAX_IMPORT_BYTES) {
          skipped += 1;
          continue;
        }
        try {
          const buf = await file.arrayBuffer();
          const bytes = new Uint8Array(buf);
          let hasNull = false;
          for (let i = 0; i < bytes.length; i++) {
            if (bytes[i] === 0) {
              hasNull = true;
              break;
            }
          }
          if (hasNull) {
            skipped += 1;
            continue;
          }
          let text = new TextDecoder('utf-8', { fatal: true }).decode(bytes);
          if (text.charCodeAt(0) === 0xFEFF) text = text.slice(1);
          text = text.replace(/\r\n/g, '\n').replace(/\r/g, '\n');
          payloadFiles.push({ path: rel, content: text });
        } catch (_) {
          skipped += 1;
        }
        if (payloadFiles.length >= 60) break;
      }

      if (!payloadFiles.length) {
        showToast('Không có file mã nguồn văn bản hợp lệ nào trong thư mục đã chọn.', 'warning');
        return;
      }

      const ok = window.confirm(
        `Sẵn sàng import ${payloadFiles.length} file (bỏ qua ${skipped} file/thư mục rác hoặc nhị phân) vào "${getFolderPathLabel(selectedFolderId)}". Tiếp tục?`
      );
      if (!ok) return;

      try {
        const resp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/files/import-folder`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': cfg.csrfToken },
          body: JSON.stringify({ base_parent_id: selectedFolderId, files: payloadFiles }),
        });
        const data = await resp.json();
        if (!data.ok) {
          showToast(data.message || 'Import thư mục thất bại.', 'danger');
          return;
        }
        roomFiles = data.nodes || roomFiles;
        roomFiles.forEach((n) => {
          if (n.node_type === 'folder' && !n.parent_id) expandedFolders.add(Number(n.id));
        });
        renderTree();
        notifyTreeUpdated('import_folder');
        showToast(data.message, 'success');
        if (data.first_file_id) {
          await switchToFile(Number(data.first_file_id), true);
        }
      } catch (_) {
        showToast('Lỗi kết nối khi import thư mục.', 'danger');
      }
    });
  }

  // Run Code (6 compilers / runners)
  function resetConsoleViews() {
    if (consoleTextOutputEl) {
      consoleTextOutputEl.classList.remove('d-none');
      consoleTextOutputEl.textContent = '';
    }
    if (consoleSqlOutputEl) {
      consoleSqlOutputEl.classList.add('d-none');
      consoleSqlOutputEl.innerHTML = '';
    }
    if (consoleHtmlPreviewEl) {
      consoleHtmlPreviewEl.classList.add('d-none');
      consoleHtmlPreviewEl.srcdoc = '';
    }
    if (consolePreviewLogsEl) {
      consolePreviewLogsEl.classList.add('d-none');
      consolePreviewLogsEl.innerHTML = '';
    }
    if (openPreviewTabBtn) {
      openPreviewTabBtn.classList.add('d-none');
    }
    lastPreviewHtml = '';
  }

  async function executeActiveCode() {
    if (!window.CodeSyncRunner || !runCodeBtn) return;
    runCodeBtn.disabled = true;
    const origHtml = runCodeBtn.innerHTML;
    runCodeBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Đang chạy...';

    // Switch to Output tab
    const outTab = document.getElementById('consoleOutTab');
    if (outTab && window.bootstrap && window.bootstrap.Tab) {
      window.bootstrap.Tab.getOrCreateInstance(outTab).show();
    }

    resetConsoleViews();
    if (consoleTextOutputEl) {
      consoleTextOutputEl.innerHTML = '<span class="text-info">Đang chuẩn bị môi trường thực thi...</span>';
    }
    if (runnerEngineBadgeEl) {
      runnerEngineBadgeEl.classList.add('d-none');
    }
    if (runnerMetaBadgeEl) {
      runnerMetaBadgeEl.textContent = '';
    }

    try {
      await flushAutoSave();
      let allFilesWithContent = [];
      try {
        const fResp = await fetch(`${cfg.apiBase}/rooms/${encodeURIComponent(cfg.roomCode)}/files?with_content=1`);
        const fData = await fResp.json();
        if (fData.ok && Array.isArray(fData.files)) {
          allFilesWithContent = fData.files;
        }
      } catch (_) {}

      const result = await window.CodeSyncRunner.run({
        slug: activeLanguageSlug,
        code: getEditorText(),
        stdin: consoleStdinInputEl ? consoleStdinInputEl.value : '',
        entryPath: activeFilePath,
        roomFiles: allFilesWithContent,
        apiBase: cfg.apiBase,
        roomCode: cfg.roomCode,
        csrfToken: cfg.csrfToken,
        onStatus: (msg) => {
          if (consoleTextOutputEl) {
            consoleTextOutputEl.innerHTML = `<span class="text-info">${escapeHtml(msg)}</span>`;
          }
        },
      });

      if (runnerEngineBadgeEl) {
        runnerEngineBadgeEl.textContent = result.engine || 'Runner';
        runnerEngineBadgeEl.className = 'badge text-bg-info text-dark';
      }
      if (runnerMetaBadgeEl) {
        const exitCls = Number(result.exit_code) === 0 ? 'text-success' : 'text-danger';
        runnerMetaBadgeEl.innerHTML = `${Number(result.time_ms || 0)} ms • <span class="${exitCls}">exit ${Number(result.exit_code || 0)}</span>`;
      }

      if (result.mode === 'html' && consoleHtmlPreviewEl) {
        if (consoleTextOutputEl) consoleTextOutputEl.classList.add('d-none');
        consoleHtmlPreviewEl.classList.remove('d-none');
        lastPreviewHtml = result.html || '';
        consoleHtmlPreviewEl.srcdoc = lastPreviewHtml;
        if (openPreviewTabBtn) openPreviewTabBtn.classList.remove('d-none');
        lastConsoleSummary = 'HTML/CSS preview rendered.';
      } else if (result.mode === 'sql' && consoleSqlOutputEl) {
        lastConsoleSummary = result.stderr || (result.stdout || '') || (Array.isArray(result.tables) ? `SQL trả về ${result.tables.length} bảng.` : '');
        if (result.stderr) {
          if (consoleTextOutputEl) {
            consoleTextOutputEl.innerHTML = `<span class="text-danger">${escapeHtml(result.stderr)}</span>`;
          }
        } else if (Array.isArray(result.tables) && result.tables.length > 0) {
          if (consoleTextOutputEl) consoleTextOutputEl.classList.add('d-none');
          consoleSqlOutputEl.classList.remove('d-none');
          consoleSqlOutputEl.innerHTML = result.tables
            .map((tbl, idx) => {
              const thead = tbl.columns.map((c) => `<th>${escapeHtml(c)}</th>`).join('');
              const tbody = tbl.values
                .map((row) => `<tr>${row.map((v) => `<td>${escapeHtml(v === null ? 'NULL' : v)}</td>`).join('')}</tr>`)
                .join('');
              return `<div class="mb-3">
                <div class="small fw-bold text-secondary mb-1">Bảng kết quả #${idx + 1} (${tbl.values.length} dòng)</div>
                <div class="table-responsive">
                  <table class="table table-sm table-bordered table-striped small mb-0">
                    <thead class="table-light"><tr>${thead}</tr></thead>
                    <tbody>${tbody}</tbody>
                  </table>
                </div>
              </div>`;
            })
            .join('');
        } else if (consoleTextOutputEl) {
          consoleTextOutputEl.innerHTML = `<span class="text-success">${escapeHtml(result.stdout || 'Thực thi thành công.')}</span>`;
        }
      } else if (consoleTextOutputEl) {
        lastConsoleSummary = [result.stdout || '', result.stderr || ''].filter(Boolean).join('\n');
        let htmlOut = '';
        if (result.stdout) {
          htmlOut += escapeHtml(result.stdout);
        }
        if (result.stderr) {
          htmlOut += `${htmlOut ? '\n' : ''}<span class="text-danger">${escapeHtml(result.stderr)}</span>`;
        }
        consoleTextOutputEl.innerHTML = htmlOut || '<span class="text-secondary">(Không có output)</span>';
      }
    } catch (err) {
      lastConsoleSummary = err && err.message ? err.message : 'Lỗi không xác định khi chạy code.';
      if (consoleTextOutputEl) {
        consoleTextOutputEl.innerHTML = `<span class="text-danger">${escapeHtml(err && err.message ? err.message : 'Lỗi không xác định khi chạy code.')}</span>`;
      }
    } finally {
      runCodeBtn.disabled = false;
      runCodeBtn.innerHTML = origHtml;
    }
  }

  if (runCodeBtn) {
    runCodeBtn.addEventListener('click', executeActiveCode);
  }
  if (cm) {
    cm.addKeyMap({
      'Ctrl-Enter': executeActiveCode,
      'Cmd-Enter': executeActiveCode,
    });
  }
  if (openPreviewTabBtn) {
    openPreviewTabBtn.addEventListener('click', () => {
      if (!lastPreviewHtml) return;
      const blob = new Blob([lastPreviewHtml], { type: 'text/html;charset=utf-8' });
      const blobUrl = URL.createObjectURL(blob);
      window.open(blobUrl, '_blank', 'noopener,noreferrer');
      setTimeout(() => URL.revokeObjectURL(blobUrl), 60000);
    });
  }

  window.addEventListener('message', (ev) => {
    if (!consoleHtmlPreviewEl || ev.source !== consoleHtmlPreviewEl.contentWindow) return;
    if (!ev.data || ev.data.type !== 'codesync_preview_log' || !consolePreviewLogsEl) return;
    const level = String(ev.data.level || 'log');
    const text = String(ev.data.text || '');
    consolePreviewLogsEl.classList.remove('d-none');
    const line = document.createElement('div');
    const cls = level === 'error' ? 'text-danger' : (level === 'warn' ? 'text-warning' : 'text-info');
    line.className = cls;
    line.textContent = `[preview:${level}] ${text}`;
    consolePreviewLogsEl.appendChild(line);
    consolePreviewLogsEl.scrollTop = consolePreviewLogsEl.scrollHeight;
    if (level === 'error') {
      lastConsoleSummary = (lastConsoleSummary ? lastConsoleSummary + '\n' : '') + `[Preview JS Error] ${text}`;
    }
  });

  if (clearConsoleBtn) {
    clearConsoleBtn.addEventListener('click', () => {
      resetConsoleViews();
      lastConsoleSummary = '';
      if (runnerEngineBadgeEl) runnerEngineBadgeEl.classList.add('d-none');
      if (runnerMetaBadgeEl) runnerMetaBadgeEl.textContent = '';
    });
  }

  // =========================================================================
  // RESIZABLE & COLLAPSIBLE 3-PANEL IDE WORKSPACE (with localStorage)
  // =========================================================================
  function initResizableWorkspace() {
    const workspaceEl = document.getElementById('ideWorkspace');
    if (!workspaceEl) return;

    const leftPane = document.getElementById('ideLeftPane');
    const rightPane = document.getElementById('ideRightPane');
    const resizerLeft = document.getElementById('resizerLeft');
    const resizerRight = document.getElementById('resizerRight');
    const resizerConsole = document.getElementById('resizerConsole');
    const toggleLeftBtn = document.getElementById('toggleLeftPaneBtn');
    const toggleRightBtn = document.getElementById('toggleRightPaneBtn');
    const resetLayoutBtn = document.getElementById('resetLayoutBtn');

    const STORAGE_KEY = 'codesync_ide_layout_v1';
    const DEFAULTS = {
      leftW: 220,
      rightW: 290,
      editorH: 520,
      consoleH: 190,
      leftCollapsed: false,
      rightCollapsed: false,
    };

    const LIMITS = {
      leftMin: 150,
      leftMax: 420,
      rightMin: 220,
      rightMax: 520,
      centerMin: 320,
      editorMin: 220,
      editorMax: 780,
      consoleMin: 120,
      consoleMax: 560,
    };

    const clamp = (val, min, max) => Math.max(min, Math.min(max, Math.round(val)));

    function loadState() {
      try {
        const raw = window.localStorage.getItem(STORAGE_KEY);
        if (!raw) return { ...DEFAULTS };
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed !== 'object') return { ...DEFAULTS };
        return {
          leftW: Number.isFinite(parsed.leftW) ? parsed.leftW : DEFAULTS.leftW,
          rightW: Number.isFinite(parsed.rightW) ? parsed.rightW : DEFAULTS.rightW,
          editorH: Number.isFinite(parsed.editorH) ? parsed.editorH : DEFAULTS.editorH,
          consoleH: Number.isFinite(parsed.consoleH) ? parsed.consoleH : DEFAULTS.consoleH,
          leftCollapsed: Boolean(parsed.leftCollapsed),
          rightCollapsed: Boolean(parsed.rightCollapsed),
        };
      } catch (_) {
        return { ...DEFAULTS };
      }
    }

    function saveState() {
      try {
        window.localStorage.setItem(STORAGE_KEY, JSON.stringify(state));
      } catch (_) {
        // Ignore storage quota/privacy errors
      }
    }

    function clampHorizontalWidths() {
      const wsWidth = workspaceEl.getBoundingClientRect().width;
      if (wsWidth <= 0 || window.innerWidth < 992) {
        return;
      }
      const handlesW = (!state.leftCollapsed ? 10 : 0) + (!state.rightCollapsed ? 10 : 0);
      const avail = wsWidth - handlesW - LIMITS.centerMin;
      const rightReserve = !state.rightCollapsed ? state.rightW : 0;
      const leftReserve = !state.leftCollapsed ? state.leftW : 0;

      if (!state.leftCollapsed) {
        const maxL = Math.max(LIMITS.leftMin, Math.min(LIMITS.leftMax, avail - rightReserve));
        state.leftW = clamp(state.leftW, LIMITS.leftMin, maxL);
      } else {
        state.leftW = clamp(state.leftW, LIMITS.leftMin, LIMITS.leftMax);
      }

      if (!state.rightCollapsed) {
        const maxR = Math.max(LIMITS.rightMin, Math.min(LIMITS.rightMax, avail - (!state.leftCollapsed ? state.leftW : 0)));
        state.rightW = clamp(state.rightW, LIMITS.rightMin, maxR);
      } else {
        state.rightW = clamp(state.rightW, LIMITS.rightMin, LIMITS.rightMax);
      }
    }

    let state = loadState();

    function applyLayout(persist) {
      state.editorH = clamp(state.editorH, LIMITS.editorMin, LIMITS.editorMax);
      state.consoleH = clamp(state.consoleH, LIMITS.consoleMin, LIMITS.consoleMax);
      clampHorizontalWidths();

      workspaceEl.style.setProperty('--ide-left-w', state.leftW + 'px');
      workspaceEl.style.setProperty('--ide-right-w', state.rightW + 'px');
      workspaceEl.style.setProperty('--ide-editor-h', state.editorH + 'px');
      workspaceEl.style.setProperty('--ide-console-h', state.consoleH + 'px');

      if (leftPane) leftPane.classList.toggle('ide-pane-collapsed', state.leftCollapsed);
      if (resizerLeft) resizerLeft.classList.toggle('ide-resizer-hidden', state.leftCollapsed);
      if (rightPane) rightPane.classList.toggle('ide-pane-collapsed', state.rightCollapsed);
      if (resizerRight) resizerRight.classList.toggle('ide-resizer-hidden', state.rightCollapsed);

      if (toggleLeftBtn) {
        toggleLeftBtn.classList.toggle('active', !state.leftCollapsed);
        toggleLeftBtn.setAttribute('aria-pressed', String(!state.leftCollapsed));
      }
      if (toggleRightBtn) {
        toggleRightBtn.classList.toggle('active', !state.rightCollapsed);
        toggleRightBtn.setAttribute('aria-pressed', String(!state.rightCollapsed));
      }

      if (cm) {
        cm.setSize(null, state.editorH);
        cm.refresh();
      }

      if (persist) {
        saveState();
      }
    }

    function attachDrag(handleEl, onStart, onMove, onDoubleClick) {
      if (!handleEl) return;
      handleEl.addEventListener('pointerdown', (e) => {
        if (e.button !== 0) return;
        e.preventDefault();
        const start = onStart(e);
        handleEl.classList.add('active');
        document.body.classList.add('ide-resizing');
        try {
          handleEl.setPointerCapture(e.pointerId);
        } catch (_) {}

        const handleMove = (ev) => {
          onMove(ev, start);
          applyLayout(false);
        };
        const handleEnd = (ev) => {
          handleEl.classList.remove('active');
          document.body.classList.remove('ide-resizing');
          try {
            handleEl.releasePointerCapture(ev.pointerId);
          } catch (_) {}
          handleEl.removeEventListener('pointermove', handleMove);
          handleEl.removeEventListener('pointerup', handleEnd);
          handleEl.removeEventListener('pointercancel', handleEnd);
          saveState();
        };

        handleEl.addEventListener('pointermove', handleMove);
        handleEl.addEventListener('pointerup', handleEnd);
        handleEl.addEventListener('pointercancel', handleEnd);
      });

      if (onDoubleClick) {
        handleEl.addEventListener('dblclick', () => {
          onDoubleClick();
          applyLayout(true);
        });
      }
    }

    attachDrag(
      resizerLeft,
      (e) => ({ startX: e.clientX, startLeftW: state.leftW }),
      (e, s) => {
        const wsWidth = workspaceEl.getBoundingClientRect().width;
        const handlesW = 10 + (!state.rightCollapsed ? 10 : 0);
        const rightReserve = !state.rightCollapsed ? state.rightW : 0;
        const maxLeft = Math.max(LIMITS.leftMin, Math.min(LIMITS.leftMax, wsWidth - handlesW - LIMITS.centerMin - rightReserve));
        state.leftW = clamp(s.startLeftW + (e.clientX - s.startX), LIMITS.leftMin, maxLeft);
      },
      () => {
        state.leftW = DEFAULTS.leftW;
      }
    );

    attachDrag(
      resizerRight,
      (e) => ({ startX: e.clientX, startRightW: state.rightW }),
      (e, s) => {
        const wsWidth = workspaceEl.getBoundingClientRect().width;
        const handlesW = (!state.leftCollapsed ? 10 : 0) + 10;
        const leftReserve = !state.leftCollapsed ? state.leftW : 0;
        const maxRight = Math.max(LIMITS.rightMin, Math.min(LIMITS.rightMax, wsWidth - handlesW - LIMITS.centerMin - leftReserve));
        state.rightW = clamp(s.startRightW - (e.clientX - s.startX), LIMITS.rightMin, maxRight);
      },
      () => {
        state.rightW = DEFAULTS.rightW;
      }
    );

    attachDrag(
      resizerConsole,
      (e) => ({ startY: e.clientY, startEditorH: state.editorH, startConsoleH: state.consoleH }),
      (e, s) => {
        const deltaY = e.clientY - s.startY;
        state.editorH = clamp(s.startEditorH + deltaY, LIMITS.editorMin, LIMITS.editorMax);
        state.consoleH = clamp(s.startConsoleH - deltaY, LIMITS.consoleMin, LIMITS.consoleMax);
      },
      () => {
        state.editorH = DEFAULTS.editorH;
        state.consoleH = DEFAULTS.consoleH;
      }
    );

    if (toggleLeftBtn) {
      toggleLeftBtn.addEventListener('click', () => {
        state.leftCollapsed = !state.leftCollapsed;
        applyLayout(true);
      });
    }
    if (toggleRightBtn) {
      toggleRightBtn.addEventListener('click', () => {
        state.rightCollapsed = !state.rightCollapsed;
        applyLayout(true);
      });
    }
    if (resetLayoutBtn) {
      resetLayoutBtn.addEventListener('click', () => {
        state = { ...DEFAULTS };
        applyLayout(true);
      });
    }

    let resizeRaf = null;
    window.addEventListener('resize', () => {
      if (resizeRaf !== null) return;
      resizeRaf = window.requestAnimationFrame(() => {
        resizeRaf = null;
        applyLayout(false);
      });
    });

    applyLayout(false);

    return {
      ensureRightPaneOpen: () => {
        if (state.rightCollapsed) {
          state.rightCollapsed = false;
          applyLayout(true);
        }
        const aiTabBtn = document.getElementById('paneAiTab');
        if (aiTabBtn && window.bootstrap && window.bootstrap.Tab) {
          window.bootstrap.Tab.getOrCreateInstance(aiTabBtn).show();
        } else if (aiTabBtn) {
          aiTabBtn.click();
        }
      },
    };
  }

  const workspaceApi = initResizableWorkspace();

  if (window.CodeSyncAI) {
    if (cm && typeof window.CodeSyncAI.registerAutocomplete === 'function') {
      window.CodeSyncAI.registerAutocomplete(cm, () => activeLanguageSlug);
    }
    const aiInstance = window.CodeSyncAI.init({
      roomCode: cfg.roomCode,
      apiBase: cfg.apiBase,
      csrfToken: cfg.csrfToken,
      canEdit: Boolean(cfg.canEdit),
      aiConfigured: Boolean(cfg.aiConfigured),
      aiModel: cfg.aiModel || 'gemini-3.5-flash',
      getCode: () => getEditorText(),
      getSelection: () => (cm ? cm.getSelection() : ''),
      applyCode: (snippet, opts = {}) => {
        if (!cfg.canEdit) return null;
        const currentCode = getEditorText();
        const hasSelection = cm ? cm.somethingSelected() : false;
        const decision = typeof window.CodeSyncAI.decideSmartApply === 'function'
          ? window.CodeSyncAI.decideSmartApply({
              currentCode,
              snippet,
              hasSelection,
              languageSlug: activeLanguageSlug,
              mode: opts.mode || 'auto',
              action: opts.action || 'chat',
            })
          : { appliedMode: 'insert', buttonLabel: 'Đã chèn', summary: 'Đã chèn thêm vào Editor (Ctrl+Z để hoàn tác).' };

        if (cm) {
          cm.focus();
          if (decision.appliedMode === 'replace_all') {
            const lastLine = Math.max(0, cm.lineCount() - 1);
            const lastCh = cm.getLine(lastLine).length;
            cm.replaceRange(snippet, { line: 0, ch: 0 }, { line: lastLine, ch: lastCh }, '+ai-replace');
          } else if (decision.appliedMode === 'selection') {
            cm.replaceSelection(snippet, 'around');
          } else if (decision.appliedMode === 'replace_block' && decision.range) {
            const { startLine, endLine, endCh } = decision.range;
            cm.replaceRange(snippet, { line: startLine, ch: 0 }, { line: endLine, ch: endCh }, '+ai-replace');
          } else {
            const cur = cm.getCursor();
            cm.replaceRange('\n' + snippet + '\n', cur, cur, '+ai-insert');
          }
        } else if (textareaEl) {
          if (decision.appliedMode === 'replace_all') {
            textareaEl.value = snippet;
          } else {
            textareaEl.value += '\n' + snippet + '\n';
          }
        }

        if (decision.summary) {
          showToast(decision.summary, 'success');
        }
        return decision;
      },
      getFileName: () => activeFileName,
      getLanguageSlug: () => activeLanguageSlug,
      getLastConsoleText: () => lastConsoleSummary,
      ensureRightPaneOpen: () => {
        if (workspaceApi && workspaceApi.ensureRightPaneOpen) {
          workspaceApi.ensureRightPaneOpen();
        }
      },
    });
    if (cm && aiInstance && typeof aiInstance.updateContextInfo === 'function') {
      cm.on('cursorActivity', () => aiInstance.updateContextInfo());
    }
  }

  renderTree();
  renderInspector();
  updateConnectionUI();
  connectWebSocket();
})();
