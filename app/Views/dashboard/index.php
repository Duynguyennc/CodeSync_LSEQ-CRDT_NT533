<div class="container py-4">
  <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
    <div>
      <h2 class="fw-bold mb-1">Không gian làm việc của tôi</h2>
      <p class="text-muted mb-0">Quản lý phòng mã nguồn sở hữu, phòng được mời cộng tác và tìm kiếm nhanh qua AJAX.</p>
    </div>
    <button class="btn btn-primary fw-semibold" data-bs-toggle="modal" data-bs-target="#createRoomModal">
      <i class="bi bi-plus-lg me-1"></i>Tạo phòng mới
    </button>
  </div>

  <?php if (!empty($pendingInvitations)): ?>
    <div class="card border-info shadow-sm mb-4">
      <div class="card-header bg-info-subtle text-dark fw-bold d-flex justify-content-between align-items-center">
        <span><i class="bi bi-envelope-exclamation me-2 text-primary"></i>Lời mời tham gia phòng đang chờ (<?= count($pendingInvitations) ?>)</span>
      </div>
      <ul class="list-group list-group-flush">
        <?php foreach ($pendingInvitations as $inv): ?>
          <li class="list-group-item d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
            <div>
              <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                <span class="badge" style="background-color: <?= e($inv['badge_color']) ?>;"><?= e($inv['language_name']) ?></span>
                <strong><?= e($inv['room_title']) ?></strong>
                <code class="small"><?= e($inv['room_code']) ?></code>
                <span class="badge text-bg-<?= $inv['visibility'] === 'public' ? 'success' : 'secondary' ?>"><?= e($inv['visibility']) ?></span>
                <span class="badge text-bg-info text-dark">Quyền: <?= e($inv['permission']) ?></span>
              </div>
              <div class="small text-muted">
                Được mời bởi <strong><?= e($inv['inviter_name']) ?></strong> • Hết hạn: <?= e(formatDate($inv['expires_at'])) ?>
              </div>
            </div>
            <div class="d-flex align-items-center gap-2">
              <a href="<?= e(url('invitations/accept?token=' . urlencode($inv['token']))) ?>" class="btn btn-success btn-sm fw-semibold">
                <i class="bi bi-check-lg me-1"></i>Chấp nhận &amp; Vào phòng
              </a>
              <form method="POST" action="<?= e(url('invitations/' . $inv['id'] . '/decline')) ?>" class="d-inline" onsubmit="return confirm('Từ chối lời mời tham gia phòng này?');">
                <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                <button type="submit" class="btn btn-outline-danger btn-sm">Từ chối</button>
              </form>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <!-- Filter & Search AJAX Bar -->
  <div class="card shadow-sm mb-4">
    <div class="card-body">
      <div class="row g-3 align-items-center">
        <div class="col-md-5">
          <div class="input-group">
            <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
            <input type="text" id="dashSearchInput" class="form-control" value="<?= e($keyword) ?>" placeholder="Tìm tên phòng hoặc mã phòng..." />
          </div>
        </div>
        <div class="col-md-3">
          <select id="dashLangFilter" class="form-select">
            <option value="">-- Tất cả ngôn ngữ --</option>
            <?php foreach ($languages as $lang): ?>
              <option value="<?= (int)$lang['id'] ?>" <?= (int)$selectedLanguageId === (int)$lang['id'] ? 'selected' : '' ?>>
                <?= e($lang['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-4">
          <div class="btn-group w-100" role="group" id="dashScopeGroup">
            <button type="button" class="btn btn-outline-primary <?= $scope === 'all' ? 'active' : '' ?>" data-scope="all">Tất cả</button>
            <button type="button" class="btn btn-outline-primary <?= $scope === 'owned' ? 'active' : '' ?>" data-scope="owned">Tôi tạo</button>
            <button type="button" class="btn btn-outline-primary <?= $scope === 'shared' ? 'active' : '' ?>" data-scope="shared">Được mời</button>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Rooms Grid -->
  <div id="dashRoomsGrid" class="row g-4">
    <?php if (empty($rooms)): ?>
      <div class="col-12">
        <div class="alert alert-info mb-0">Bạn chưa tham gia phòng nào khớp bộ lọc. Hãy nhấn <strong>Tạo phòng mới</strong> để bắt đầu!</div>
      </div>
    <?php else: ?>
      <?php foreach ($rooms as $r): ?>
        <div class="col-md-6 col-lg-4">
          <div class="card card-room h-100">
            <div class="card-body d-flex flex-column">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="badge" style="background-color: <?= e($r['badge_color']) ?>;"><?= e($r['language_name']) ?></span>
                <div class="d-flex gap-1 align-items-center">
                  <span class="badge text-bg-<?= $r['visibility'] === 'public' ? 'success' : 'secondary' ?>">
                    <?= $r['visibility'] === 'public' ? 'Public' : 'Private' ?>
                  </span>
                  <span class="badge text-bg-info text-dark"><?= e($r['my_permission']) ?></span>
                </div>
              </div>
              <h5 class="card-title fw-bold mb-1"><?= e($r['title']) ?></h5>
              <div class="small text-muted mb-2">Mã phòng: <code><?= e($r['room_code']) ?></code></div>
              <p class="card-text text-muted small flex-grow-1"><?= e($r['description'] ?: 'Không có mô tả.') ?></p>
              <div class="d-flex justify-content-between small text-muted pt-2 border-top">
                <span><i class="bi bi-people me-1"></i><?= (int)$r['member_count'] ?> TV</span>
                <span><i class="bi bi-clock-history me-1"></i><?= (int)$r['snapshot_count'] ?> Snapshot</span>
              </div>
            </div>
            <div class="card-footer bg-white border-top-0 pb-3 d-flex gap-2">
              <a href="<?= e(url('rooms/' . $r['room_code'])) ?>" class="btn btn-primary btn-sm flex-grow-1">
                <i class="bi bi-code-slash me-1"></i>Mở Editor
              </a>
              <a href="<?= e(url('rooms/' . $r['room_code'] . '/print')) ?>" target="_blank" class="btn btn-outline-secondary btn-sm" title="In mã nguồn">
                <i class="bi bi-printer"></i>
              </a>
              <?php if ($r['my_permission'] === 'owner' || Auth::isAdmin()): ?>
                <a href="<?= e(url('rooms/' . $r['room_code'] . '/settings')) ?>" class="btn btn-outline-dark btn-sm" title="Cài đặt & Mời thành viên">
                  <i class="bi bi-gear"></i>
                </a>
              <?php endif; ?>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</div>

<!-- Modal Create Room -->
<div class="modal fade" id="createRoomModal" tabindex="-1">
  <div class="modal-dialog">
    <form class="modal-content" method="POST" action="<?= e(url('rooms/create')) ?>" enctype="multipart/form-data">
      <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
      <div class="modal-header">
        <h5 class="modal-title fw-bold">Tạo phòng cộng tác mới</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label fw-semibold d-block">Import mã nguồn có sẵn <span class="text-muted fw-normal">(tùy chọn)</span></label>
          <div class="btn-group btn-group-sm w-100 mb-2" role="group" aria-label="Chế độ import">
            <input type="radio" class="btn-check" name="import_mode_ui" id="importModeFile" value="file" autocomplete="off" checked />
            <label class="btn btn-outline-primary" for="importModeFile"><i class="bi bi-file-earmark-code me-1"></i>Import 1 file</label>

            <input type="radio" class="btn-check" name="import_mode_ui" id="importModeFolder" value="folder" autocomplete="off" />
            <label class="btn btn-outline-primary" for="importModeFolder"><i class="bi bi-folder-symlink me-1"></i>Import cả thư mục</label>
          </div>

          <div id="createRoomSingleFileWrap">
            <input
              type="file"
              id="createRoomFileInput"
              name="source_file"
              class="form-control form-control-sm"
              accept=".py,.js,.mjs,.cjs,.ts,.jsx,.tsx,.php,.cpp,.cc,.cxx,.c,.h,.hpp,.sql,.html,.htm,.css,.json,.xml,.md,.txt"
            />
            <div class="form-text">Tối đa 512 KB (UTF-8). Hệ thống tự điền tên phòng và chọn ngôn ngữ theo đuôi file.</div>
          </div>

          <div id="createRoomFolderWrap" class="d-none">
            <input
              type="file"
              id="createRoomFolderInput"
              class="form-control form-control-sm"
              webkitdirectory
              directory
              multiple
            />
            <input type="hidden" id="createRoomFolderPayload" name="folder_files_json" value="" />
            <div id="createRoomFolderStatus" class="form-text">Tối đa 60 file (512 KB/file, UTF-8). Tự bỏ qua <code>node_modules</code>, <code>.git</code>, <code>__pycache__</code>, <code>vendor</code>, <code>dist</code>, <code>build</code>...</div>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="createRoomTitleInput">Tên phòng / Tên file dự án</label>
          <input type="text" id="createRoomTitleInput" name="title" class="form-control" required placeholder="Ví dụ: Thực hành PHP MVC Tuần 10" />
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="createRoomLangSelect">Ngôn ngữ lập trình</label>
          <select id="createRoomLangSelect" name="language_id" class="form-select">
            <?php foreach ($languages as $lang): ?>
              <option value="<?= (int)$lang['id'] ?>" data-ext="<?= e(strtolower($lang['file_ext'])) ?>"><?= e($lang['name']) ?> (<?= e($lang['file_ext']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold">Chế độ hiển thị</label>
          <select name="visibility" class="form-select">
            <option value="private">Riêng tư (Chỉ thành viên được mời)</option>
            <option value="public">Công khai (Khách xem được, thành viên được mời có thể sửa)</option>
          </select>
        </div>
        <div class="mb-0">
          <label class="form-label fw-semibold">Mô tả ngắn</label>
          <textarea name="description" class="form-control" rows="2" placeholder="Ghi chú nội dung làm việc nhóm..."></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
        <button type="submit" id="createRoomSubmitBtn" class="btn btn-primary fw-semibold">Tạo &amp; Mở Editor</button>
      </div>
    </form>
  </div>
</div>

<?php
$baseUrlJs = json_encode(url(''), JSON_UNESCAPED_SLASHES);
$isAdminJs = Auth::isAdmin() ? 'true' : 'false';
$extraScriptsHtml = <<<HTML
<script>
$(function () {
  var baseUrl = {$baseUrlJs};
  var isAdmin = {$isAdminJs};
  var currentScope = $('#dashScopeGroup .active').data('scope') || 'all';
  var timer = null;

  function escapeHtml(str) {
    return String(str || '').replace(/[&<>"']/g, function (m) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
    });
  }

  function fetchRooms() {
    $.getJSON(baseUrl + 'api/rooms/search', {
      scope: currentScope,
      q: $('#dashSearchInput').val().trim(),
      language_id: $('#dashLangFilter').val()
    }, function (res) {
      if (!res.ok) return;
      var \$grid = $('#dashRoomsGrid');
      if (!res.rooms.length) {
        \$grid.html('<div class="col-12"><div class="alert alert-info mb-0">Không tìm thấy phòng phù hợp.</div></div>');
        return;
      }
      var html = res.rooms.map(function (r) {
        var settingsBtn = (r.my_permission === 'owner' || isAdmin)
          ? '<a href="' + baseUrl + 'rooms/' + encodeURIComponent(r.room_code) + '/settings" class="btn btn-outline-dark btn-sm"><i class="bi bi-gear"></i></a>'
          : '';
        return '<div class="col-md-6 col-lg-4">'
          + '<div class="card card-room h-100">'
          + '  <div class="card-body d-flex flex-column">'
          + '    <div class="d-flex justify-content-between align-items-center mb-2">'
          + '      <span class="badge" style="background-color:' + escapeHtml(r.badge_color) + '">' + escapeHtml(r.language_name) + '</span>'
          + '      <div class="d-flex gap-1 align-items-center">'
          + '        <span class="badge text-bg-' + (r.visibility === 'public' ? 'success' : 'secondary') + '">' + (r.visibility === 'public' ? 'Public' : 'Private') + '</span>'
          + '        <span class="badge text-bg-info text-dark">' + escapeHtml(r.my_permission) + '</span>'
          + '      </div>'
          + '    </div>'
          + '    <h5 class="card-title fw-bold mb-1">' + escapeHtml(r.title) + '</h5>'
          + '    <div class="small text-muted mb-2">Mã phòng: <code>' + escapeHtml(r.room_code) + '</code></div>'
          + '    <p class="card-text text-muted small flex-grow-1">' + escapeHtml(r.description || 'Không có mô tả.') + '</p>'
          + '    <div class="d-flex justify-content-between small text-muted pt-2 border-top">'
          + '      <span><i class="bi bi-people me-1"></i>' + (r.member_count || 0) + ' TV</span>'
          + '      <span><i class="bi bi-clock-history me-1"></i>' + (r.snapshot_count || 0) + ' Snapshot</span>'
          + '    </div>'
          + '  </div>'
          + '  <div class="card-footer bg-white border-top-0 pb-3 d-flex gap-2">'
          + '    <a href="' + baseUrl + 'rooms/' + encodeURIComponent(r.room_code) + '" class="btn btn-primary btn-sm flex-grow-1"><i class="bi bi-code-slash me-1"></i>Mở Editor</a>'
          + '    <a href="' + baseUrl + 'rooms/' + encodeURIComponent(r.room_code) + '/print" target="_blank" class="btn btn-outline-secondary btn-sm"><i class="bi bi-printer"></i></a>'
          +      settingsBtn
          + '  </div>'
          + '</div>'
          + '</div>';
      }).join('');
      \$grid.html(html);
    });
  }

  $('#dashSearchInput').on('input', function () {
    clearTimeout(timer);
    timer = setTimeout(fetchRooms, 220);
  });
  $('#dashLangFilter').on('change', fetchRooms);
  $('#dashScopeGroup button').on('click', function () {
    $('#dashScopeGroup button').removeClass('active');
    $(this).addClass('active');
    currentScope = $(this).data('scope');
    fetchRooms();
  });

  // Auto-fill title & detect language when importing a single source file or folder in Create Room modal
  var autoFilledTitle = '';
  var SKIP_DIRS = new Set(['node_modules', '.git', '__pycache__', 'vendor', 'dist', 'build', '.vscode', '.idea', '.next']);
  var MAX_IMPORT_BYTES = 512 * 1024;
  var MAX_FOLDER_FILES = 60;
  var MAX_FOLDER_JSON_BYTES = 5.5 * 1024 * 1024;
  var defaultFolderHintHtml = 'Tối đa 60 file (512 KB/file, UTF-8). Tự bỏ qua <code>node_modules</code>, <code>.git</code>, <code>__pycache__</code>, <code>vendor</code>, <code>dist</code>, <code>build</code>...';
  var extAliasMap = {
    '.htm': '.html',
    '.css': '.html',
    '.c': '.cpp',
    '.cc': '.cpp',
    '.cxx': '.cpp',
    '.h': '.cpp',
    '.hpp': '.cpp',
    '.ts': '.js',
    '.mjs': '.js',
    '.cjs': '.js',
    '.jsx': '.js',
    '.tsx': '.js'
  };

  function matchLangOptionByFilename(filename) {
    var dotIdx = filename.lastIndexOf('.');
    if (dotIdx === -1) return '';
    var ext = filename.slice(dotIdx).toLowerCase();
    var mappedExt = extAliasMap[ext] || ext;
    var matchedVal = '';
    $('#createRoomLangSelect option').each(function () {
      var optExt = String($(this).data('ext') || '').toLowerCase();
      if (optExt === ext || optExt === mappedExt) {
        matchedVal = $(this).val();
        return false;
      }
    });
    return matchedVal;
  }

  function resetFolderImportState() {
    $('#createRoomFolderInput').val('');
    $('#createRoomFolderPayload').val('');
    $('#createRoomFolderStatus').removeClass('text-success text-warning text-danger').html(defaultFolderHintHtml);
    $('#createRoomSubmitBtn').prop('disabled', false).text('Tạo & Mở Editor');
  }

  function resetSingleFileImportState() {
    $('#createRoomFileInput').val('');
  }

  $('input[name="import_mode_ui"]').on('change', function () {
    var mode = $(this).val();
    if (mode === 'folder') {
      $('#createRoomSingleFileWrap').addClass('d-none');
      $('#createRoomFolderWrap').removeClass('d-none');
      resetSingleFileImportState();
    } else {
      $('#createRoomFolderWrap').addClass('d-none');
      $('#createRoomSingleFileWrap').removeClass('d-none');
      resetFolderImportState();
    }
  });

  $('#createRoomModal').on('hidden.bs.modal', function () {
    resetSingleFileImportState();
    resetFolderImportState();
    $('#importModeFile').prop('checked', true);
    $('#createRoomFolderWrap').addClass('d-none');
    $('#createRoomSingleFileWrap').removeClass('d-none');
  });

  $('#createRoomFileInput').on('change', function () {
    var file = this.files && this.files[0];
    if (!file) return;
    if (file.size > MAX_IMPORT_BYTES) {
      alert('File quá lớn (tối đa 512 KB). Vui lòng chọn file mã nguồn nhỏ hơn.');
      this.value = '';
      return;
    }

    var \$title = $('#createRoomTitleInput');
    var currentTitle = \$title.val().trim();
    if (!currentTitle || currentTitle === autoFilledTitle) {
      \$title.val(file.name);
      autoFilledTitle = file.name;
    }

    var matchedVal = matchLangOptionByFilename(file.name);
    if (matchedVal) {
      $('#createRoomLangSelect').val(matchedVal);
    }
  });

  $('#createRoomFolderInput').on('change', async function () {
    var rawList = Array.from(this.files || []);
    var \$payload = $('#createRoomFolderPayload');
    var \$status = $('#createRoomFolderStatus');
    var \$submit = $('#createRoomSubmitBtn');
    \$payload.val('');
    if (!rawList.length) {
      \$status.removeClass('text-success text-warning text-danger').html(defaultFolderHintHtml);
      return;
    }

    \$submit.prop('disabled', true).text('Đang đọc thư mục...');
    \$status.removeClass('text-success text-warning text-danger').text('Đang lọc file mã nguồn hợp lệ...');

    try {
      var payloadFiles = [];
      var skipped = 0;
      var rootFolderName = '';
      var totalJsonBytes = 2; // []
      var langCounts = {};
      var decoder = new TextDecoder('utf-8', { fatal: true });

      for (var i = 0; i < rawList.length; i++) {
        var file = rawList[i];
        var rel = String(file.webkitRelativePath || file.name).replace(/\\\\/g, '/');
        var parts = rel.split('/').filter(Boolean);
        if (!rootFolderName && parts.length > 1) {
          rootFolderName = parts[0];
        }
        if (parts.some(function (p, idx) { return idx < parts.length - 1 && SKIP_DIRS.has(p.toLowerCase()); })) {
          skipped += 1;
          continue;
        }
        if (file.size > MAX_IMPORT_BYTES) {
          skipped += 1;
          continue;
        }
        try {
          var buf = await file.arrayBuffer();
          var bytes = new Uint8Array(buf);
          var hasNull = false;
          for (var j = 0; j < bytes.length; j++) {
            if (bytes[j] === 0) {
              hasNull = true;
              break;
            }
          }
          if (hasNull) {
            skipped += 1;
            continue;
          }
          var text = decoder.decode(bytes);
          if (text.charCodeAt(0) === 0xFEFF) text = text.slice(1);
          text = text.replace(/\\r\\n/g, '\\n').replace(/\\r/g, '\\n');

          var entry = { path: rel, content: text };
          var entrySize = JSON.stringify(entry).length + 1;
          if (totalJsonBytes + entrySize > MAX_FOLDER_JSON_BYTES) {
            skipped += 1;
            continue;
          }
          payloadFiles.push(entry);
          totalJsonBytes += entrySize;

          var langVal = matchLangOptionByFilename(file.name);
          if (langVal) {
            langCounts[langVal] = (langCounts[langVal] || 0) + 1;
          }
        } catch (_) {
          skipped += 1;
        }
        if (payloadFiles.length >= MAX_FOLDER_FILES) {
          skipped += (rawList.length - i - 1);
          break;
        }
      }

      if (!payloadFiles.length) {
        \$payload.val('');
        \$status.removeClass('text-success').addClass('text-warning')
          .text('Không có file mã nguồn văn bản (UTF-8) hợp lệ nào trong thư mục đã chọn (đã bỏ qua ' + skipped + ' mục).');
        return;
      }

      \$payload.val(JSON.stringify(payloadFiles));

      if (rootFolderName) {
        var \$title = $('#createRoomTitleInput');
        var currentTitle = \$title.val().trim();
        if (!currentTitle || currentTitle === autoFilledTitle) {
          \$title.val(rootFolderName);
          autoFilledTitle = rootFolderName;
        }
      }

      var topLang = '';
      var topCount = 0;
      Object.keys(langCounts).forEach(function (k) {
        if (langCounts[k] > topCount) {
          topCount = langCounts[k];
          topLang = k;
        }
      });
      if (topLang) {
        $('#createRoomLangSelect').val(topLang);
      }

      var folderLabel = rootFolderName ? (' "' + rootFolderName + '"') : '';
      \$status.removeClass('text-warning text-danger').addClass('text-success')
        .text('Đã chọn thư mục' + folderLabel + ': ' + payloadFiles.length + ' file hợp lệ'
          + (skipped > 0 ? ' (bỏ qua ' + skipped + ' mục rác/nhị phân/vượt giới hạn).' : '.'));
    } catch (err) {
      \$payload.val('');
      \$status.removeClass('text-success').addClass('text-danger')
        .text('Không thể đọc thư mục đã chọn. Vui lòng thử lại.');
    } finally {
      \$submit.prop('disabled', false).text('Tạo & Mở Editor');
    }
  });
});
</script>
HTML;
?>
