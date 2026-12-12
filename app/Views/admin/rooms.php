<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="fw-bold mb-0">Quản lý Phòng cộng tác</h4>
</div>

<div class="card border-0 shadow-sm mb-3">
  <div class="card-body">
    <form class="row g-2" method="GET" action="<?= e(url('admin/rooms')) ?>">
      <div class="col-md-5">
        <input type="text" id="adminRoomSearchInput" name="q" class="form-control form-control-sm" value="<?= e($keyword) ?>" placeholder="Tìm tên phòng, mã phòng, chủ phòng (AJAX)..." />
      </div>
      <div class="col-md-3">
        <select id="adminRoomLangFilter" name="language_id" class="form-select form-select-sm">
          <option value="">-- Tất cả ngôn ngữ --</option>
          <?php foreach ($languages as $lang): ?>
            <option value="<?= (int)$lang['id'] ?>" <?= (int)$selectedLanguageId === (int)$lang['id'] ? 'selected' : '' ?>><?= e($lang['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <select id="adminRoomStatusFilter" name="status" class="form-select form-select-sm">
          <option value="">-- Trạng thái --</option>
          <option value="active" <?= $selectedStatus === 'active' ? 'selected' : '' ?>>Active</option>
          <option value="archived" <?= $selectedStatus === 'archived' ? 'selected' : '' ?>>Archived</option>
        </select>
      </div>
      <div class="col-md-2">
        <button type="submit" class="btn btn-outline-primary btn-sm w-100">Tìm kiếm</button>
      </div>
    </form>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>Mã phòng</th>
          <th>Tiêu đề</th>
          <th>Ngôn ngữ</th>
          <th>Chủ phòng</th>
          <th>Chế độ</th>
          <th>Trạng thái</th>
          <th class="text-end">Thao tác</th>
        </tr>
      </thead>
      <tbody id="adminRoomsTableBody">
        <?php if (empty($rooms)): ?>
          <tr><td colspan="7" class="text-center text-muted py-4">Không tìm thấy phòng nào.</td></tr>
        <?php else: ?>
          <?php foreach ($rooms as $r): ?>
            <tr>
              <td><code><?= e($r['room_code']) ?></code></td>
              <td class="fw-semibold">
                <a href="<?= e(url('rooms/' . $r['room_code'])) ?>" class="text-decoration-none"><?= e($r['title']) ?></a>
              </td>
              <td><span class="badge" style="background-color:<?= e($r['badge_color']) ?>;"><?= e($r['language_name']) ?></span></td>
              <td><?= e($r['owner_name']) ?></td>
              <td><span class="badge text-bg-<?= $r['visibility'] === 'public' ? 'success' : 'secondary' ?>"><?= e($r['visibility']) ?></span></td>
              <td><span class="badge text-bg-<?= $r['status'] === 'active' ? 'info' : 'dark' ?>"><?= e($r['status']) ?></span></td>
              <td class="text-end">
                <form method="POST" action="<?= e(url('admin/rooms/' . $r['id'] . '/toggle')) ?>" class="d-inline">
                  <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                  <button type="submit" class="btn btn-outline-warning btn-sm">
                    <?= $r['status'] === 'active' ? 'Lưu trữ' : 'Kích hoạt' ?>
                  </button>
                </form>
                <form method="POST" action="<?= e(url('admin/rooms/' . $r['id'] . '/delete')) ?>" class="d-inline" onsubmit="return confirm('Xóa phòng này?');">
                  <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                  <button type="submit" class="btn btn-outline-danger btn-sm">Xóa</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div id="adminRoomsPagination" class="mt-3">
  <?= renderPagination($pagination ?? ['total_pages' => 1, 'page' => 1], 'admin/rooms', ['q' => $keyword, 'language_id' => $selectedLanguageId ?? '', 'status' => $selectedStatus]) ?>
</div>

<?php
$baseUrlJs = json_encode(url(''), JSON_UNESCAPED_SLASHES);
$csrfJs = json_encode(Auth::csrfToken());
$extraScriptsHtml = <<<HTML
<script>
$(function () {
  var baseUrl = {$baseUrlJs};
  var csrfToken = {$csrfJs};
  var timer = null;

  function escapeHtml(s) {
    return String(s || '').replace(/[&<>"']/g, function (m) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
    });
  }

  function renderPagination(meta) {
    var \$pag = $('#adminRoomsPagination');
    if (!meta || meta.total_pages <= 1) {
      \$pag.empty();
      return;
    }
    var html = '<nav aria-label="Phân trang"><ul class="pagination pagination-sm justify-content-center mb-0">';
    for (var p = 1; p <= meta.total_pages; p++) {
      html += '<li class="page-item' + (p === meta.page ? ' active' : '') + '">'
        + '<button type="button" class="page-link admin-room-page-btn" data-page="' + p + '">' + p + '</button></li>';
    }
    html += '</ul></nav>';
    \$pag.html(html);
  }

  function loadRooms(page) {
    $.getJSON(baseUrl + 'api/admin/rooms', {
      q: $('#adminRoomSearchInput').val().trim(),
      language_id: $('#adminRoomLangFilter').val(),
      status: $('#adminRoomStatusFilter').val(),
      page: page || 1
    }, function (res) {
      if (!res.ok) return;
      var \$tbody = $('#adminRoomsTableBody');
      if (!res.rooms.length) {
        \$tbody.html('<tr><td colspan="7" class="text-center text-muted py-4">Không tìm thấy phòng nào.</td></tr>');
        renderPagination(res.pagination);
        return;
      }
      var rows = res.rooms.map(function (r) {
        var toggleText = r.status === 'active' ? 'Lưu trữ' : 'Kích hoạt';
        return '<tr>'
          + '<td><code>' + escapeHtml(r.room_code) + '</code></td>'
          + '<td class="fw-semibold"><a href="' + baseUrl + 'rooms/' + encodeURIComponent(r.room_code) + '" class="text-decoration-none">' + escapeHtml(r.title) + '</a></td>'
          + '<td><span class="badge" style="background-color:' + escapeHtml(r.badge_color) + ';">' + escapeHtml(r.language_name) + '</span></td>'
          + '<td>' + escapeHtml(r.owner_name) + '</td>'
          + '<td><span class="badge text-bg-' + (r.visibility === 'public' ? 'success' : 'secondary') + '">' + escapeHtml(r.visibility) + '</span></td>'
          + '<td><span class="badge text-bg-' + (r.status === 'active' ? 'info' : 'dark') + '">' + escapeHtml(r.status) + '</span></td>'
          + '<td class="text-end">'
          + '<form method="POST" action="' + baseUrl + 'admin/rooms/' + Number(r.id) + '/toggle" class="d-inline me-1">'
          + '<input type="hidden" name="_csrf" value="' + escapeHtml(csrfToken) + '" />'
          + '<button type="submit" class="btn btn-outline-warning btn-sm">' + toggleText + '</button></form>'
          + '<form method="POST" action="' + baseUrl + 'admin/rooms/' + Number(r.id) + '/delete" class="d-inline" onsubmit="return confirm(\\'Xóa phòng này?\\');">'
          + '<input type="hidden" name="_csrf" value="' + escapeHtml(csrfToken) + '" />'
          + '<button type="submit" class="btn btn-outline-danger btn-sm">Xóa</button></form>'
          + '</td></tr>';
      }).join('');
      \$tbody.html(rows);
      renderPagination(res.pagination);
    });
  }

  $('#adminRoomSearchInput').on('input', function () {
    clearTimeout(timer);
    timer = setTimeout(function () { loadRooms(1); }, 220);
  });
  $('#adminRoomLangFilter, #adminRoomStatusFilter').on('change', function () { loadRooms(1); });
  $(document).on('click', '.admin-room-page-btn', function () {
    loadRooms($(this).data('page'));
  });
});
</script>
HTML;
?>
