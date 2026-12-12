<div class="container py-4">
  <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
    <div>
      <h2 class="fw-bold mb-1">Khám phá Phòng Cộng tác Công khai</h2>
      <p class="text-muted mb-0">Tìm kiếm không tải lại trang bằng AJAX (jQuery) theo tên phòng, mã phòng hoặc ngôn ngữ.</p>
    </div>
    <?php if (Auth::check()): ?>
      <a href="<?= e(url('dashboard')) ?>" class="btn btn-primary"><i class="bi bi-plus-circle me-1"></i>Tạo phòng của bạn</a>
    <?php endif; ?>
  </div>

  <div class="card shadow-sm mb-4">
    <div class="card-body">
      <div class="row g-3">
        <div class="col-md-7">
          <div class="input-group">
            <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
            <input type="text" id="exploreSearchInput" class="form-control" value="<?= e($keyword) ?>" placeholder="Gõ để tìm theo tên phòng, mã phòng hoặc mô tả..." />
          </div>
        </div>
        <div class="col-md-3">
          <select id="exploreLangFilter" class="form-select">
            <option value="">-- Tất cả ngôn ngữ --</option>
            <?php foreach ($languages as $lang): ?>
              <option value="<?= (int)$lang['id'] ?>" <?= (int)$selectedLanguageId === (int)$lang['id'] ? 'selected' : '' ?>>
                <?= e($lang['name']) ?> (<?= e($lang['file_ext']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-2 d-grid">
          <button type="button" id="exploreResetBtn" class="btn btn-outline-secondary">Đặt lại</button>
        </div>
      </div>
    </div>
  </div>

  <div id="exploreRoomsGrid" class="row g-4">
    <?php if (empty($rooms)): ?>
      <div class="col-12">
        <div class="alert alert-info">Không tìm thấy phòng công khai nào phù hợp.</div>
      </div>
    <?php else: ?>
      <?php foreach ($rooms as $room): ?>
        <div class="col-md-6 col-lg-4">
          <div class="card card-room h-100">
            <div class="card-body d-flex flex-column">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="badge" style="background-color: <?= e($room['badge_color']) ?>;"><?= e($room['language_name']) ?></span>
                <code class="small text-muted"><?= e($room['room_code']) ?></code>
              </div>
              <h5 class="card-title fw-bold"><?= e($room['title']) ?></h5>
              <p class="card-text text-muted small flex-grow-1"><?= e($room['description'] ?: 'Không có mô tả.') ?></p>
              <div class="d-flex justify-content-between align-items-center pt-3 border-top small text-muted">
                <span><i class="bi bi-person me-1"></i><?= e($room['owner_name']) ?></span>
                <span><i class="bi bi-people me-1"></i><?= (int)$room['member_count'] ?> thành viên</span>
              </div>
            </div>
            <div class="card-footer bg-white border-top-0 pb-3 d-flex gap-2">
              <a href="<?= e(url('rooms/' . $room['room_code'])) ?>" class="btn btn-primary btn-sm flex-grow-1">Mở Editor</a>
              <a href="<?= e(url('rooms/' . $room['room_code'] . '/print')) ?>" target="_blank" class="btn btn-outline-secondary btn-sm" title="In mã nguồn"><i class="bi bi-printer"></i></a>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <div id="explorePagination" class="mt-4">
    <?= renderPagination($pagination ?? ['total_pages' => 1, 'page' => 1], 'explore', ['q' => $keyword, 'language_id' => $selectedLanguageId ?? '']) ?>
  </div>
</div>

<?php
$baseUrlJs = json_encode(url(''), JSON_UNESCAPED_SLASHES);
$extraScriptsHtml = <<<HTML
<script>
$(function () {
  var baseUrl = {$baseUrlJs};
  var timer = null;

  function escapeHtml(str) {
    return String(str || '').replace(/[&<>"']/g, function (m) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
    });
  }

  function renderPagination(meta) {
    var \$pag = $('#explorePagination');
    if (!meta || meta.total_pages <= 1) {
      \$pag.empty();
      return;
    }
    var html = '<nav aria-label="Phân trang"><ul class="pagination pagination-sm justify-content-center mb-0">';
    for (var p = 1; p <= meta.total_pages; p++) {
      html += '<li class="page-item' + (p === meta.page ? ' active' : '') + '">'
        + '<button type="button" class="page-link explore-page-btn" data-page="' + p + '">' + p + '</button></li>';
    }
    html += '</ul></nav>';
    \$pag.html(html);
  }

  function loadPublicRooms(page) {
    var q = $('#exploreSearchInput').val().trim();
    var languageId = $('#exploreLangFilter').val();
    $.getJSON(baseUrl + 'api/rooms/search', {
      scope: 'public',
      q: q,
      language_id: languageId,
      page: page || 1,
      per_page: 12
    }, function (res) {
      if (!res.ok) return;
      var \$grid = $('#exploreRoomsGrid');
      if (!res.rooms.length) {
        \$grid.html('<div class="col-12"><div class="alert alert-info">Không tìm thấy phòng công khai nào khớp từ khóa.</div></div>');
        renderPagination(res.pagination);
        return;
      }
      var html = res.rooms.map(function (r) {
        return '<div class="col-md-6 col-lg-4">'
          + '<div class="card card-room h-100">'
          + '  <div class="card-body d-flex flex-column">'
          + '    <div class="d-flex justify-content-between align-items-center mb-2">'
          + '      <span class="badge" style="background-color:' + escapeHtml(r.badge_color) + '">' + escapeHtml(r.language_name) + '</span>'
          + '      <code class="small text-muted">' + escapeHtml(r.room_code) + '</code>'
          + '    </div>'
          + '    <h5 class="card-title fw-bold">' + escapeHtml(r.title) + '</h5>'
          + '    <p class="card-text text-muted small flex-grow-1">' + escapeHtml(r.description || 'Không có mô tả.') + '</p>'
          + '    <div class="d-flex justify-content-between align-items-center pt-3 border-top small text-muted">'
          + '      <span><i class="bi bi-person me-1"></i>' + escapeHtml(r.owner_name) + '</span>'
          + '      <span><i class="bi bi-people me-1"></i>' + (r.member_count || 0) + ' thành viên</span>'
          + '    </div>'
          + '  </div>'
          + '  <div class="card-footer bg-white border-top-0 pb-3 d-flex gap-2">'
          + '    <a href="' + baseUrl + 'rooms/' + encodeURIComponent(r.room_code) + '" class="btn btn-primary btn-sm flex-grow-1">Mở Editor</a>'
          + '    <a href="' + baseUrl + 'rooms/' + encodeURIComponent(r.room_code) + '/print" target="_blank" class="btn btn-outline-secondary btn-sm"><i class="bi bi-printer"></i></a>'
          + '  </div>'
          + '</div>'
          + '</div>';
      }).join('');
      \$grid.html(html);
      renderPagination(res.pagination);
    });
  }

  $('#exploreSearchInput').on('input', function () {
    clearTimeout(timer);
    timer = setTimeout(function () { loadPublicRooms(1); }, 220);
  });
  $('#exploreLangFilter').on('change', function () { loadPublicRooms(1); });
  $('#exploreResetBtn').on('click', function () {
    $('#exploreSearchInput').val('');
    $('#exploreLangFilter').val('');
    loadPublicRooms(1);
  });
  $(document).on('click', '.explore-page-btn', function () {
    loadPublicRooms($(this).data('page'));
  });
});
</script>
HTML;
?>
