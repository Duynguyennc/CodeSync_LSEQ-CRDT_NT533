<?php
$canEdit = in_array($permission, ['owner', 'editor'], true);
$isOwnerFlag = !empty($isOwner);
$isArchivedFlag = !empty($isArchived);
$currentUserId = Auth::id() ?? 0;
$activeFileId = (int)($activeFile['id'] ?? 0);
$activeFileName = (string)($activeFile['name'] ?? ('main' . $room['file_ext']));
$activeFilePathStr = (string)($activeFilePath ?? $activeFileName);
$activeFileExt = (string)($activeFile['file_ext'] ?? $room['file_ext']);
$activeLangSlug = (string)($activeFile['language_slug'] ?? $room['language_slug']);
$activeCmMode = (string)($activeFile['codemirror_mode'] ?? $room['codemirror_mode']);
$activeLangName = (string)($activeFile['language_name'] ?? $room['language_name']);
$activeBadgeColor = (string)($activeFile['badge_color'] ?? $room['badge_color']);

$extraHeadHtml = <<<HTML
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/lib/codemirror.min.css" />
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/theme/material-darker.min.css" />
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/addon/hint/show-hint.min.css" />
HTML;
?>

<div class="container-fluid px-2 px-lg-3 py-3">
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
        <span id="activeLangBadge" class="badge" style="background-color: <?= e($activeBadgeColor) ?>;"><?= e($activeLangName) ?></span>
        <h5 class="mb-0 fw-bold"><?= e($room['title']) ?></h5>
        <code class="bg-light border rounded px-2 py-1 small"><?= e($room['room_code']) ?></code>
        <span class="badge text-bg-<?= $canEdit ? 'primary' : 'secondary' ?>">
          Quyền: <?= e($permission) ?>
        </span>
        <?php if ($isArchivedFlag): ?>
          <span class="badge text-bg-dark">Archived</span>
        <?php endif; ?>
        <span id="wsStatusBadge" class="badge bg-secondary">Đang kết nối...</span>
        <span id="saveStateBadge" class="badge bg-light text-secondary border d-none">Đã lưu</span>
        <span id="pendingOpsBadge" class="badge bg-warning text-dark d-none" title="Số gói tin chờ đồng bộ">0</span>
      </div>

      <div class="d-flex flex-wrap align-items-center gap-2">
        <button type="button" id="runCodeBtn" class="btn btn-success btn-sm fw-semibold" title="Chạy / Biên dịch file đang mở">
          <i class="bi bi-play-fill me-1"></i>Run Code
        </button>

        <button type="button" id="openAiTabBtn" class="btn btn-outline-info btn-sm fw-semibold" title="Mở trợ lý AI (Gemini / Offline Helper)">
          <i class="bi bi-stars me-1"></i>AI
        </button>

        <select id="networkDelaySelect" class="form-select form-select-sm w-auto" title="Giả lập độ trễ mạng phân tán">
          <option value="0">Độ trễ: 0 ms</option>
          <option value="500">Trễ giả lập: 500 ms</option>
          <option value="1500">Trễ giả lập: 1500 ms</option>
        </select>

        <?php if ($canEdit): ?>
          <button type="button" id="toggleOfflineBtn" class="btn btn-outline-warning btn-sm">
            <i class="bi bi-wifi-off me-1"></i>Ngắt mạng
          </button>
          <button type="button" id="importCodeBtn" class="btn btn-outline-primary btn-sm" title="Import 1 file code từ máy (tối đa 512 KB)">
            <i class="bi bi-upload me-1"></i>Import file
          </button>
          <input
            type="file"
            id="importCodeFileInput"
            class="d-none"
            accept=".py,.js,.mjs,.cjs,.ts,.jsx,.tsx,.php,.cpp,.cc,.cxx,.c,.h,.hpp,.sql,.html,.htm,.css,.json,.xml,.md,.txt"
          />
          <input
            type="file"
            id="importFolderInput"
            class="d-none"
            webkitdirectory
            multiple
          />
        <?php endif; ?>

        <div class="btn-group btn-group-sm" role="group" aria-label="Điều chỉnh bố cục IDE">
          <button type="button" id="toggleLeftPaneBtn" class="btn btn-outline-secondary" title="Ẩn/Hiện Explorer">
            <i class="bi bi-layout-sidebar"></i>
          </button>
          <button type="button" id="toggleRightPaneBtn" class="btn btn-outline-secondary" title="Ẩn/Hiện Snapshots &amp; Thành viên">
            <i class="bi bi-layout-sidebar-reverse"></i>
          </button>
          <button type="button" id="resetLayoutBtn" class="btn btn-outline-secondary" title="Đặt lại kích thước bố cục mặc định">
            <i class="bi bi-layout-three-columns"></i>
          </button>
        </div>

        <button type="button" id="copyRoomLinkBtn" class="btn btn-outline-secondary btn-sm">
          <i class="bi bi-link-45deg"></i>
        </button>

        <button type="button" id="downloadCodeBtn" class="btn btn-outline-success btn-sm" title="Tải xuống file đang mở">
          <i class="bi bi-download"></i>
        </button>

        <a href="<?= e(url('rooms/' . $room['room_code'] . '/print')) ?>" target="_blank" class="btn btn-outline-dark btn-sm" title="In mã nguồn">
          <i class="bi bi-printer"></i>
        </a>

        <?php if ($isOwnerFlag): ?>
          <a href="<?= e(url('rooms/' . $room['room_code'] . '/settings')) ?>" class="btn btn-dark btn-sm">
            <i class="bi bi-gear me-1"></i>Cài đặt
          </a>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- 3-Panel Resizable IDE Workspace -->
  <div id="ideWorkspace" class="ide-workspace">
    <!-- Left: VS Code-style Hierarchical Explorer Sidebar -->
    <aside id="ideLeftPane" class="ide-pane ide-pane-left">
      <div class="ide-explorer shadow-sm">
        <div class="ide-explorer-header">
          <span><i class="bi bi-folder2-open me-1 text-info"></i>Explorer</span>
          <?php if ($canEdit): ?>
            <div class="ide-explorer-actions btn-group btn-group-sm">
              <button type="button" id="btnNewFile" class="btn btn-sm" title="Tạo file mới">
                <i class="bi bi-file-earmark-plus"></i>
              </button>
              <button type="button" id="btnNewFolder" class="btn btn-sm" title="Tạo thư mục mới">
                <i class="bi bi-folder-plus"></i>
              </button>
              <button type="button" id="btnImportFolder" class="btn btn-sm" title="Import cả thư mục từ máy (tối đa 60 file)">
                <i class="bi bi-folder-symlink"></i>
              </button>
            </div>
          <?php endif; ?>
        </div>
        <div id="ideTreeContainer" class="ide-tree-container"></div>
        <?php if ($canEdit): ?>
          <div class="px-2 py-1 border-top border-secondary-subtle text-secondary" style="font-size:11px;">
            Đang chọn: <span id="selectedFolderLabel" class="text-info">/ (gốc)</span>
          </div>
        <?php endif; ?>
      </div>
    </aside>

    <div id="resizerLeft" class="ide-resizer ide-resizer-v" role="separator" aria-orientation="vertical" title="Kéo để chỉnh độ rộng Explorer (nhấp đúp để đặt lại)"></div>

    <!-- Center: CodeMirror Editor + Output Console + CRDT Inspector -->
    <section id="ideCenterPane" class="ide-pane ide-pane-center">
      <div id="editorCard" class="card shadow-sm border-0">
        <div class="card-header bg-dark text-light d-flex justify-content-between align-items-center py-2 gap-2">
          <div class="small code-font text-truncate">
            <i class="bi bi-file-earmark-code text-info me-1"></i>
            <span id="activeFileBreadcrumb"><?= e($activeFilePathStr) ?></span>
          </div>
          <div id="onlineMembersList" class="d-flex flex-wrap align-items-center justify-content-end"></div>
        </div>
        <div class="card-body p-0">
          <textarea id="codeEditorArea" class="form-control code-font" rows="18"><?= e($initialCode) ?></textarea>
        </div>
      </div>

      <div id="resizerConsole" class="ide-resizer ide-resizer-h" role="separator" aria-orientation="horizontal" title="Kéo lên/xuống để chỉnh chiều cao Editor &amp; Console (nhấp đúp để đặt lại)"></div>

      <!-- Compiler / Runner Console Panel -->
      <div id="ideConsoleCard" class="ide-console-card shadow-sm">
        <div class="d-flex flex-wrap justify-content-between align-items-center px-3 py-2 border-bottom border-secondary-subtle gap-2" style="background:#1e293b;">
          <div class="d-flex flex-wrap align-items-center gap-2">
            <ul class="nav nav-pills small flex-nowrap" role="tablist">
              <li class="nav-item">
                <button class="nav-link active py-1 px-2 text-light text-nowrap" id="consoleOutTab" data-bs-toggle="pill" data-bs-target="#consoleOutPane" type="button">
                  <i class="bi bi-terminal me-1"></i>Output / Preview
                </button>
              </li>
              <li class="nav-item">
                <button class="nav-link py-1 px-2 text-light text-nowrap" id="consoleInTab" data-bs-toggle="pill" data-bs-target="#consoleInPane" type="button">
                  <i class="bi bi-keyboard me-1"></i>Input (stdin)
                </button>
              </li>
            </ul>
            <span id="runnerEngineBadge" class="badge text-bg-secondary d-none text-nowrap"></span>
            <span id="runnerMetaBadge" class="small text-secondary text-nowrap"></span>
          </div>
          <div class="d-flex align-items-center gap-1 flex-shrink-0">
            <button type="button" id="openPreviewTabBtn" class="btn btn-outline-info btn-sm py-0 px-2 d-none text-nowrap" title="Mở HTML Preview ở tab mới">
              <i class="bi bi-box-arrow-up-right me-1"></i>Mở rộng
            </button>
            <button type="button" id="clearConsoleBtn" class="btn btn-outline-secondary btn-sm py-0 px-2 text-nowrap">Xóa</button>
          </div>
        </div>

        <div class="tab-content">
          <div class="tab-pane fade show active" id="consoleOutPane">
            <pre id="consoleTextOutput" class="ide-console-output text-light"><span class="text-secondary">Nhấn "Run Code" (hoặc Ctrl+Enter) để biên dịch &amp; chạy file đang mở. Hỗ trợ đủ 6 ngôn ngữ: Python, JavaScript, PHP, C++, SQL, HTML/CSS.</span></pre>
            <div id="consoleSqlOutput" class="ide-sql-table-wrap d-none"></div>
            <iframe id="consoleHtmlPreview" class="ide-preview-iframe d-none" sandbox="allow-scripts"></iframe>
            <div id="consolePreviewLogs" class="border-top border-secondary-subtle px-2 py-1 small code-font d-none" style="background:#0b1220;max-height:110px;overflow-y:auto;"></div>
          </div>
          <div class="tab-pane fade p-2" id="consoleInPane">
            <textarea id="consoleStdinInput" class="form-control form-control-sm bg-dark text-light border-secondary code-font" rows="4" placeholder="Nhập dữ liệu đầu vào (stdin) cho C++, Python, PHP hoặc prompt() trong JS..."></textarea>
          </div>
        </div>
      </div>

      <!-- CRDT Distributed Systems Inspector (Collapsed by default) -->
      <div class="card shadow-sm mt-2">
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
    </section>

    <div id="resizerRight" class="ide-resizer ide-resizer-v" role="separator" aria-orientation="vertical" title="Kéo để chỉnh độ rộng cột Snapshots &amp; Thành viên (nhấp đúp để đặt lại)"></div>

    <!-- Right: 2-Tab Panel (Snapshots & Members | AI Assistant) -->
    <aside id="ideRightPane" class="ide-pane ide-pane-right">
      <ul class="nav nav-tabs nav-fill small mb-2" id="rightPaneTabs" role="tablist">
        <li class="nav-item" role="presentation">
          <button class="nav-link active py-1 px-2 fw-semibold" id="paneInfoTab" data-bs-toggle="tab" data-bs-target="#paneInfoBody" type="button" role="tab">
            <i class="bi bi-clock-history me-1"></i>Snapshots
          </button>
        </li>
        <li class="nav-item" role="presentation">
          <button class="nav-link py-1 px-2 fw-semibold" id="paneAiTab" data-bs-toggle="tab" data-bs-target="#paneAiBody" type="button" role="tab">
            <i class="bi bi-stars text-info me-1"></i>AI Assistant
          </button>
        </li>
      </ul>

      <div class="tab-content" id="rightPaneTabContent">
        <div class="tab-pane fade show active" id="paneInfoBody" role="tabpanel">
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

          <div id="snapshotListContainer" style="max-height:320px;overflow-y:auto;">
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
          <span><i class="bi bi-people text-primary me-1"></i>Thành viên (<?= count($members) ?>)</span>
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

        <div class="tab-pane fade" id="paneAiBody" role="tabpanel">
          <div class="card shadow-sm ai-panel-card">
            <div class="card-header bg-dark text-light py-2 px-2 d-flex align-items-center justify-content-between gap-2 overflow-hidden">
              <span class="fw-semibold small text-nowrap"><i class="bi bi-stars text-info me-1"></i>AI Assistant</span>
              <div class="d-flex align-items-center gap-1 min-w-0">
                <span id="aiModeBadge" class="badge text-bg-secondary"><?= GEMINI_API_KEY !== '' ? 'Gemini Ready' : 'Offline Helper' ?></span>
                <button type="button" id="aiClearBtn" class="btn btn-outline-light btn-xs flex-shrink-0" title="Xóa lịch sử chat AI">
                  <i class="bi bi-trash"></i>
                </button>
              </div>
            </div>

            <div class="px-2 pt-2 pb-1 border-bottom bg-white">
              <div class="d-flex flex-wrap gap-1 mb-2">
                <button type="button" class="btn btn-outline-primary btn-sm ai-quick-btn" data-action="explain"><i class="bi bi-lightbulb me-1"></i>Giải thích</button>
                <button type="button" class="btn btn-outline-danger btn-sm ai-quick-btn" data-action="debug"><i class="bi bi-bug me-1"></i>Sửa lỗi</button>
                <button type="button" class="btn btn-outline-success btn-sm ai-quick-btn" data-action="complete"><i class="bi bi-magic me-1"></i>Viết tiếp</button>
                <button type="button" class="btn btn-outline-secondary btn-sm ai-quick-btn" data-action="optimize"><i class="bi bi-speedometer2 me-1"></i>Tối ưu</button>
              </div>
              <div class="d-flex align-items-center justify-content-between gap-2 small pb-1">
                <div id="aiContextInfo" class="text-muted text-truncate" style="font-size:11px;"></div>
                <label class="form-check-label d-flex align-items-center gap-1 text-nowrap mb-0" style="font-size:11px;cursor:pointer;">
                  <input type="checkbox" id="aiIncludeConsoleCheck" class="form-check-input mt-0" checked />
                  Kèm Console
                </label>
              </div>
            </div>

            <div id="aiChatMessages" class="ai-chat-messages"></div>

            <form id="aiChatForm" class="p-2 border-top bg-white">
              <div class="input-group input-group-sm">
                <textarea id="aiPromptInput" class="form-control" rows="1" placeholder="Hỏi về code... (Enter gửi)"></textarea>
                <button type="submit" id="aiSendBtn" class="btn btn-primary fw-semibold px-3" title="Gửi câu hỏi">
                  <i class="bi bi-send-fill"></i>
                </button>
              </div>
            </form>
          </div>
        </div>
      </div>
    </aside>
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
    'fileExt' => $activeFileExt,
    'codemirrorMode' => $activeCmMode,
    'languageSlug' => $activeLangSlug,
    'activeFileId' => $activeFileId,
    'activeFileName' => $activeFileName,
    'activeFilePath' => $activeFilePathStr,
    'roomFiles' => $roomFiles ?? [],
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
    'aiConfigured' => (GEMINI_API_KEY !== ''),
    'aiModel' => GEMINI_MODEL,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$crdtJsUrl = e(asset('js/crdt_lseq.js'));
$runnerJsUrl = e(asset('js/code_runner.js'));
$aiJsUrl = e(asset('js/ai_assistant.js'));
$editorJsUrl = e(asset('js/editor_app.js'));

$extraScriptsHtml = <<<HTML
<script src="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/lib/codemirror.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/codemirror@5.65.16/addon/hint/show-hint.min.js"></script>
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
<script src="{$runnerJsUrl}"></script>
<script src="{$aiJsUrl}"></script>
<script src="{$editorJsUrl}"></script>
HTML;
?>
