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
  const pendingBadgeEl = document.getElementById('pendingOpsBadge');
  const presenceListEl = document.getElementById('onlineMembersList');
  const offlineToggleEl = document.getElementById('toggleOfflineBtn');
  const delaySelectEl = document.getElementById('networkDelaySelect');
  const downloadCodeBtn = document.getElementById('downloadCodeBtn');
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
      a.download = `${cfg.roomCode || 'codesync'}${cfg.fileExt || '.txt'}`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(blobUrl);
      showToast(`Đã tải xuống tệp ${a.download}`, 'success');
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

  renderInspector();
  updateConnectionUI();
  connectWebSocket();
})();
