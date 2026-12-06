export function initMarkdown({ esc, texToMathML, mermaidToSvg, iconSvg, languageInfo, highlightCode }){
function md(md, streaming=false, options=null){
  const raw = String(md ?? '');

  // ---- Helpers: \boxed{...} -------------------------------------------------
  // MathML support for <menclose> (boxed) is inconsistent across browsers.
  // Instead of relying on MathML boxes, we strip \boxed{...} from TeX and draw a
  // stable HTML/CSS box around the rendered MathML.
  const stripAllBoxed = (tex)=>{
    const s = String(tex ?? '');
    let i = 0;
    let out = '';
    let changed = false;

    const startsWithBoxed = (idx)=> s.slice(idx, idx+6) === '\\boxed';
    const isWS = (ch)=> ch === ' ' || ch === '\t' || ch === '\n' || ch === '\r';

    while (i < s.length){
      if (!startsWithBoxed(i)) { out += s[i++]; continue; }

      // Found "\\boxed". Skip it and any whitespace, then require an opening "{".
      let j = i + 6;
      while (j < s.length && isWS(s[j])) j++;
      if (s[j] !== '{'){ out += s[i++]; continue; } // not a real boxed command

      // Consume the {...} group with brace matching.
      j++; // after '{'
      let depth = 1;
      let inner = '';
      while (j < s.length){
        const ch = s[j];
        if (ch === '\\'){
          // Keep escapes intact
          inner += ch;
          j++;
          if (j < s.length){ inner += s[j]; j++; }
          continue;
        }
        if (ch === '{'){ depth++; inner += ch; j++; continue; }
        if (ch === '}'){
          depth--;
          if (depth === 0){ j++; break; }
          inner += ch; j++; continue;
        }
        inner += ch; j++;
      }
      if (depth !== 0){
        // Unbalanced braces: fall back to literal text.
        out += s[i++];
        continue;
      }

      // Replace the whole \boxed{...} with its content.
      out += inner;
      changed = true;
      i = j;
    }

    return { tex: out, boxed: changed };
  };

  const renderMathHTML = (tex, display)=>{
    const r = stripAllBoxed(tex);
    const mml = texToMathML(r.tex, !!display);
    if (!r.boxed) return mml;
    const boxCls = display ? 'tex-boxed tex-boxed-block' : 'tex-boxed';
    return `<span class="${boxCls}">${mml}</span>`;
  };

  // ---- 1) Extract fenced code blocks (including unfinished streaming blocks) ----
  const blocks = [];
  // Match whole fence lines, remembering the opening fence length. Shorter
  // runs of backticks inside a block are literal code, not nested fences.
  // Keep the existing support for indentation and Windows newlines.
  const fenceLines = /^[ \t]*(`{3,})([^\r\n]*)(\r?\n|$)/gm;
  const parts = [];
  let cursor = 0;
  let activeFence = null;
  let match;
  while ((match = fenceLines.exec(raw)) !== null){
    const [, ticks, tail, newline] = match;
    if (!activeFence){
      // A backtick fence cannot have backticks in its info string.
      // Wait for the opening line to finish, as before, while streaming.
      if (tail.includes('`') || !newline) continue;
      parts.push(raw.slice(cursor, match.index));
      activeFence = { length: ticks.length, lang: tail.trim(), start: fenceLines.lastIndex };
      continue;
    }
    // A closing fence must be at least as long and have no info string.
    if (ticks.length < activeFence.length || !/^[ \t]*$/.test(tail)) continue;
    const code = raw.slice(activeFence.start, match.index).replace(/\r?\n$/, '');
    const i = blocks.length;
    blocks.push({ lang: activeFence.lang, code, open:false });
    parts.push(`@@CODE_${i}@@`);
    // Preserve the closing line's newline for the surrounding Markdown.
    cursor = fenceLines.lastIndex - newline.length;
    activeFence = null;
  }
  if (activeFence){
    const i = blocks.length;
    blocks.push({ lang: activeFence.lang, code: raw.slice(activeFence.start), open:true });
    parts.push(`@@CODE_${i}@@`);
  } else {
    parts.push(raw.slice(cursor));
  }
  let tmp = parts.join('');

  // ---- 2) Extract inline code spans BEFORE escaping/emphasis ----
  // This avoids double-escaping (e.g. `<` inside inline code) while staying safe.
  const inlines = [];
  tmp = tmp.replace(/`([^`\n]+)`/g, (_m, code)=>{
    const i = inlines.length;
    inlines.push(code);
    // Use a token that won't get mangled by emphasis rules.
    // (Older builds used @@IC_0@@; we accept both when restoring.)
    return `@@IC${i}@@`;
  });

  // ---- 2b) Extract LaTeX-style math BEFORE escaping/emphasis ----
  // Supported delimiters:
  // - inline: \( ... \)  or  $ ... $
  // - block:  \[ ... \]  or  $$ ... $$
  //
  // Notes:
  // - Parsing $...$ is intentionally conservative to avoid eating currency like "$10".
  // - For a literal dollar sign, use \\$ (markdown-style escape).
  const mathInline = [];
  const mathBlock = [];

  const isEscapedAt = (s, idx)=>{
    // idx is the position of the delimiter char (e.g. '$')
    let n = 0;
    for (let i = idx - 1; i >= 0 && s[i] === '\\'; i--) n++;
    return (n % 2) === 1;
  };

  const isWord = (c)=> !!c && /[A-Za-z0-9]/.test(c);
  const openOK = (prev)=> !isWord(prev);
  const closeOK = (next)=> !isWord(next);

  const looksLikeMath = (tex)=>{
    const t = String(tex ?? '').trim();
    if (!t) return false;

    // Pure numbers like "$10$" are far more likely currency than math.
    if (/^-?\d+(?:[.,]\d+)*$/.test(t)) return false;

    // TeX-ish signals
    if (/\\[A-Za-z]+/.test(t)) return true;      // commands like \frac, \sqrt, \theta
    if (/[\^_{}=<>]/.test(t)) return true;        // common TeX/math syntax
    if (/[A-Za-z0-9]\s*[\+\-\*\/]\s*[A-Za-z0-9]/.test(t)) return true; // binary op
    if (/^-?\d+[A-Za-z]+$/.test(t)) return true;  // 2x, 10n
    if (/^[A-Za-z]{1,3}$/.test(t)) return true;    // a, x, ab

    return false;
  };

  const extractDollarMath = (s)=>{
    let out = '';
    let i = 0;

    while (i < s.length) {
      const ch = s[i];

      // Backslash-escaped dollar: "\$" -> literal "$"
      if (ch === '\\' && s[i+1] === '$') {
        out += '@@LITDOLLAR@@';
        i += 2;
        continue;
      }

      if (ch !== '$' || isEscapedAt(s, i)) {
        out += ch;
        i++;
        continue;
      }

      // $$ ... $$ (block)
      if (s[i+1] === '$') {
        const start = i;
        i += 2;
        let j = i;
        while (j < s.length) {
          if (s[j] === '$' && s[j+1] === '$' && !isEscapedAt(s, j)) break;
          j++;
        }
        if (j < s.length) {
          const tex = s.slice(i, j);
          const idx = mathBlock.length;
          mathBlock.push(tex);
          out += `@@MB${idx}@@`;
          i = j + 2;
          continue;
        }
        // Unclosed: keep literal
        out += '$$';
        i = start + 2;
        continue;
      }

      // $ ... $ (inline)
      const start = i;
      const prev = s[start-1] || '';
        if (!openOK(prev)) {
        out += '$';
        i = start + 1;
        continue;
      }

      let j = start + 1;
      let crossedLine = false;
      while (j < s.length) {
        // Inline $...$ must stay on one physical line. Without this guard an
        // ordinary currency amount such as "$0.84" can accidentally pair with
        // a later dollar sign (for example "0.84$") several paragraphs away,
        // causing the whole intervening prose to be parsed as TeX/MathML.
        // Multiline math is still supported via $$...$$ and \[...\].
        if (s[j] === '\n' || s[j] === '\r') {
          crossedLine = true;
          break;
        }

        if (s[j] === '$' && !isEscapedAt(s, j)) {
          // Skip $$ (block markers) when looking for an inline close.
          if (s[j+1] === '$') { j += 2; continue; }
          // Also skip if this '$' is the 2nd of a '$$' pair (rare but safe).
          if (s[j-1] === '$') { j++; continue; }
          break;
        }
        j++;
      }

      if (crossedLine || j >= s.length) {
        out += '$';
        i = start + 1;
        continue;
      }

      const closeNext = s[j+1] || '';
      if (!closeOK(closeNext)) {
        out += '$';
        i = start + 1;
        continue;
      }

      const texRaw = s.slice(start + 1, j);

      if (!looksLikeMath(texRaw)) {
        // Not math (likely currency or normal text) -> keep literal '$'
        out += '$';
        i = start + 1;
        continue;
      }

      const idx = mathInline.length;
      mathInline.push(texRaw);
      out += `@@MI${idx}@@`;
      i = j + 1;
    }

    return out;
  };

  // Bracketed math first (can span newlines)
  tmp = tmp.replace(/\\\[([\s\S]*?)\\\]/g, (_m, tex)=>{
    const i = mathBlock.length;
    mathBlock.push(tex);
    return `@@MB${i}@@`;
  });

  tmp = tmp.replace(/\\\(([\s\S]*?)\\\)/g, (_m, tex)=>{
    const i = mathInline.length;
    mathInline.push(tex);
    return `@@MI${i}@@`;
  });

  // Dollar-delimited math ($...$ / $$...$$)
  tmp = extractDollarMath(tmp);
// ---- 3) Escape everything else ----
  tmp = esc(tmp).replace(/@@LITDOLLAR@@/g, ()=>'$');

  // CommonMark does not treat underscores inside words as emphasis delimiters.
  // Protect runs such as the underscores in `lazarus_whisper_input.mp3` before
  // applying the deliberately small emphasis regexes below, then restore them.
  // Without this, `_whisper_` is interpreted as italic and its underscores
  // disappear from filenames, identifiers and similar text.
  const intrawordUnderscores = [];
  tmp = tmp.replace(/([A-Za-z0-9])(_+)(?=[A-Za-z0-9])/g, (_m, left, underscores)=>{
    const i = intrawordUnderscores.length;
    intrawordUnderscores.push(underscores);
    return `${left}@@IWUS${i}@@`;
  });

  // ---- 4) Inline markdown (safe because we've escaped already) ----
  tmp = tmp
    // bold+italic (common forms)
    .replace(/\*\*\*([\s\S]+?)\*\*\*/g, '<strong><em>$1</em></strong>')
    .replace(/___([\s\S]+?)___/g, '<strong><em>$1</em></strong>')
    .replace(/\*\*_([^_\n]+)_\*\*/g, '<strong><em>$1</em></strong>')
    .replace(/__\*([^*\n]+)\*__/g, '<strong><em>$1</em></strong>')
    // bold
    .replace(/\*\*([\s\S]+?)\*\*/g, '<strong>$1</strong>')
    .replace(/__([\s\S]+?)__/g, '<strong>$1</strong>')
    // italic
    .replace(/\*([^\n*]+)\*/g, '<em>$1</em>')
    .replace(/_([^_\n]+)_/g, '<em>$1</em>')
    // strike
    .replace(/~~([^\n~]+)~~/g, '<del>$1</del>')
    // links
    .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>');

  // Restore literal intraword underscores after emphasis parsing.
  tmp = tmp.replace(/@@IWUS(\d+)@@/g, (_m, n)=> intrawordUnderscores[Number(n)] ?? '');

  // ---- 4b) Restore inline code spans ----
  tmp = tmp.replace(/@@IC_?(\d+)@@/g, (_m, n)=>{
    const code = inlines[Number(n)] ?? '';
    return `<code>${esc(code)}</code>`;
  });

  // ---- 4c) Restore inline math ----
  tmp = tmp.replace(/@@(?:MI|MATHI_)(\d+)@@/g, (_m, n)=>{
    const tex = mathInline[Number(n)] ?? '';
    return `<span class="math math-inline">${renderMathHTML(tex, false)}</span>`;
  });

  // ---- 5) Block markdown (headings, lists, blockquotes, hr, tables, paragraphs, code placeholders) ----
  const lines = tmp.split('\n');
  const out = [];
  // Nested lists need a stack (indent-level aware).
  const listStack = []; // {type:'ul'|'ol', level:int, liOpen:bool}
  let inBQ = false;
  let para = [];

  const flushPara = ()=>{
    if (!para.length) return;
    out.push(`<p>${para.join('<br>')}</p>`);
    para = [];
  };

  const closeLists = ()=>{
    while(listStack.length){
      const top = listStack[listStack.length-1];
      if(top.liOpen){ out.push('</li>'); top.liOpen=false; }
      out.push(`</${top.type}>`);
      listStack.pop();
    }
  };

  const closeListsBQ = ()=>{
    closeLists();
    if (inBQ){ out.push('</blockquote>'); inBQ=false; }
  };

  const hardBreakBlock = ()=>{
    flushPara();
    closeListsBQ();
  };

  // Open/continue a nested list stack.
  //
  // For ordered lists we try to preserve explicit numbering (e.g. sectioned
  // reports like "2. ..." / "3. ..."). We only set an <ol start> when the
  // first marker isn't "1" so that classic Markdown style (all items written
  // as "1.") still auto-increments.
  const ensureList = (type, level, startNum)=>{
    const cur = listStack[listStack.length-1];

    const openTag = ()=>{
      if (type === 'ol'){
        const n = Number(startNum);
        if (Number.isFinite(n) && n > 1) return `<ol start="${n}">`;
      }
      return `<${type}>`;
    };

    // Start fresh
    if(!cur){
      out.push(openTag());
      listStack.push({type, level, liOpen:false});
      return;
    }

    // Go deeper: open a nested list inside the current <li>
    if(level > cur.level){
      if(!cur.liOpen){
        // Defensive: if we somehow don't have an open li, open one.
        out.push('<li>');
        cur.liOpen=true;
      }
      out.push(openTag());
      listStack.push({type, level, liOpen:false});
      return;
    }

    // Go up: close lists until we reach the target level
    while(listStack.length && listStack[listStack.length-1].level > level){
      const top = listStack[listStack.length-1];
      if(top.liOpen){ out.push('</li>'); top.liOpen=false; }
      out.push(`</${top.type}>`);
      listStack.pop();
    }

    // Now we're at the right level (or stack is empty)
    const nowTop = listStack[listStack.length-1];
    if(!nowTop){
      out.push(openTag());
      listStack.push({type, level, liOpen:false});
      return;
    }

    // Same level, but list type changes
    if(nowTop.type !== type){
      if(nowTop.liOpen){ out.push('</li>'); nowTop.liOpen=false; }
      out.push(`</${nowTop.type}>`);
      listStack.pop();
      out.push(openTag());
      listStack.push({type, level, liOpen:false});
      return;
    }

    // Same level, same type: close previous li
    if(nowTop.liOpen){ out.push('</li>'); nowTop.liOpen=false; }
  };

  const splitRow = (row)=>{
    let s = row.trim();
    if (s.startsWith('|')) s = s.slice(1);
    if (s.endsWith('|')) s = s.slice(0, -1);
    return s.split('|').map(c=>c.trim());
  };

  const alignFromSep = (cell)=>{
    const c = cell.trim();
    const left = c.startsWith(':');
    const right = c.endsWith(':');
    if (left && right) return 'center';
    if (right) return 'right';
    if (left) return 'left';
    return '';
  };

  // Treat literal <br> tags inside table cells as line breaks.
  // We only do this inside tables to avoid enabling raw HTML elsewhere.
  const fixBrInTableCell = (s)=>{
    const html = String(s ?? '');
    // Avoid converting inside inline code spans (<code>...</code>).
    const parts = html.split(/(<code>[\s\S]*?<\/code>)/g);
    for (let i=0;i<parts.length;i++){
      if (parts[i].startsWith('<code>')) continue;
      parts[i] = parts[i].replace(/&lt;br\s*\/?\s*&gt;/gi, '<br>');
    }
    return parts.join('');
  };

  const isTableSep = (row)=>{
    const r = row.trim();
    if (!r.includes('-') || !r.includes('|')) return false;
    return /^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/.test(r);
  };

  for (let i=0;i<lines.length;i++){
    const t = lines[i].trimEnd();

    // Code block placeholder (as a full line)
    // Allow leading/trailing whitespace so indented fences don't leak @@CODE_x@@.
    // Using \s* here is more robust than trim(), because some editors insert odd whitespace.
    const codeMatch = t.match(/^\s*@@CODE_(\d+)@@\s*$/);
    if (codeMatch){
      hardBreakBlock();
      const idx = Number(codeMatch[1]);
      const b = blocks[idx];
      const cls = b?.lang ? ` class="language-${esc(b.lang)}"` : '';
      const open = b?.open ? ' data-open="1"' : '';
      const langNorm = String(b?.lang || '').trim().toLowerCase();

      // Mermaid (minimal subset) -> inline SVG
      if (langNorm === 'mermaid'){
        let svg = '';
        try{ svg = mermaidToSvg(String(b?.code ?? '')); }catch(_){ svg = ''; }
        if (svg){
          out.push(
            `<div class="codeblock mermaid-block"${open}>` +
              `<button class="code-download" title="Download" aria-label="Download">${iconSvg('download')}</button>` +
              `<button class="code-copy" title="Copy">⧉</button>` +
              `<div class="mmd-wrap">${svg}</div>` +
              `<pre class="mmd-src" hidden><code class="language-mermaid">${esc(b?.code ?? '')}</code></pre>` +
            `</div>`
          );
          continue;
        }
      }

      // Preview support:
      // - html/htm: render as-is
      // - svg (or xml/no lang that looks like <svg>): wrap in a simple HTML document
      const rawCodeForPreview = String(b?.code ?? '');
      const stripped = rawCodeForPreview.replace(/^\s*<\?xml[^>]*>\s*/i, '').trim();
      const looksSvg = /^<svg[\s>]/i.test(stripped);

      const previewType =
        (langNorm === 'html' || langNorm === 'htm') ? 'html' :
        (langNorm === 'svg' || ((langNorm === 'xml' || !langNorm) && looksSvg)) ? 'svg' :
        '';

      const previewBtn = previewType
        ? `<button class="code-preview" data-preview-type="${previewType}" title="Preview" aria-label="Preview">${iconSvg('eye')}</button>`
        : '';

      const downloadBtn = `<button class="code-download" title="Download" aria-label="Download">${iconSvg('download')}</button>`;
      const info = languageInfo(langNorm);
      const label = info?.name || b?.lang || 'Code';
      const codeHtml = highlightCode(rawCodeForPreview, langNorm, {enabled:false});
      out.push(
        `<div class="codeblock codeblock-labeled"${open}>` +
          `<div class="code-language" title="${esc(label)}">${esc(label)}</div>` +
          `${previewBtn}` +
          `${downloadBtn}` +
          `<button class="code-copy" title="Copy">⧉</button>` +
          `<pre><code${cls} data-highlight-lang="${esc(langNorm)}">${codeHtml}</code></pre>` +
        `</div>`
      );
      continue;
    }

    // Block math placeholder (as a full line)
    const mathBlockMatch = t.match(/^\s*@@(?:MB|MATHB_)(\d+)@@\s*$/);
    if (mathBlockMatch){
      hardBreakBlock();
      const idx = Number(mathBlockMatch[1]);
      const tex = (mathBlock[idx] ?? '');
      out.push(`<div class="math math-block">${renderMathHTML(tex, true)}</div>`);
      continue;
    }

    // Blank lines: keep lists open if the next non-empty line continues the list.
    // (Otherwise ordered lists will restart at 1 after each blank line.)
    if (t.trim() === ''){
      if (listStack.length){
        // Look ahead to the next non-empty line
        let j = i + 1;
        while (j < lines.length && String(lines[j] ?? '').trim() === '') j++;
        const nxt = (j < lines.length) ? String(lines[j] ?? '').trimEnd() : '';

        const nextContinuesList =
          /^\s*[-*+]\s+/.test(nxt) ||          // ul
          /^\s*\d+\.\s+/.test(nxt) ||         // ol
          /^\s+\S/.test(nxt);                  // indented continuation

        if (nextContinuesList){
          // End any paragraph, but do NOT close the list.
          flushPara();
          continue;
        }
      }
      hardBreakBlock();
      continue;
    }

    // Table (header row + separator row)
    if (t.includes('|') && i+1 < lines.length && isTableSep(lines[i+1])) {
      hardBreakBlock();

      const headerCells = splitRow(t);
      const sepCells = splitRow(lines[i+1]);
      const aligns = sepCells.map(alignFromSep);

      const rows = [];
      i += 2; // consume header + separator
      for (; i < lines.length; i++) {
        const rowLine = lines[i].trimEnd();
        if (!rowLine.trim()) break;
        if (/^(#{1,6})\s+/.test(rowLine.trim())) break;
        if (/^(?:-{3,}|\*{3,}|_{3,})$/.test(rowLine.trim())) break;
        if (/^\s*@@CODE_(\d+)@@\s*$/.test(rowLine)) break;
        if (!rowLine.includes('|')) break;
        rows.push(splitRow(rowLine));
      }
      i -= 1; // compensate for loop increment

      const ths = headerCells.map((c, idx)=>{
        const a = aligns[idx] ? ` style="text-align:${aligns[idx]}"` : '';
        return `<th${a}>${fixBrInTableCell(c)}</th>`;
      }).join('');

      const trs = rows.map(r=>{
        const tds = headerCells.map((_c, idx)=>{
          const cell = (r[idx] ?? '');
          const a = aligns[idx] ? ` style="text-align:${aligns[idx]}"` : '';
          return `<td${a}>${fixBrInTableCell(cell)}</td>`;
        }).join('');
        return `<tr>${tds}</tr>`;
      }).join('');

      out.push(`<table><thead><tr>${ths}</tr></thead><tbody>${trs}</tbody></table>`);
      continue;
    }

    // Horizontal rule
    if (/^(?:-{3,}|\*{3,}|_{3,})$/.test(t.trim())){
      hardBreakBlock();
      out.push('<hr>');
      continue;
    }

    // Headings
    const h = t.match(/^(#{1,6})\s+(.+)$/);
    if (h){
      hardBreakBlock();
      const lv = h[1].length;
      out.push(`<h${lv}>${h[2].trim()}</h${lv}>`);
      continue;
    }

    // Blockquote
    const bq = t.match(/^&gt;\s?(.*)$/);
    if (bq){
      flushPara();
      if (!inBQ){ closeLists(); out.push('<blockquote>'); inBQ=true; }
      out.push(`<p>${bq[1]}</p>`);
      continue;
    }

    // Unordered list (supports nesting via indentation)
    const ul = t.match(/^(\s*)[-*+]\s+(.+)$/);
    if (ul){
      flushPara();
      if (inBQ){ out.push('</blockquote>'); inBQ=false; }
      const indent = (ul[1]||'').replace(/\t/g,'  ').length;
      const level = Math.floor(indent/2);
      ensureList('ul', level);
      const top = listStack[listStack.length-1];
      out.push(`<li>${ul[2]}`);
      top.liOpen = true;
      continue;
    }

    // Ordered list (supports nesting via indentation)
    const ol = t.match(/^(\s*)(\d+)\.\s+(.+)$/);
    if (ol){
      flushPara();
      if (inBQ){ out.push('</blockquote>'); inBQ=false; }
      const num = Number(ol[2]);
      const indent = (ol[1]||'').replace(/\t/g,'  ').length;
      const level = Math.floor(indent/2);
      ensureList('ol', level, num);
      const top = listStack[listStack.length-1];
      // Preserve explicit numbering when the marker isn't "1.".
      // This keeps report-style numbering intact (1., 2., 3. ...), while still
      // allowing classic Markdown lists written as all "1." to auto-increment.
      const valueAttr = (Number.isFinite(num) && num !== 1) ? ` value="${num}"` : '';
      out.push(`<li${valueAttr}>${ol[3]}`);
      top.liOpen = true;
      continue;
    }

    // Continuation line inside the current list item (keep it simple)
    if (listStack.length){
      const cur = listStack[listStack.length-1];
      if (cur.liOpen && /^\s+\S/.test(t) && !/^(#{1,6})\s+/.test(t.trim()) && !/^\s*@@CODE_(\d+)@@\s*$/.test(t)){
        out.push(`<div class="li-continue">${t.trim()}</div>`);
        continue;
      }
    }

    // Plain paragraph line (we join consecutive lines with <br>)
    if (listStack.length || inBQ) closeListsBQ();
    para.push(t);
  }

  flushPara();
  closeListsBQ();
  return out.join('\n');
}
  return { md };
}
