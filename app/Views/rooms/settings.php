<div class="container py-4">
  <div class="d-flex justify-content-between align-items-center mb-4">
    <div>
      <h2 class="fw-bold mb-1">Cài đặt phòng &amp; Quản lý Cộng tác</h2>
      <div class="text-muted small">Phòng: <strong><?= e($room['title']) ?></strong> (<code><?= e($room['room_code']) ?></code>)</div>
    </div>
    <a href="<?= e(url('rooms/' . $room['room_code'])) ?>" class="btn btn-primary">
      <i class="bi bi-code-slash me-1"></i>Quay lại Editor
    </a>
  </div>

  <div class="row g-4">
    <!-- Update Room Info -->
    <div class="col-lg-6">
      <div class="card shadow-sm mb-4">
        <div class="card-header bg-white fw-bold">Thông tin chung của phòng</div>
        <div class="card-body">
          <form method="POST" action="<?= e(url('rooms/' . $room['room_code'] . '/update')) ?>">
            <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
            <div class="mb-3">
              <label class="form-label fw-semibold">Tên phòng</label>
              <input type="text" name="title" class="form-control" value="<?= e($room['title']) ?>" required />
            </div>
            <div class="mb-3">
              <label class="form-label fw-semibold">Mô tả</label>
              <textarea name="description" class="form-control" rows="2"><?= e($room['description']) ?></textarea>
            </div>
            <div class="row g-3 mb-3">
              <div class="col-md-4">
                <label class="form-label fw-semibold">Ngôn ngữ</label>
                <select name="language_id" class="form-select">
                  <?php foreach ($languages as $lang): ?>
                    <option value="<?= (int)$lang['id'] ?>" <?= (int)$room['language_id'] === (int)$lang['id'] ? 'selected' : '' ?>>
                      <?= e($lang['name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-md-4">
                <label class="form-label fw-semibold">Hiển thị</label>
                <select name="visibility" class="form-select">
                  <option value="private" <?= $room['visibility'] === 'private' ? 'selected' : '' ?>>Private</option>
                  <option value="public" <?= $room['visibility'] === 'public' ? 'selected' : '' ?>>Public</option>
                </select>
              </div>
              <div class="col-md-4">
                <label class="form-label fw-semibold">Trạng thái</label>
                <select name="status" class="form-select">
                  <option value="active" <?= $room['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                  <option value="archived" <?= $room['status'] === 'archived' ? 'selected' : '' ?>>Archived (Chỉ đọc)</option>
                </select>
              </div>
            </div>
            <button type="submit" class="btn btn-primary fw-semibold">Lưu thay đổi</button>
          </form>
        </div>
      </div>

      <!-- Delete Room -->
      <div class="card border-danger shadow-sm">
        <div class="card-header bg-danger-subtle text-danger fw-bold">Khu vực nguy hiểm</div>
        <div class="card-body d-flex justify-content-between align-items-center">
          <div class="small">Xóa vĩnh viễn phòng này và toàn bộ Snapshot lịch sử.</div>
          <form method="POST" action="<?= e(url('rooms/' . $room['room_code'] . '/delete')) ?>" onsubmit="return confirm('Chắc chắn xóa vĩnh viễn phòng này?');">
            <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
            <button type="submit" class="btn btn-danger btn-sm">Xóa phòng</button>
          </form>
        </div>
      </div>
    </div>

    <!-- Invite & Members -->
    <div class="col-lg-6">
      <div class="card shadow-sm mb-4">
        <div class="card-header bg-white fw-bold">Mời cộng tác viên qua Email</div>
        <div class="card-body">
          <form method="POST" action="<?= e(url('rooms/' . $room['room_code'] . '/invite')) ?>">
            <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
            <div class="mb-3 position-relative">
              <label class="form-label fw-semibold">Email người được mời</label>
              <input type="email" id="inviteEmailInput" name="invitee_email" class="form-control" autocomplete="off" required placeholder="Nhập tên hoặc email (gợi ý AJAX)..." />
              <div id="inviteAutocompleteBox" class="list-group position-absolute w-100 shadow-sm d-none" style="z-index:1000;"></div>
            </div>
            <div class="mb-3">
              <label class="form-label fw-semibold">Quyền hạn</label>
              <select name="permission" class="form-select">
                <option value="editor">Editor (Được chỉnh sửa &amp; lưu Snapshot)</option>
                <option value="viewer">Viewer (Chỉ xem)</option>
              </select>
            </div>
            <button type="submit" class="btn btn-success fw-semibold">
              <i class="bi bi-envelope-plus me-1"></i>Gửi Email lời mời
            </button>
          </form>
        </div>
      </div>

      <!-- Members Table -->
      <div class="card shadow-sm mb-4">
        <div class="card-header bg-white fw-bold">Danh sách Thành viên</div>
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0 small">
            <thead class="table-light">
              <tr><th>Thành viên</th><th>Quyền</th><th class="text-end">Thao tác</th></tr>
            </thead>
            <tbody>
              <?php foreach ($members as $m): ?>
                <tr>
                  <td>
                    <div class="fw-semibold"><?= e($m['full_name']) ?></div>
                    <div class="text-muted"><?= e($m['email']) ?></div>
                  </td>
                  <td>
                    <?php if ($m['permission'] === 'owner'): ?>
                      <span class="badge text-bg-primary">owner</span>
                    <?php else: ?>
                      <select class="form-select form-select-sm w-auto member-perm-select" data-user-id="<?= (int)$m['user_id'] ?>">
                        <option value="editor" <?= $m['permission'] === 'editor' ? 'selected' : '' ?>>editor</option>
                        <option value="viewer" <?= $m['permission'] === 'viewer' ? 'selected' : '' ?>>viewer</option>
                      </select>
                    <?php endif; ?>
                  </td>
                  <td class="text-end">
                    <?php if ($m['permission'] !== 'owner'): ?>
                      <button type="button" class="btn btn-outline-danger btn-sm btn-remove-member" data-user-id="<?= (int)$m['user_id'] ?>">Xóa</button>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Invitations History -->
      <div class="card shadow-sm">
        <div class="card-header bg-white fw-bold">Lịch sử lời mời đã gửi</div>
        <ul class="list-group list-group-flush small">
          <?php if (empty($invitations)): ?>
            <li class="list-group-item text-muted">Chưa có lời mời nào.</li>
          <?php else: ?>
            <?php foreach ($invitations as $inv): ?>
              <li class="list-group-item d-flex justify-content-between align-items-center">
                <div>
                  <strong><?= e($inv['invitee_email']) ?></strong> (<?= e($inv['permission']) ?>)
                  <div class="text-muted" style="font-size:11px;">Link: <code>/invitations/accept?token=<?= e($inv['token']) ?></code></div>
                </div>
                <div class="d-flex align-items-center gap-2">
                  <span class="badge text-bg-<?= $inv['status'] === 'accepted' ? 'success' : ($inv['status'] === 'expired' ? 'secondary' : 'warning') ?>"><?= e($inv['status']) ?></span>
                  <?php if ($inv['status'] === 'pending'): ?>
                    <button
                      type="button"
                      class="btn btn-outline-primary btn-sm py-0 px-2 btn-copy-invite"
                      data-link="<?= e(fullUrl('invitations/accept?token=' . urlencode($inv['token']))) ?>"
                    >
                      <i class="bi bi-link-45deg me-1"></i>Copy Link
                    </button>
                    <form method="POST" action="<?= e(url('rooms/' . $room['room_code'] . '/invitations/' . $inv['id'] . '/delete')) ?>" class="d-inline" onsubmit="return confirm('Thu hồi lời mời này?');">
                      <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                      <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2">Thu hồi</button>
                    </form>
                  <?php endif; ?>
                </div>
              </li>
            <?php endforeach; ?>
          <?php endif; ?>
        </ul>
      </div>
    </div>
  </div>
</div>

<?php
$baseUrlJs = json_encode(url(''), JSON_UNESCAPED_SLASHES);
$roomCodeJs = json_encode($room['room_code']);
$roomIdInt = (int)$room['id'];
$csrfJs = json_encode(Auth::csrfToken());

$extraScriptsHtml = <<<HTML
<script>
$(function () {
  var baseUrl = {$baseUrlJs};
  var roomCode = {$roomCodeJs};
  var roomId = {$roomIdInt};
  var csrfToken = {$csrfJs};
  var acTimer = null;

  function escapeHtml(s) {
    return String(s || '').replace(/[&<>"']/g, function (m) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
    });
  }

  $('#inviteEmailInput').on('input', function () {
    var q = $(this).val().trim();
    clearTimeout(acTimer);
    if (!q) {
      $('#inviteAutocompleteBox').addClass('d-none').empty();
      return;
    }
    acTimer = setTimeout(function () {
      $.getJSON(baseUrl + 'api/users/search', { q: q, room_id: roomId }, function (res) {
        var \$box = $('#inviteAutocompleteBox');
        if (!res.ok || !res.users.length) {
          \$box.addClass('d-none').empty();
          return;
        }
        var html = res.users.map(function (u) {
          return '<button type="button" class="list-group-item list-group-item-action ac-pick" data-email="' + escapeHtml(u.email) + '">'
            + '<strong>' + escapeHtml(u.full_name) + '</strong> <span class="text-muted small">(' + escapeHtml(u.email) + ')</span>'
            + '</button>';
        }).join('');
        \$box.html(html).removeClass('d-none');
      });
    }, 180);
  });

  $(document).on('click', '.ac-pick', function () {
    $('#inviteEmailInput').val($(this).data('email'));
    $('#inviteAutocompleteBox').addClass('d-none').empty();
  });

  $('.member-perm-select').on('change', function () {
    var uid = $(this).data('user-id');
    var perm = $(this).val();
    $.post(baseUrl + 'api/rooms/' + encodeURIComponent(roomCode) + '/members/update', {
      _csrf: csrfToken,
      user_id: uid,
      permission: perm,
      action: 'update'
    }, function (res) {
      if (!res.ok) alert(res.message);
    }, 'json');
  });

  $('.btn-remove-member').on('click', function () {
    if (!confirm('Xóa thành viên này khỏi phòng?')) return;
    var \$row = $(this).closest('tr');
    var uid = $(this).data('user-id');
    $.post(baseUrl + 'api/rooms/' + encodeURIComponent(roomCode) + '/members/update', {
      _csrf: csrfToken,
      user_id: uid,
      action: 'remove'
    }, function (res) {
      if (res.ok) \$row.remove();
      else alert(res.message);
    }, 'json');
  });

  function copyTextFallback(text) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text);
    }
    return new Promise(function (resolve, reject) {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.left = '-9999px';
      document.body.appendChild(ta);
      ta.focus();
      ta.select();
      try {
        document.execCommand('copy');
        resolve();
      } catch (err) {
        reject(err);
      } finally {
        ta.remove();
      }
    });
  }

  $('.btn-copy-invite').on('click', function () {
    var \$btn = $(this);
    var link = \$btn.data('link');
    var origHtml = '<i class="bi bi-link-45deg me-1"></i>Copy Link';
    copyTextFallback(link).then(function () {
      \$btn.removeClass('btn-outline-primary').addClass('btn-success').text('Đã chép!');
      setTimeout(function () {
        \$btn.removeClass('btn-success').addClass('btn-outline-primary').html(origHtml);
      }, 1800);
    }).catch(function () {
      window.prompt('Sao chép liên kết lời mời bên dưới:', link);
    });
  });
});
</script>
HTML;
?>
