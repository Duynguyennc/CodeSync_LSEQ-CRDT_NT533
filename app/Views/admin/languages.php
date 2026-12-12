<div class="row g-4">
  <div class="col-lg-4">
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white fw-bold">Thêm ngôn ngữ mới</div>
      <div class="card-body">
        <form method="POST" action="<?= e(url('admin/languages/create')) ?>">
          <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
          <div class="mb-2">
            <label class="form-label small fw-semibold">Tên ngôn ngữ</label>
            <input type="text" name="name" class="form-control form-control-sm" required placeholder="TypeScript" />
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">Slug</label>
            <input type="text" name="slug" class="form-control form-control-sm" required placeholder="typescript" />
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">CodeMirror Mode</label>
            <input type="text" name="codemirror_mode" class="form-control form-control-sm" value="javascript" required />
          </div>
          <div class="mb-2">
            <label class="form-label small fw-semibold">Đuôi file</label>
            <input type="text" name="file_ext" class="form-control form-control-sm" value=".ts" required />
          </div>
          <div class="mb-3">
            <label class="form-label small fw-semibold">Màu Badge</label>
            <input type="color" name="badge_color" class="form-control form-control-color form-control-sm" value="#3178c6" />
          </div>
          <button type="submit" class="btn btn-primary btn-sm w-100 fw-semibold">Thêm ngôn ngữ</button>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-8">
    <div class="card border-0 shadow-sm">
      <div class="card-header bg-white fw-bold">Danh sách Ngôn ngữ lập trình</div>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
          <thead class="table-light">
            <tr><th>Tên</th><th>Mode</th><th>Đuôi</th><th>Số phòng</th><th class="text-end">Thao tác</th></tr>
          </thead>
          <tbody>
            <?php foreach ($languages as $lang): ?>
              <tr>
                <td><span class="badge" style="background-color:<?= e($lang['badge_color']) ?>;"><?= e($lang['name']) ?></span></td>
                <td><code><?= e($lang['codemirror_mode']) ?></code></td>
                <td><code><?= e($lang['file_ext']) ?></code></td>
                <td><?= (int)$lang['room_count'] ?></td>
                <td class="text-end">
                  <button
                    type="button"
                    class="btn btn-outline-primary btn-sm btn-edit-lang me-1"
                    data-id="<?= (int)$lang['id'] ?>"
                    data-name="<?= e($lang['name']) ?>"
                    data-slug="<?= e($lang['slug']) ?>"
                    data-mode="<?= e($lang['codemirror_mode']) ?>"
                    data-ext="<?= e($lang['file_ext']) ?>"
                    data-color="<?= e($lang['badge_color']) ?>"
                  >
                    Sửa
                  </button>
                  <form method="POST" action="<?= e(url('admin/languages/' . $lang['id'] . '/delete')) ?>" class="d-inline" onsubmit="return confirm('Xóa ngôn ngữ này?');">
                    <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
                    <button type="submit" class="btn btn-outline-danger btn-sm">Xóa</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<!-- Edit Language Modal -->
<div class="modal fade" id="editLanguageModal" tabindex="-1">
  <div class="modal-dialog">
    <form id="editLanguageForm" class="modal-content" method="POST" action="">
      <input type="hidden" name="_csrf" value="<?= e(Auth::csrfToken()) ?>" />
      <div class="modal-header">
        <h5 class="modal-title fw-bold">Chỉnh sửa Ngôn ngữ lập trình</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-2">
          <label class="form-label small fw-semibold">Tên ngôn ngữ</label>
          <input type="text" id="editLangName" name="name" class="form-control form-control-sm" required />
        </div>
        <div class="mb-2">
          <label class="form-label small fw-semibold">Slug</label>
          <input type="text" id="editLangSlug" name="slug" class="form-control form-control-sm" required />
        </div>
        <div class="mb-2">
          <label class="form-label small fw-semibold">CodeMirror Mode</label>
          <input type="text" id="editLangMode" name="codemirror_mode" class="form-control form-control-sm" required />
        </div>
        <div class="mb-2">
          <label class="form-label small fw-semibold">Đuôi file</label>
          <input type="text" id="editLangExt" name="file_ext" class="form-control form-control-sm" required />
        </div>
        <div class="mb-0">
          <label class="form-label small fw-semibold">Màu Badge</label>
          <input type="color" id="editLangColor" name="badge_color" class="form-control form-control-color form-control-sm" />
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Hủy</button>
        <button type="submit" class="btn btn-primary btn-sm fw-semibold">Lưu thay đổi</button>
      </div>
    </form>
  </div>
</div>

<?php
$baseUrlJs = json_encode(url(''), JSON_UNESCAPED_SLASHES);
$extraScriptsHtml = <<<HTML
<script>
$(function () {
  var baseUrl = {$baseUrlJs};
  $(document).on('click', '.btn-edit-lang', function () {
    var \$btn = $(this);
    var id = \$btn.data('id');
    $('#editLanguageForm').attr('action', baseUrl + 'admin/languages/' + encodeURIComponent(id) + '/update');
    $('#editLangName').val(\$btn.data('name'));
    $('#editLangSlug').val(\$btn.data('slug'));
    $('#editLangMode').val(\$btn.data('mode'));
    $('#editLangExt').val(\$btn.data('ext'));
    $('#editLangColor').val(\$btn.data('color'));
    bootstrap.Modal.getOrCreateInstance(document.getElementById('editLanguageModal')).show();
  });
});
</script>
HTML;
?>
