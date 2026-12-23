/**
 * CodeSync Hybrid AI Assistant & 6-Language CodeMirror Autocomplete
 * - Online: Google Gemini API via PHP backend proxy (/api/rooms/{code}/ai-assist)
 * - Offline fallback: Rule-based static checks & Console error diagnosis
 * - Autocomplete: Ctrl+Space / Alt+/ combining curated keywords + live buffer identifiers
 */
(function () {
  'use strict';

  const LANG_WORDS = {
    python: [
      'def', 'class', 'return', 'import', 'from', 'as', 'if', 'elif', 'else',
      'for', 'while', 'break', 'continue', 'pass', 'try', 'except', 'finally',
      'raise', 'with', 'lambda', 'yield', 'True', 'False', 'None', 'and', 'or',
      'not', 'in', 'is', 'async', 'await', 'print()', 'len()', 'range()', 'list()',
      'dict()', 'set()', 'tuple()', 'str()', 'int()', 'float()', 'sum()', 'min()',
      'max()', 'sorted()', 'enumerate()', 'zip()', 'open()', 'input()',
      'if __name__ == "__main__":', 'for i in range(n):', 'def solve():',
    ],
    javascript: [
      'const', 'let', 'var', 'function', 'return', 'async', 'await', 'try', 'catch',
      'finally', 'throw', 'if', 'else', 'switch', 'case', 'for', 'while', 'of', 'in',
      'class', 'extends', 'new', 'this', 'import', 'export', 'default', 'true', 'false',
      'null', 'undefined', 'console.log()', 'JSON.stringify()', 'JSON.parse()',
      'Promise.all()', 'fetch()', 'setTimeout()', 'Array.isArray()', 'Object.keys()',
      'Object.entries()', 'map()', 'filter()', 'reduce()', 'forEach()', 'find()',
      'document.getElementById()', 'document.querySelector()', 'addEventListener()',
    ],
    php: [
      '<?php', 'echo', 'print_r()', 'var_dump()', 'function', 'class', 'public',
      'private', 'protected', 'static', 'return', 'if', 'elseif', 'else', 'foreach',
      'for', 'while', 'switch', 'case', 'try', 'catch', 'finally', 'throw', 'new',
      'array', 'string', 'int', 'float', 'bool', 'null', 'true', 'false', 'strlen()',
      'count()', 'array_map()', 'array_filter()', 'array_sum()', 'explode()',
      'implode()', 'json_encode()', 'json_decode()', 'htmlspecialchars()',
      'preg_match()', 'str_contains()', 'trim()', 'substr()',
    ],
    cpp: [
      '#include <iostream>', '#include <vector>', '#include <string>',
      '#include <algorithm>', '#include <map>', '#include <unordered_map>',
      '#include <queue>', '#include <stack>', '#include <set>', '#include <cmath>',
      'using namespace std;', 'int main()', 'cout <<', 'cin >>', 'endl',
      'vector<int>', 'string', 'pair<int,int>', 'map<int,int>', 'sort()',
      'push_back()', 'size()', 'begin()', 'end()', 'return 0;', 'const', 'auto',
      'struct', 'class', 'template', 'for (int i = 0; i < n; i++)',
    ],
    sql: [
      'SELECT', 'FROM', 'WHERE', 'INNER JOIN', 'LEFT JOIN', 'RIGHT JOIN', 'ON',
      'GROUP BY', 'HAVING', 'ORDER BY', 'ASC', 'DESC', 'LIMIT', 'OFFSET',
      'INSERT INTO', 'VALUES', 'UPDATE', 'SET', 'DELETE FROM', 'CREATE TABLE',
      'ALTER TABLE', 'DROP TABLE', 'COUNT(*)', 'SUM()', 'AVG()', 'MIN()', 'MAX()',
      'DISTINCT', 'AS', 'AND', 'OR', 'NOT', 'IN', 'LIKE', 'IS NULL', 'IS NOT NULL',
      'languages', 'rooms', 'users', 'room_members', 'snapshots', 'room_files',
    ],
    html: [
      '<!DOCTYPE html>', '<html lang="vi">', '<head>', '<body>', '<div class="">',
      '<span>', '<h1>', '<h2>', '<h3>', '<p>', '<a href="">', '<img src="" alt="">',
      '<button class="btn btn-primary">', '<input type="text" class="form-control">',
      '<form>', '<table class="table">', '<thead>', '<tbody>', '<tr>', '<th>', '<td>',
      '<ul>', '<li>', '<style>', '<script>', 'class=""', 'id=""', 'flex', 'grid',
      'container', 'row', 'col-md-6', 'card', 'shadow-sm', 'd-flex', 'gap-2',
    ],
  };

  function escapeHtml(str) {
    return String(str || '').replace(/[&<>"']/g, (m) => ({
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;',
    }[m]));
  }

  function extractTopSymbol(snippet, languageSlug) {
    const lines = String(snippet || '').split(/\r?\n/);
    let firstNonEmpty = '';
    for (const ln of lines) {
      const t = ln.trim();
      if (!t || t.startsWith('//') || t.startsWith('#') || t.startsWith('/*') || t.startsWith('*')) {
        continue;
      }
      firstNonEmpty = t;
      break;
    }
    if (!firstNonEmpty) return null;

    const lang = String(languageSlug || '').toLowerCase();
    if (lang === 'python') {
      const m = firstNonEmpty.match(/^(?:async\s+)?(def|class)\s+([a-zA-Z_][a-zA-Z0-9_]*)\b/);
      if (m) return { kind: m[1], name: m[2], style: 'indent' };
      return null;
    }

    // JS / PHP / C++
    let m = firstNonEmpty.match(/^(?:export\s+(?:default\s+)?)?(?:async\s+)?(function|class)\s+([a-zA-Z_][a-zA-Z0-9_]*)\b/);
    if (m) return { kind: m[1], name: m[2], style: 'brace' };

    m = firstNonEmpty.match(/^(?:(?:public|private|protected|static|inline|virtual|constexpr|const|unsigned|signed|long|short)\s+)*(?:[\w:<>~*&]+\s+)+([a-zA-Z_][a-zA-Z0-9_]*)\s*\([^;]*\)\s*(?:const\s*)?(?:\{|$)/);
    if (m) {
      const skip = new Set(['if', 'for', 'while', 'switch', 'catch', 'return', 'else', 'sizeof']);
      if (!skip.has(m[1])) {
        return { kind: 'func', name: m[1], style: 'brace' };
      }
    }
    return null;
  }

  function findSymbolBlockRange(currentCode, symbol) {
    if (!symbol) return null;
    const lines = String(currentCode || '').split(/\r?\n/);
    const esc = symbol.name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const declRe = symbol.style === 'indent'
      ? new RegExp(`^([ \\t]*)(?:async\\s+)?${symbol.kind}\\s+${esc}\\b`)
      : (symbol.kind === 'class' || symbol.kind === 'function')
        ? new RegExp(`^\\s*(?:export\\s+(?:default\\s+)?)?(?:async\\s+)?${symbol.kind}\\s+${esc}\\b`)
        : new RegExp(`^\\s*(?:(?:public|private|protected|static|inline|virtual|constexpr|const|unsigned|signed|long|short)\\s+)*(?:[\\w:<>~*&]+\\s+)+${esc}\\s*\\(`);

    let startLine = -1;
    let baseIndent = 0;
    for (let i = 0; i < lines.length; i++) {
      const m = lines[i].match(declRe);
      if (m) {
        if (symbol.style === 'brace' && /;\s*$/.test(lines[i]) && !lines[i].includes('{')) {
          continue; // skip C++ forward declaration
        }
        startLine = i;
        if (symbol.style === 'indent') {
          baseIndent = m[1].replace(/\t/g, '    ').length;
        }
        break;
      }
    }
    if (startLine === -1) return null;

    if (symbol.style === 'indent') {
      let endLine = startLine;
      for (let i = startLine + 1; i < lines.length; i++) {
        const raw = lines[i];
        if (raw.trim() === '') {
          continue;
        }
        const indent = (raw.match(/^[ \t]*/) || [''])[0].replace(/\t/g, '    ').length;
        if (indent <= baseIndent) {
          break;
        }
        endLine = i;
      }
      return { startLine, endLine, endCh: lines[endLine].length };
    }

    // Brace-delimited block (JS / PHP / C++)
    let depth = 0;
    let seenOpen = false;
    for (let i = startLine; i < lines.length; i++) {
      const cleaned = lines[i]
        .replace(/\/\/.*$/, '')
        .replace(/"(?:\\.|[^"\\])*"/g, '')
        .replace(/'(?:\\.|[^'\\])*'/g, '');
      for (let j = 0; j < cleaned.length; j++) {
        if (cleaned[j] === '{') {
          depth += 1;
          seenOpen = true;
        } else if (cleaned[j] === '}') {
          depth -= 1;
          if (seenOpen && depth === 0) {
            return { startLine, endLine: i, endCh: lines[i].length };
          }
        }
      }
    }
    return null;
  }

  function decideSmartApply({ currentCode, snippet, hasSelection, languageSlug, mode, action }) {
    const cur = String(currentCode || '');
    const snp = String(snippet || '');
    const reqMode = mode || 'auto';

    if (reqMode === 'replace_all') {
      return {
        appliedMode: 'replace_all',
        buttonLabel: 'Đã thay file',
        summary: 'Đã thay thế toàn bộ file (Ctrl+Z để hoàn tác).',
      };
    }

    if (reqMode === 'insert') {
      return {
        appliedMode: 'insert',
        buttonLabel: 'Đã chèn',
        summary: 'Đã chèn thêm vào vị trí con trỏ (Ctrl+Z để hoàn tác).',
      };
    }

    // Rule 1: Replace active selection
    if (hasSelection) {
      return {
        appliedMode: 'selection',
        buttonLabel: 'Đã thay chọn',
        summary: 'Đã thay thế đoạn code đang bôi đen (Ctrl+Z để hoàn tác).',
      };
    }

    // Rule 2: Empty file or full-file rewrite detection
    if (cur.trim() === '') {
      return {
        appliedMode: 'replace_all',
        buttonLabel: 'Đã thay file',
        summary: 'Đã áp dụng code vào file (Ctrl+Z để hoàn tác).',
      };
    }

    const fullFileHeaderRe = /^\s*(?:#include\b|<\?php\b|<!DOCTYPE\b|<html\b|using\s+namespace\b)/m;
    const hasMainCppRe = /\bint\s+main\s*\(/;
    const hasPyMainRe = /if\s+__name__\s*==\s*['"]__main__['"]/;
    const snpHasHeader = fullFileHeaderRe.test(snp);
    const curHasHeader = fullFileHeaderRe.test(cur);
    const snpLineCount = snp.split(/\r?\n/).length;
    const curLineCount = Math.max(1, cur.split(/\r?\n/).length);

    if (
      (snpHasHeader && (curHasHeader || hasMainCppRe.test(snp) || hasPyMainRe.test(snp))) ||
      (hasPyMainRe.test(snp) && hasPyMainRe.test(cur)) ||
      ((action === 'debug' || action === 'optimize') && snpLineCount >= 4 && snpLineCount >= curLineCount * 0.5)
    ) {
      return {
        appliedMode: 'replace_all',
        buttonLabel: 'Đã thay file',
        summary: 'Đã thay thế toàn bộ file (Ctrl+Z để hoàn tác).',
      };
    }

    // Rule 3: Replace matching top-level function / class block
    const sym = extractTopSymbol(snp, languageSlug);
    if (sym) {
      const range = findSymbolBlockRange(cur, sym);
      if (range) {
        return {
          appliedMode: 'replace_block',
          range,
          symbolName: sym.name,
          buttonLabel: `Đã thay ${sym.name}`,
          summary: `Đã thay thế khối ${sym.name} cũ (Ctrl+Z để hoàn tác).`,
        };
      }
    }

    // Rule 4: Brand-new snippet -> insert at cursor
    return {
      appliedMode: 'insert',
      buttonLabel: 'Đã chèn',
      summary: 'Đã chèn thêm vào vị trí con trỏ (Ctrl+Z để hoàn tác).',
    };
  }

  function renderMarkdownLite(mdText, canEdit) {
    const raw = String(mdText || '');
    const codeBlocks = [];
    // Protect fenced code blocks first
    let work = raw.replace(/```([a-zA-Z0-9_+#-]*)\s*\r?\n([\s\S]*?)```/g, (_, lang, code) => {
      const idx = codeBlocks.length;
      codeBlocks.push({ lang: (lang || '').trim(), code: code.replace(/\r?\n$/, '') });
      return `@@CODESYNC_BLOCK_${idx}@@`;
    });

    // Escape all remaining text safely
    work = escapeHtml(work);

    // Inline code
    work = work.replace(/`([^`\n]+)`/g, '<code class="ai-inline-code">$1</code>');
    // Bold
    work = work.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>');
    // Italic
    work = work.replace(/\*([^*\n]+)\*/g, '<em>$1</em>');

    // Simple bullet lists & paragraphs
    const lines = work.split(/\r?\n/);
    const htmlParts = [];
    let inList = false;
    for (const ln of lines) {
      const mBullet = ln.match(/^\s*[-*]\s+(.*)$/);
      if (mBullet) {
        if (!inList) {
          htmlParts.push('<ul class="ai-list mb-1">');
          inList = true;
        }
        htmlParts.push(`<li>${mBullet[1]}</li>`);
      } else {
        if (inList) {
          htmlParts.push('</ul>');
          inList = false;
        }
        if (ln.trim() === '') {
          htmlParts.push('<div class="ai-spacer"></div>');
        } else {
          htmlParts.push(`<div>${ln}</div>`);
        }
      }
    }
    if (inList) htmlParts.push('</ul>');

    let finalHtml = htmlParts.join('');

    // Re-inject fenced code blocks with Copy / Replace All / Smart Apply buttons
    finalHtml = finalHtml.replace(/@@CODESYNC_BLOCK_(\d+)@@/g, (_, idxStr) => {
      const blk = codeBlocks[Number(idxStr)];
      if (!blk) return '';
      const langLabel = blk.lang || 'code';
      const actionBtns = canEdit
        ? `<button type="button" class="btn btn-outline-warning btn-xs ai-replace-all-btn" data-block-idx="${idxStr}" title="Thay thế toàn bộ nội dung file hiện tại (Ctrl+Z hoàn tác)"><i class="bi bi-arrow-repeat"></i></button>
           <button type="button" class="btn btn-primary btn-xs ai-apply-code-btn" data-block-idx="${idxStr}" title="Tự động thay thế đoạn chọn / hàm trùng / toàn bộ file, hoặc chèn nếu là đoạn mới (Ctrl+Z hoàn tác)"><i class="bi bi-check2-circle me-1"></i>Áp dụng</button>`
        : '';
      return `<div class="ai-code-block my-2">
        <div class="ai-code-toolbar">
          <span class="ai-code-lang">${escapeHtml(langLabel)}</span>
          <div class="d-flex gap-1">
            <button type="button" class="btn btn-outline-light btn-xs ai-copy-code-btn" data-block-idx="${idxStr}" title="Sao chép code"><i class="bi bi-clipboard"></i></button>
            ${actionBtns}
          </div>
        </div>
        <pre class="ai-code-pre"><code>${escapeHtml(blk.code)}</code></pre>
      </div>`;
    });

    return { html: finalHtml, codeBlocks };
  }

  function registerAutocomplete(cm, getLanguageSlug) {
    if (!cm || !window.CodeMirror || typeof window.CodeMirror.showHint !== 'function') {
      return;
    }

    const customHint = function (editor) {
      const cur = editor.getCursor();
      const token = editor.getTokenAt(cur);
      const line = editor.getLine(cur.line);
      let start = token.start;
      let end = cur.ch;

      // Include leading '#' or '<' for C++/HTML hints
      const wordMatch = line.slice(0, cur.ch).match(/([#<a-zA-Z0-9_.$]+)$/);
      const prefix = wordMatch ? wordMatch[1] : '';
      start = cur.ch - prefix.length;

      const slug = String((typeof getLanguageSlug === 'function' ? getLanguageSlug() : 'python') || 'python').toLowerCase();
      const baseWords = LANG_WORDS[slug] || LANG_WORDS.python;

      // Scan live identifiers from current document
      const docText = editor.getValue();
      const idSet = new Set();
      const ids = docText.match(/\b[a-zA-Z_][a-zA-Z0-9_]{2,32}\b/g) || [];
      for (let i = 0; i < ids.length && idSet.size < 120; i++) {
        idSet.add(ids[i]);
      }

      const combined = Array.from(new Set([...baseWords, ...idSet]));
      const pLow = prefix.toLowerCase();
      const filtered = pLow
        ? combined.filter((w) => w.toLowerCase().includes(pLow) && w !== prefix)
        : baseWords.slice(0, 20);

      // Sort prefix matches first
      filtered.sort((a, b) => {
        const aStarts = a.toLowerCase().startsWith(pLow) ? 0 : 1;
        const bStarts = b.toLowerCase().startsWith(pLow) ? 0 : 1;
        if (aStarts !== bStarts) return aStarts - bStarts;
        return a.localeCompare(b);
      });

      return {
        list: filtered.slice(0, 25),
        from: window.CodeMirror.Pos(cur.line, start),
        to: window.CodeMirror.Pos(cur.line, end),
      };
    };

    cm.addKeyMap({
      'Ctrl-Space': (editor) => editor.showHint({ hint: customHint, completeSingle: false }),
      'Alt-/': (editor) => editor.showHint({ hint: customHint, completeSingle: false }),
    });
  }

  function init(bridge) {
    const messagesEl = document.getElementById('aiChatMessages');
    const formEl = document.getElementById('aiChatForm');
    const promptInputEl = document.getElementById('aiPromptInput');
    const sendBtnEl = document.getElementById('aiSendBtn');
    const clearBtnEl = document.getElementById('aiClearBtn');
    const modeBadgeEl = document.getElementById('aiModeBadge');
    const contextInfoEl = document.getElementById('aiContextInfo');
    const includeConsoleEl = document.getElementById('aiIncludeConsoleCheck');
    const openAiTabBtn = document.getElementById('openAiTabBtn');
    const quickBtns = document.querySelectorAll('.ai-quick-btn[data-action]');

    if (!messagesEl || !formEl || !promptInputEl) {
      return;
    }

    const canEdit = Boolean(bridge.canEdit);
    let isBusy = false;
    let history = [];

    function updateModeBadge(mode, engineLabel, fallbackReason) {
      if (!modeBadgeEl) return;
      if (mode === 'gemini') {
        modeBadgeEl.className = 'badge text-bg-success text-truncate';
        const raw = String(engineLabel || 'Gemini');
        const m = raw.match(/\(([^)]+)\)/);
        const shortModel = m ? m[1].replace(/^gemini-/i, '') : 'Gemini';
        modeBadgeEl.textContent = 'Gemini ' + shortModel;
        modeBadgeEl.title = `Đang kết nối trực tuyến: ${raw}`;
      } else if (mode === 'offline_fallback') {
        modeBadgeEl.className = 'badge text-bg-warning text-dark';
        modeBadgeEl.textContent = 'Offline Fallback';
        modeBadgeEl.title = fallbackReason || 'Không gọi được Gemini API, đã tự chuyển sang Offline Helper.';
      } else {
        modeBadgeEl.className = 'badge text-bg-secondary';
        modeBadgeEl.textContent = bridge.aiConfigured ? 'Gemini Ready' : 'Offline Helper';
        modeBadgeEl.title = bridge.aiConfigured
          ? `Đã cấu hình Gemini (${bridge.aiModel || 'gemini-3.5-flash'}).`
          : 'Chưa cấu hình GEMINI_API_KEY trong .env — đang dùng trợ lý Offline.';
      }
    }

    function updateContextInfo() {
      if (!contextInfoEl) return;
      const fn = bridge.getFileName ? bridge.getFileName() : 'file';
      const sel = bridge.getSelection ? bridge.getSelection() : '';
      if (sel && sel.trim()) {
        const lineCount = sel.split(/\r?\n/).length;
        contextInfoEl.innerHTML = `<i class="bi bi-check2-square text-info me-1"></i>Ngữ cảnh: <strong>${escapeHtml(fn)}</strong> (${lineCount} dòng đang bôi đen)`;
      } else {
        contextInfoEl.innerHTML = `<i class="bi bi-file-earmark-code text-secondary me-1"></i>Ngữ cảnh: <strong>${escapeHtml(fn)}</strong> (toàn bộ file)`;
      }
    }

    function scrollBottom() {
      messagesEl.scrollTop = messagesEl.scrollHeight;
    }

    function appendUserBubble(text) {
      const div = document.createElement('div');
      div.className = 'ai-msg ai-msg-user';
      div.innerHTML = `<div class="ai-bubble-user">${escapeHtml(text).replace(/\r?\n/g, '<br>')}</div>`;
      messagesEl.appendChild(div);
      scrollBottom();
    }

    function appendBotBubble(reply, meta) {
      const wrap = document.createElement('div');
      wrap.className = 'ai-msg ai-msg-bot';
      const rendered = renderMarkdownLite(reply, canEdit);
      const engineTag = meta && meta.engine ? `<span class="badge text-bg-light text-secondary border">${escapeHtml(meta.engine)}</span>` : '';
      const timeTag = meta && meta.timeMs !== undefined ? `<span class="text-muted">${Number(meta.timeMs)} ms</span>` : '';
      const warnTag = meta && meta.fallbackReason
        ? `<div class="small text-warning-emphasis mt-1"><i class="bi bi-exclamation-triangle me-1"></i>Fallback: ${escapeHtml(meta.fallbackReason)}</div>`
        : '';

      wrap.innerHTML = `<div class="ai-bubble-bot">
        <div class="ai-bot-body">${rendered.html}</div>
        ${warnTag}
        <div class="ai-bot-meta d-flex align-items-center justify-content-between gap-2 mt-2 pt-1 border-top">
          ${engineTag}
          ${timeTag}
        </div>
      </div>`;

      // Bind Copy / Insert buttons on code blocks
      wrap.querySelectorAll('.ai-copy-code-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
          const blk = rendered.codeBlocks[Number(btn.dataset.blockIdx)];
          if (!blk) return;
          if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(blk.code).then(() => {
              const orig = btn.innerHTML;
              btn.innerHTML = '<i class="bi bi-check2 text-success"></i>';
              setTimeout(() => { btn.innerHTML = orig; }, 1200);
            }).catch(() => {});
          }
        });
      });

      wrap.querySelectorAll('.ai-apply-code-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
          const blk = rendered.codeBlocks[Number(btn.dataset.blockIdx)];
          if (!blk) return;
          const applyFn = bridge.applyCode || bridge.insertCode;
          if (!applyFn) return;
          const res = applyFn(blk.code, {
            mode: 'auto',
            action: (meta && meta.action) || 'chat',
          });
          const label = (res && res.buttonLabel) || 'Đã áp dụng';
          const orig = btn.innerHTML;
          btn.innerHTML = `<i class="bi bi-check2 me-1"></i>${escapeHtml(label)}`;
          setTimeout(() => { btn.innerHTML = orig; }, 1600);
        });
      });

      wrap.querySelectorAll('.ai-replace-all-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
          const blk = rendered.codeBlocks[Number(btn.dataset.blockIdx)];
          if (!blk || !bridge.applyCode) return;
          bridge.applyCode(blk.code, {
            mode: 'replace_all',
            action: (meta && meta.action) || 'chat',
          });
          const orig = btn.innerHTML;
          btn.innerHTML = '<i class="bi bi-check2 text-success"></i>';
          setTimeout(() => { btn.innerHTML = orig; }, 1400);
        });
      });

      messagesEl.appendChild(wrap);
      scrollBottom();
    }

    function appendWelcomeMessage() {
      messagesEl.innerHTML = '';
      const tipKey = bridge.aiConfigured
        ? `Đang sẵn sàng với <strong>Google Gemini (${escapeHtml(bridge.aiModel || 'gemini-3.5-flash')})</strong> + fallback Offline.`
        : 'Đang dùng <strong>Offline Helper</strong> (chưa có <code>GEMINI_API_KEY</code> trong <code>.env</code>). Vẫn dùng tốt 4 nút nhanh &amp; <code>Ctrl+Space</code>!';
      appendBotBubble(
        `Chào bạn! Mình là trợ lý code của CodeSync.\n- Bấm 4 nút nhanh bên trên để **Giải thích**, **Sửa lỗi**, **Viết tiếp**, hoặc **Tối ưu**.\n- Bôi đen đoạn code trong Editor để hỏi đúng đoạn đó.\n- Nhấn **Ctrl+Space** trong Editor để bật gợi ý từ khóa/hàm.`,
        { engine: bridge.aiConfigured ? 'Gemini Ready' : 'Offline Helper' }
      );
      const note = document.createElement('div');
      note.className = 'small text-muted px-1 mb-2';
      note.innerHTML = tipKey;
      messagesEl.appendChild(note);
    }

    function autoResizePrompt() {
      promptInputEl.style.height = 'auto';
      const maxH = 110;
      const nextH = Math.min(promptInputEl.scrollHeight, maxH);
      promptInputEl.style.height = nextH + 'px';
      promptInputEl.style.overflowY = promptInputEl.scrollHeight > maxH ? 'auto' : 'hidden';
    }

    promptInputEl.addEventListener('input', autoResizePrompt);

    async function sendRequest(action, userLabel) {
      if (isBusy) return;
      const customPrompt = promptInputEl.value.trim();
      if (action === 'chat' && !customPrompt) {
        promptInputEl.focus();
        return;
      }

      if (bridge.ensureRightPaneOpen) {
        bridge.ensureRightPaneOpen();
      }
      updateContextInfo();

      const displayLabel = userLabel || customPrompt;
      appendUserBubble(displayLabel);
      if (action === 'chat') {
        promptInputEl.value = '';
        autoResizePrompt();
      }

      const loadingEl = document.createElement('div');
      loadingEl.className = 'ai-msg ai-msg-bot';
      loadingEl.innerHTML = '<div class="ai-bubble-bot text-muted small"><span class="spinner-border spinner-border-sm me-2"></span>Đang suy nghĩ...</div>';
      messagesEl.appendChild(loadingEl);
      scrollBottom();

      isBusy = true;
      if (sendBtnEl) sendBtnEl.disabled = true;
      quickBtns.forEach((b) => { b.disabled = true; });

      const consoleOut = (includeConsoleEl && includeConsoleEl.checked && bridge.getLastConsoleText)
        ? bridge.getLastConsoleText()
        : '';

      try {
        const res = await fetch(`${bridge.apiBase}/rooms/${encodeURIComponent(bridge.roomCode)}/ai-assist`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': bridge.csrfToken,
          },
          body: JSON.stringify({
            action,
            prompt: action === 'chat' ? customPrompt : '',
            code: bridge.getCode ? bridge.getCode() : '',
            selection: bridge.getSelection ? bridge.getSelection() : '',
            file_name: bridge.getFileName ? bridge.getFileName() : '',
            language: bridge.getLanguageSlug ? bridge.getLanguageSlug() : 'python',
            console_output: consoleOut,
            history: history.slice(-4),
          }),
        });
        const data = await res.json();
        loadingEl.remove();

        if (!res.ok || !data.ok) {
          appendBotBubble(`**Lỗi:** ${data.message || `HTTP ${res.status}`}`, { engine: 'Error' });
          return;
        }

        updateModeBadge(data.mode, data.engine, data.fallback_reason);
        appendBotBubble(data.reply || 'Không có nội dung phản hồi.', {
          engine: data.engine,
          timeMs: data.time_ms,
          fallbackReason: data.fallback_reason || '',
          action,
        });

        history.push({ role: 'user', text: displayLabel });
        history.push({ role: 'model', text: String(data.reply || '').slice(0, 1200) });
        if (history.length > 8) {
          history = history.slice(-8);
        }
      } catch (err) {
        loadingEl.remove();
        appendBotBubble(`**Không kết nối được server:** ${err && err.message ? err.message : 'Lỗi mạng'}`, { engine: 'Error' });
      } finally {
        isBusy = false;
        if (sendBtnEl) sendBtnEl.disabled = false;
        quickBtns.forEach((b) => { b.disabled = false; });
      }
    }

    formEl.addEventListener('submit', (e) => {
      e.preventDefault();
      sendRequest('chat', '');
    });

    promptInputEl.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendRequest('chat', '');
      }
    });

    quickBtns.forEach((btn) => {
      btn.addEventListener('click', () => {
        const action = btn.dataset.action || 'explain';
        const labels = {
          explain: 'Giải thích đoạn code hiện tại',
          debug: 'Tìm và sửa lỗi cho code này',
          complete: 'Gợi ý viết tiếp đoạn code này',
          optimize: 'Tối ưu và thêm comment cho code này',
        };
        sendRequest(action, labels[action] || btn.textContent.trim());
      });
    });

    if (clearBtnEl) {
      clearBtnEl.addEventListener('click', () => {
        history = [];
        appendWelcomeMessage();
      });
    }

    if (openAiTabBtn) {
      openAiTabBtn.addEventListener('click', () => {
        if (bridge.ensureRightPaneOpen) {
          bridge.ensureRightPaneOpen();
        }
        updateContextInfo();
        setTimeout(() => promptInputEl.focus(), 120);
      });
    }

    updateModeBadge(bridge.aiConfigured ? 'ready' : 'offline', '', '');
    updateContextInfo();
    autoResizePrompt();
    appendWelcomeMessage();

    return { updateContextInfo };
  }

  window.CodeSyncAI = {
    registerAutocomplete,
    decideSmartApply,
    init,
  };
})();
