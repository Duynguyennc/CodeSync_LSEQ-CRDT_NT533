<?php
$canEdit = in_array($permission, ['owner', 'editor'], true);
$isOwnerFlag = !empty($isOwner);
$isArchivedFlag = !empty($isArchived);
$currentUserId = Auth::id() ?? 0;
$extraHeadHtml = <<<HTML
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/lib/codemirror.min.css" />
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/theme/material-darker.min.css" />
HTML;
?>

<div class="container-fluid px-3 px-lg-4 py-3">
  <div id="editorToastArea"></div>
  <?php if ($isArchivedFlag): ?>
    <div class="alert alert-warning py-2 px-3 small mb-3">
      <i class="bi bi-archive me-1"></i>Phòng này đang ở trạng thái <strong>Archived (Chỉ đọc)</strong>. Mọi chỉnh sửa và lưu Snapshot đã bị khóa.
    </div>
  <?php endif; ?>

  <!-- Room Toolbar -->
  <div class="card shadow-sm mb-3">
    <div class="card-body py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <span class="badge" style="background-color: <?= e($room['badge_color']) ?>;"><?= e($room['language_name']) ?></span>
        <h5 class="mb-0 fw-bold"><?= e($room['title']) ?></h5>
        <code class="bg-light border rounded px-2 py-1 small"><?= e($room['room_code']) ?></code>
        <span class="badge text-bg-<?= $canEdit ? 'primary' : 'secondary' ?>">
          Quyền: <?= e($permission) ?>
        </span>
        <?php if ($isArchivedFlag): ?>
          <span class="badge text-bg-dark">Archived</span>
        <?php endif; ?>
        <span id="wsStatusBadge" class="badge bg-secondary">Đang kết nối...</span>
        <span id="pendingOpsBadge" class="badge bg-warning text-dark d-none" title="Số gói tin chờ đồng bộ">0</span>
      </div>

      <div class="d-flex flex-wrap align-items-center gap-2">
        <select id="networkDelaySelect" class="form-select form-select-sm w-auto" title="Giả lập độ trễ mạng phân tán">
          <option value="0">Độ trễ: 0 ms</option>
          <option value="500">Trễ giả lập: 500 ms</option>
          <option value="1500">Trễ giả lập: 1500 ms</option>
        </select>

        <?php if ($canEdit): ?>
          <button type="button" id="toggleOfflineBtn" class="btn btn-outline-warning btn-sm">
            <i class="bi bi-wifi-off me-1"></i>Giả lập Ngắt mạng
          </button>
        <?php endif; ?>

        <button type="button" id="copyRoomLinkBtn" class="btn btn-outline-secondary btn-sm">
          <i class="bi bi-link-45deg me-1"></i>Copy Link
        </button>

        <button type="button" id="downloadCodeBtn" class="btn btn-outline-success btn-sm" title="Tải xuống mã nguồn hiện tại">
          <i class="bi bi-download me-1"></i>Tải file
        </button>

        <a href="<?= e(url('rooms/' . $room['room_code'] . '/print')) ?>" target="_blank" class="btn btn-outline-dark btn-sm">
          <i class="bi bi-printer me-1"></i>In mã nguồn
        </a>

        <?php if ($isOwnerFlag): ?>
          <a href="<?= e(url('rooms/' . $room['room_code'] . '/settings')) ?>" class="btn btn-dark btn-sm">
            <i class="bi bi-gear me-1"></i>Cài đặt &amp; Mời
          </a>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Main Workspace -->
  <div class="row g-3">
    <!-- Code Editor Column -->
    <div class="col-lg-8">
      <div class="card shadow-sm border-0">
        <div class="card-header bg-dark text-light d-flex justify-content-between align-items-center py-2">
          <div class="small code-font">
            <i class="bi bi-file-earmark-code text-info me-1"></i>
            main<?= e($room['file_ext']) ?>
          </div>
          <div id="onlineMembersList" class="d-flex flex-wrap align-items-center"></div>
        </div>
        <div class="card-body p-0">
          <textarea id="codeEditorArea" class="form-control code-font" rows="20"><?= e($initialCode) ?></textarea>
        </div>
      </div>

      <!-- CRDT Distributed Systems Inspector (Collapsed by default) -->
      <div class="card shadow-sm mt-3">
        <div class="card-header bg-white d-flex justify-content-between align-items-center py-2">
          <span class="fw-semibold small">
            <i class="bi bi-diagram-3 text-primary me-1"></i>
            CRDT LSEQ Inspector — Atom: <strong id="crdtAtomCount">0</strong> | Tombstone: <strong id="crdtTombstoneCount" class="text-danger">0</strong>
          </span>
          <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#crdtInspectorBody">
            Ẩn/Hiện Chi tiết RAM &amp; Gói tin
          </button>
        </div>
        <div id="crdtInspectorBody" class="collapse">
          <div class="card-body">
            <div class="row g-3">
              <div class="col-md-6">
                <h6 class="small fw-bold text-muted">Mảng Atom trong RAM (30 phần tử cuối)</h6>
                <div class="table-responsive" style="max-height:220px;">
                  <table class="table table-sm table-bordered small code-font mb-0">
                    <thead class="table-light">
                      <tr><th>pos</th><th>char</th><th>site#clk</th><th>state</th></tr>
                    </thead>
                    <tbody id="crdtAtomTableBody"></tbody>
                  </table>
                </div>
              </div>
              <div class="col-md-6">
                <h6 class="small fw-bold text-muted">Nhật ký gói tin WebSocket Relay</h6>
                <div id="crdtPacketLog" class="border rounded p-2 bg-light" style="max-height:220px;overflow-y:auto;"></div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Snapshots & Members Sidebar -->
    <div class="col-lg-4">
      <!-- Save Snapshot Card -->
      <div class="card shadow-sm mb-3">
        <div class="card-header bg-white fw-bold">
          <i class="bi bi-clock-history text-primary me-1"></i>Phiên bản (Snapshots)
        </div>
        <div class="card-body">
          <?php if ($canEdit): ?>
            <div class="input-group input-group-sm mb-3">
              <input type="text" id="snapshotLabelInput" class="form-control" placeholder="Nhãn phiên bản (vd: v1.2 sửa bug)" />
              <button type="button" id="saveSnapshotBtn" class="btn btn-success fw-semibold">
                <i class="bi bi-save me-1"></i>Lưu
              </button>
            </div>
          <?php else: ?>
            <div class="alert alert-secondary py-2 small">Bạn đang ở chế độ Chỉ xem (Viewer).</div>
          <?php endif; ?>

          <div id="snapshotListContainer" style="max-height:300px;overflow-y:auto;">
            <?php if (empty($snapshots)): ?>
              <div class="text-muted small">Chưa có Snapshot nào.</div>
            <?php else: ?>
              <?php foreach ($snapshots as $s): ?>
                <div class="border rounded p-2 mb-2 bg-body-tertiary">
                  <div class="d-flex justify-content-between align-items-start gap-2">
                    <div>
                      <div class="fw-semibold small"><?= e($s['version_label']) ?></div>
                      <div class="text-muted" style="font-size:11px;">
                        <?= e($s['author_name']) ?> • <?= (int)$s['char_count'] ?> ký tự • <?= e(formatDate($s['created_at'])) ?>
                      </div>
                    </div>
                    <div class="btn-group btn-group-sm">
                      <a class="btn btn-outline-secondary" target="_blank" href="<?= e(url('rooms/' . $room['room_code'] . '/print?snapshot_id=' . $s['id'])) ?>" title="In phiên bản này">
                        <i class="bi bi-printer"></i>
                      </a>
                      <button type="button" class="btn btn-outline-info btn-diff-snap" data-id="<?= (int)$s['id'] ?>" data-label="<?= e($s['version_label']) ?>" title="So sánh với Editor">
                        <i class="bi bi-file-diff"></i>
                      </button>
                      <?php if ($canEdit): ?>
                        <button type="button" class="btn btn-outline-primary btn-restore-snap" data-id="<?= (int)$s['id'] ?>" title="Khôi phục">
                          <i class="bi bi-arrow-counterclockwise"></i>
                        </button>
                      <?php endif; ?>
                      <?php if (!$isArchivedFlag && ($isOwnerFlag || ((int)$currentUserId > 0 && (int)$s['created_by'] === (int)$currentUserId))): ?>
                        <button type="button" class="btn btn-outline-danger btn-delete-snap" data-id="<?= (int)$s['id'] ?>" title="Xóa Snapshot">
                          <i class="bi bi-trash"></i>
                        </button>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Room Members Card -->
      <div class="card shadow-sm">
        <div class="card-header bg-white fw-bold d-flex justify-content-between align-items-center">
          <span><i class="bi bi-people text-primary me-1"></i>Thành viên phòng (<?= count($members) ?>)</span>
          <?php if ($isOwnerFlag): ?>
            <a href="<?= e(url('rooms/' . $room['room_code'] . '/settings')) ?>" class="small text-decoration-none">+ Mời</a>
          <?php endif; ?>
        </div>
        <ul class="list-group list-group-flush small">
          <?php foreach ($members as $m): ?>
            <li class="list-group-item d-flex justify-content-between align-items-center">
              <div>
                <div class="fw-semibold"><?= e($m['full_name']) ?></div>
                <div class="text-muted" style="font-size:11px;"><?= e($m['email']) ?></div>
              </div>
              <span class="badge text-bg-<?= $m['permission'] === 'owner' ? 'primary' : ($m['permission'] === 'editor' ? 'success' : 'secondary') ?>">
                <?= e($m['permission']) ?>
              </span>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
  </div>
</div>

<!-- Snapshot Diff Modal -->
<div class="modal fade" id="snapshotDiffModal" tabindex="-1">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title fw-bold">
          <i class="bi bi-file-diff text-primary me-2"></i>So sánh phiên bản Snapshot
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="row g-2 align-items-center mb-3 small">
          <div class="col-md-6">
            <strong>Phiên bản gốc (Cũ):</strong> <span id="diffBaseLabel" class="badge text-bg-secondary">-</span>
          </div>
          <div class="col-md-6 d-flex align-items-center gap-2">
            <label for="diffCompareTarget" class="fw-semibold text-nowrap mb-0">So sánh với:</label>
            <select id="diffCompareTarget" class="form-select form-select-sm">
              <option value="editor">Mã nguồn hiện tại trong Editor</option>
            </select>
          </div>
        </div>
        <div id="diffSummaryBar" class="small text-muted mb-2"></div>
        <div class="border rounded overflow-auto" style="max-height: 60vh;">
          <table class="diff-table">
            <tbody id="diffTableBody"></tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>

<?php
$editorConfigJson = json_encode([
    'roomCode' => $room['room_code'],
    'roomTitle' => $room['title'],
    'fileExt' => $room['file_ext'],
    'codemirrorMode' => $room['codemirror_mode'],
    'canEdit' => $canEdit,
    'isOwner' => $isOwnerFlag,
    'isArchived' => $isArchivedFlag,
    'currentUserId' => (int)$currentUserId,
    'displayName' => $displayName,
    'initialCode' => $initialCode,
    'relayWsUrl' => RELAY_WS_URL,
    'wsToken' => $wsToken,
    'baseUrl' => url(''),
    'apiBase' => rtrim(url(''), '/') . '/api',
    'csrfToken' => Auth::csrfToken(),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$crdtJsUrl = e(asset('js/crdt_lseq.js'));
$editorJsUrl = e(asset('js/editor_app.js'));

$extraScriptsHtml = <<<HTML
<script src="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/lib/codemirror.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/mode/python/python.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/mode/javascript/javascript.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/mode/clike/clike.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/mode/sql/sql.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/mode/xml/xml.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/mode/css/css.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/mode/htmlmixed/htmlmixed.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/mode/php/php.min.js"></script>
<script>
window.CODESYNC_EDITOR_CONFIG = {$editorConfigJson};
</script>
<script src="{$crdtJsUrl}"></script>
<script src="{$editorJsUrl}"></script>
HTML;
?>
