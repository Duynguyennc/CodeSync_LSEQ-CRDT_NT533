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
    <form class="modal-content" method="POST" action="<?= e(url('rooms/create')) ?>">
      <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
      <div class="modal-header">
        <h5 class="modal-title fw-bold">Tạo phòng cộng tác mới</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label fw-semibold">Tên phòng / Tên file dự án</label>
          <input type="text" name="title" class="form-control" required placeholder="Ví dụ: Thực hành PHP MVC Tuần 10" />
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold">Ngôn ngữ lập trình</label>
          <select name="language_id" class="form-select">
            <?php foreach ($languages as $lang): ?>
              <option value="<?= (int)$lang['id'] ?>"><?= e($lang['name']) ?> (<?= e($lang['file_ext']) ?>)</option>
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
        <button type="submit" class="btn btn-primary fw-semibold">Tạo &amp; Mở Editor</button>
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
});
</script>
HTML;
?>
