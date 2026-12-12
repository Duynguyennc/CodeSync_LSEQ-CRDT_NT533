<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="fw-bold mb-0">Quản lý Người dùng</h4>
  <button class="btn btn-primary btn-sm fw-semibold" data-bs-toggle="modal" data-bs-target="#createUserModal">
    <i class="bi bi-person-plus me-1"></i>Thêm tài khoản
  </button>
</div>

<div class="card border-0 shadow-sm mb-3">
  <div class="card-body">
    <form class="row g-2" method="GET" action="<?= e(url('admin/users')) ?>">
      <div class="col-md-4">
        <input type="text" id="adminUserSearchInput" name="q" class="form-control form-control-sm" value="<?= e($keyword) ?>" placeholder="Tìm tên hoặc email (AJAX)..." />
      </div>
      <div class="col-md-3">
        <select id="adminUserRoleFilter" name="role_id" class="form-select form-select-sm">
          <option value="">-- Tất cả vai trò --</option>
          <option value="1" <?= (int)($selectedRoleId ?? 0) === 1 ? 'selected' : '' ?>>Admin</option>
          <option value="2" <?= (int)($selectedRoleId ?? 0) === 2 ? 'selected' : '' ?>>User</option>
        </select>
      </div>
      <div class="col-md-3">
        <select id="adminUserStatusFilter" name="status" class="form-select form-select-sm">
          <option value="">-- Tất cả trạng thái --</option>
          <option value="active" <?= $selectedStatus === 'active' ? 'selected' : '' ?>>Active</option>
          <option value="locked" <?= $selectedStatus === 'locked' ? 'selected' : '' ?>>Locked</option>
        </select>
      </div>
      <div class="col-md-2">
        <button type="submit" class="btn btn-outline-primary btn-sm w-100">Lọc</button>
      </div>
    </form>
  </div>
</div>

<div class="card border-0 shadow-sm">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 small">
      <thead class="table-light">
        <tr>
          <th>ID</th>
          <th>Họ và tên</th>
          <th>Email</th>
          <th>Vai trò</th>
          <th>Số phòng tạo</th>
          <th>Trạng thái</th>
          <th class="text-end">Thao tác</th>
        </tr>
      </thead>
      <tbody id="adminUsersTableBody">
        <?php if (empty($users)): ?>
          <tr><td colspan="7" class="text-center text-muted py-4">Không tìm thấy người dùng nào.</td></tr>
        <?php else: ?>
          <?php foreach ($users as $u): ?>
            <tr>
              <td>#<?= (int)$u['id'] ?></td>
              <td class="fw-semibold"><?= e($u['full_name']) ?></td>
              <td><?= e($u['email']) ?></td>
              <td>
                <form method="POST" action="<?= e(url('admin/users/' . $u['id'] . '/role')) ?>" class="d-inline">
                  <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                  <select name="role_id" class="form-select form-select-sm w-auto d-inline" onchange="this.form.submit()" <?= (int)$u['id'] === Auth::id() ? 'disabled' : '' ?>>
                    <option value="2" <?= (int)$u['role_id'] === 2 ? 'selected' : '' ?>>user</option>
                    <option value="1" <?= (int)$u['role_id'] === 1 ? 'selected' : '' ?>>admin</option>
                  </select>
                </form>
              </td>
              <td><?= (int)$u['owned_rooms_count'] ?></td>
              <td>
                <span class="badge text-bg-<?= $u['status'] === 'active' ? 'success' : 'danger' ?>"><?= e($u['status']) ?></span>
              </td>
              <td class="text-end">
                <?php if ((int)$u['id'] !== Auth::id()): ?>
                  <form method="POST" action="<?= e(url('admin/users/' . $u['id'] . '/toggle')) ?>" class="d-inline">
                    <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                    <button type="submit" class="btn btn-outline-warning btn-sm">
                      <?= $u['status'] === 'active' ? 'Khóa' : 'Mở' ?>
                    </button>
                  </form>
                  <form method="POST" action="<?= e(url('admin/users/' . $u['id'] . '/delete')) ?>" class="d-inline" onsubmit="return confirm('Xóa tài khoản này?');">
                    <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                    <button type="submit" class="btn btn-outline-danger btn-sm">Xóa</button>
                  </form>
                <?php else: ?>
                  <span class="text-muted">Đang đăng nhập</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div id="adminUsersPagination" class="mt-3">
  <?= renderPagination($pagination ?? ['total_pages' => 1, 'page' => 1], 'admin/users', ['q' => $keyword, 'role_id' => $selectedRoleId ?? '', 'status' => $selectedStatus]) ?>
</div>

<!-- Create User Modal -->
<div class="modal fade" id="createUserModal" tabindex="-1">
  <div class="modal-dialog">
    <form class="modal-content" method="POST" action="<?= e(url('admin/users/create')) ?>">
      <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
      <div class="modal-header">
        <h5 class="modal-title fw-bold">Thêm tài khoản mới</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label fw-semibold">Họ và tên</label>
          <input type="text" name="full_name" class="form-control" required />
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold">Email</label>
          <input type="email" name="email" class="form-control" required />
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold">Mật khẩu mặc định</label>
          <input type="text" name="password" class="form-control" value="123456" required />
        </div>
        <div class="mb-0">
          <label class="form-label fw-semibold">Vai trò</label>
          <select name="role_id" class="form-select">
            <option value="2">User</option>
            <option value="1">Admin</option>
          </select>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
        <button type="submit" class="btn btn-primary">Tạo tài khoản</button>
      </div>
    </form>
  </div>
</div>

<?php
$baseUrlJs = json_encode(url(''), JSON_UNESCAPED_SLASHES);
$csrfJs = json_encode(Auth::csrfToken());
$currentUid = (int)Auth::id();
$extraScriptsHtml = <<<HTML
<script>
$(function () {
  var baseUrl = {$baseUrlJs};
  var csrfToken = {$csrfJs};
  var currentUid = {$currentUid};
  var timer = null;

  function escapeHtml(s) {
    return String(s || '').replace(/[&<>"']/g, function (m) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
    });
  }

  function renderPagination(meta) {
    var \$pag = $('#adminUsersPagination');
    if (!meta || meta.total_pages <= 1) {
      \$pag.empty();
      return;
    }
    var html = '<nav aria-label="Phân trang"><ul class="pagination pagination-sm justify-content-center mb-0">';
    for (var p = 1; p <= meta.total_pages; p++) {
      html += '<li class="page-item' + (p === meta.page ? ' active' : '') + '">'
        + '<button type="button" class="page-link admin-user-page-btn" data-page="' + p + '">' + p + '</button></li>';
    }
    html += '</ul></nav>';
    \$pag.html(html);
  }

  function loadUsers(page) {
    $.getJSON(baseUrl + 'api/admin/users', {
      q: $('#adminUserSearchInput').val().trim(),
      role_id: $('#adminUserRoleFilter').val(),
      status: $('#adminUserStatusFilter').val(),
      page: page || 1
    }, function (res) {
      if (!res.ok) return;
      var \$tbody = $('#adminUsersTableBody');
      if (!res.users.length) {
        \$tbody.html('<tr><td colspan="7" class="text-center text-muted py-4">Không tìm thấy người dùng nào.</td></tr>');
        renderPagination(res.pagination);
        return;
      }
      var rows = res.users.map(function (u) {
        var isSelf = Number(u.id) === currentUid;
        var actions = isSelf
          ? '<span class="text-muted">Đang đăng nhập</span>'
          : '<form method="POST" action="' + baseUrl + 'admin/users/' + u.id + '/toggle" class="d-inline me-1">'
            + '<input type="hidden" name="_csrf" value="' + escapeHtml(csrfToken) + '" />'
            + '<button type="submit" class="btn btn-outline-warning btn-sm">' + (u.status === 'active' ? 'Khóa' : 'Mở') + '</button></form>'
            + '<form method="POST" action="' + baseUrl + 'admin/users/' + u.id + '/delete" class="d-inline" onsubmit="return confirm(\\'Xóa tài khoản này?\\');">'
            + '<input type="hidden" name="_csrf" value="' + escapeHtml(csrfToken) + '" />'
            + '<button type="submit" class="btn btn-outline-danger btn-sm">Xóa</button></form>';

        return '<tr>'
          + '<td>#' + Number(u.id) + '</td>'
          + '<td class="fw-semibold">' + escapeHtml(u.full_name) + '</td>'
          + '<td>' + escapeHtml(u.email) + '</td>'
          + '<td><form method="POST" action="' + baseUrl + 'admin/users/' + u.id + '/role" class="d-inline">'
          + '<input type="hidden" name="_csrf" value="' + escapeHtml(csrfToken) + '" />'
          + '<select name="role_id" class="form-select form-select-sm w-auto d-inline" onchange="this.form.submit()"' + (isSelf ? ' disabled' : '') + '>'
          + '<option value="2"' + (Number(u.role_id) === 2 ? ' selected' : '') + '>user</option>'
          + '<option value="1"' + (Number(u.role_id) === 1 ? ' selected' : '') + '>admin</option>'
          + '</select></form></td>'
          + '<td>' + Number(u.owned_rooms_count || 0) + '</td>'
          + '<td><span class="badge text-bg-' + (u.status === 'active' ? 'success' : 'danger') + '">' + escapeHtml(u.status) + '</span></td>'
          + '<td class="text-end">' + actions + '</td>'
          + '</tr>';
      }).join('');
      \$tbody.html(rows);
      renderPagination(res.pagination);
    });
  }

  $('#adminUserSearchInput').on('input', function () {
    clearTimeout(timer);
    timer = setTimeout(function () { loadUsers(1); }, 220);
  });
  $('#adminUserRoleFilter, #adminUserStatusFilter').on('change', function () { loadUsers(1); });
  $(document).on('click', '.admin-user-page-btn', function () {
    loadUsers($(this).data('page'));
  });
});
</script>
HTML;
?>
