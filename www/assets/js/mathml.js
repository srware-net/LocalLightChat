export function initMathML(esc){
  // ---------- MathML feature detection (for CSS fallbacks)
  // If the browser can't layout MathML, we add a class so CSS can draw boxed fallbacks.
  const _hasMathML = (()=>{
    try{
      const ns = 'http://www.w3.org/1998/Math/MathML';
      const m = document.createElementNS(ns, 'math');
      m.innerHTML = '<mrow><mi>x</mi><mn>2</mn></mrow>';
      m.style.position = 'absolute';
      m.style.visibility = 'hidden';
      m.style.fontSize = '32px';
      document.body.appendChild(m);
      const ok = m.getBoundingClientRect().height > 0 && m.getBoundingClientRect().width > 0;
      m.remove();
      return ok;
    }catch(e){
      return false;
    }
  })();
  if (!_hasMathML) document.documentElement.classList.add('no-mathml');

  // Some engines can layout basic MathML but don't support <menclose> (used for \boxed).
  // Detect that specifically so we can enable a CSS fallback without double-boxing.
  const _hasMenclose = (()=>{
    if (!_hasMathML) return false;
    try{
      const ns = 'http://www.w3.org/1998/Math/MathML';
      const mBox = document.createElementNS(ns, 'math');
      const mPlain = document.createElementNS(ns, 'math');
      mBox.innerHTML = '<menclose notation="box"><mi>x</mi></menclose>';
      mPlain.innerHTML = '<mi>x</mi>';

      for (const el of [mBox, mPlain]){
        el.style.position = 'absolute';
        el.style.visibility = 'hidden';
        el.style.fontSize = '32px';
        el.style.left = '-9999px';
        el.style.top = '-9999px';
      }
      document.body.appendChild(mBox);
      document.body.appendChild(mPlain);
      const b1 = mBox.getBoundingClientRect();
      const b2 = mPlain.getBoundingClientRect();
      mBox.remove();
      mPlain.remove();

      // If <menclose> works, it should add noticeable extra size compared to plain <mi>.
      // Use a small threshold to avoid false positives.
      return (b1.width - b2.width) > 1.5 && (b1.height - b2.height) > 1.5;
    }catch(e){
      return false;
    }
  })();
  if (_hasMathML && !_hasMenclose) document.documentElement.classList.add('no-menclose');

// ---------- MathML rendering (no external libs) ----------
// This is a pragmatic TeX → MathML converter for the subset we actually use in chat.
// Supported (best-effort): \frac, \sqrt (incl. \sqrt[n]{x}), ^, _, \sum, \prod, \int,
// \begin{matrix|pmatrix|bmatrix|vmatrix|Vmatrix|cases|aligned|align|align*|split} ... \end{...},
// greek letters, and basic operators.
const _mathmlCache = new Map();

const _escXml = (s)=> String(s ?? '').replace(/[&<>]/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;'}[m]));
const _mml = (tag, attrs, children)=>{
  const a = attrs
    ? Object.entries(attrs)
        .filter(([,v])=> v !== null && v !== undefined && v !== '')
        .map(([k,v])=>` ${k}="${String(v).replace(/"/g,'&quot;')}"`).join('')
    : '';
  return `<${tag}${a}>${children ?? ''}</${tag}>`;
};

const _TEX_SYMBOLS = {
  // Greek + common symbols
  alpha:'α', beta:'β', gamma:'γ', delta:'δ', epsilon:'ϵ', varepsilon:'ε', zeta:'ζ', eta:'η', theta:'θ', vartheta:'ϑ',
  iota:'ι', kappa:'κ', lambda:'λ', mu:'μ', nu:'ν', xi:'ξ', pi:'π', varpi:'ϖ', rho:'ρ', varrho:'ϱ', sigma:'σ', varsigma:'ς',
  tau:'τ', upsilon:'υ', phi:'φ', varphi:'ϕ', chi:'χ', psi:'ψ', omega:'ω',
  Gamma:'Γ', Delta:'Δ', Theta:'Θ', Lambda:'Λ', Xi:'Ξ', Pi:'Π', Sigma:'Σ', Upsilon:'Υ', Phi:'Φ', Psi:'Ψ', Omega:'Ω',
  // operators / relations
  cdot:'·', times:'×', pm:'±', leq:'≤', geq:'≥', neq:'≠', approx:'≈', infty:'∞',

  // arrows. Keep common TeX aliases together so equivalent commands never
  // fall through to the generic "unknown command = identifier" fallback.
  to:'→', rightarrow:'→', longrightarrow:'⟶', xrarr:'⟶',
  leftarrow:'←', longleftarrow:'⟵',
  leftrightarrow:'↔', longleftrightarrow:'⟷',
  Rightarrow:'⇒', Longrightarrow:'⟹',
  Leftarrow:'⇐', Longleftarrow:'⟸',
  Leftrightarrow:'⇔', Longleftrightarrow:'⟺',
  mapsto:'↦', longmapsto:'⟼',
  hookrightarrow:'↪', hookleftarrow:'↩',
  uparrow:'↑', downarrow:'↓', updownarrow:'↕',
  Uparrow:'⇑', Downarrow:'⇓', Updownarrow:'⇕',
  nearrow:'↗', searrow:'↘', swarrow:'↙', nwarrow:'↖'
};

// Commands that should be rendered as <mo> operators/relations (spacing matters)
const _TEX_OPS = new Set([
  'cdot','cdotp','times','pm','mp','div',
  'leq','geq','neq','approx','sim','equiv',
  'to','rightarrow','longrightarrow','xrarr',
  'leftarrow','longleftarrow','leftrightarrow','longleftrightarrow',
  'Rightarrow','Longrightarrow','Leftarrow','Longleftarrow','Leftrightarrow','Longleftrightarrow',
  'mapsto','longmapsto','hookrightarrow','hookleftarrow',
  'uparrow','downarrow','updownarrow','Uparrow','Downarrow','Updownarrow',
  'nearrow','searrow','swarrow','nwarrow',
  'in','notin','subset','subseteq','supset','supseteq'
]);


function _texTokenize(input){
  const s = String(input ?? '');
  const t = [];
  let i = 0;
  const push = (type, value)=> t.push({type, value});
  while (i < s.length){
    const ch = s[i];
    if (/\s/.test(ch)){ i++; continue; }

    if (ch === '\\'){
      const next = s[i+1] || '';
      if (next === '\\'){ push('cmd', '\\\\'); i += 2; continue; }

      // Non-letter command like \{, \}, \_, \^, \$, \\, \, etc
      if (!/[A-Za-z]/.test(next)){
        push('cmd', next); // store the single escaped char, WITHOUT the backslash
        i += 2;
        continue;
      }

      let j = i + 1;
      while (j < s.length && /[A-Za-z]/.test(s[j])) j++;
      const name = s.slice(i+1, j); // store WITHOUT the backslash
      // Be forgiving for common TeX accent shorthand like "\\veca" (missing space/braces).
      if (name.startsWith('vec') && name.length > 3){
        push('cmd', 'vec');
        push('ident', name.slice(3));
      } else {
        push('cmd', name);
      }
      i = j;
      continue;
    }

    if ('{}[]()_^&'.includes(ch)){ push('sym', ch); i++; continue; }

    if (/[0-9]/.test(ch)){
      let j = i;
      while (j < s.length && /[0-9.]/.test(s[j])) j++;
      push('num', s.slice(i, j));
      i = j;
      continue;
    }

    if (/[A-Za-z]/.test(ch)){
      let j = i;
      while (j < s.length && /[A-Za-z]/.test(s[j])) j++;
      push('ident', s.slice(i, j));
      i = j;
      continue;
    }

    // everything else as operator char
    push('op', ch);
    i++;
  }
  return t;
}

function _texParser(tokens){
  let i = 0;
  const peek = ()=> tokens[i];
  const next = ()=> tokens[i++];
  const eof  = ()=> i >= tokens.length;

  const node = (mml, meta={})=> ({ mml, ...meta });

  const row = (nodes)=>{
    const parts = nodes.filter(n => n && n.mml !== undefined).map(n => n.mml).filter(Boolean);
    if (!parts.length) return node(_mml('mrow', null, ''));
    if (parts.length === 1) return node(parts[0], nodes[0] || {});
    return node(_mml('mrow', null, parts.join('')));
  };

  const mi = (txt)=> node(_mml('mi', null, _escXml(txt)));
  const mn = (txt)=> node(_mml('mn', null, _escXml(txt)));
  const mo = (txt, meta={})=> node(_mml('mo', null, _escXml(txt)), meta);

  const parseExpression = (stopSym=null)=>{
    const nodes = [];
    while(!eof()){
      const tok = peek();
      if (!tok) break;
      if (stopSym && tok.type==='sym' && tok.value===stopSym) break;
      if (tok.type==='sym' && tok.value==='}') break;
      nodes.push(parsePrimary());
    }
    return row(nodes);
  };

  const parseGroup = ()=>{
    const tok = peek();
    if (tok && tok.type==='sym' && tok.value==='{'){
      next(); // {
      const expr = parseExpression('}');
      if (peek() && peek().type==='sym' && peek().value==='}') next();
      return expr;
    }
    // If braces are missing, accept a single atom.
    return parsePrimary();
  };

  const parseRawTextGroup = ()=>{
    // Consume { ... } into a plain string (used for \text{...})
    let out = '';
    const tok = peek();
    if (!(tok && tok.type==='sym' && tok.value==='{')) return out;
    next(); // {
    let depth = 1;
    while(!eof() && depth > 0){
      const t0 = next();
      if (t0.type==='sym' && t0.value==='{'){ depth++; out += '{'; continue; }
      if (t0.type==='sym' && t0.value==='}'){ depth--; if (depth===0) break; out += '}'; continue; }
      if (t0.type==='cmd'){
        if (t0.value === '\\\\'){ out += '\n'; continue; }
        out += (t0.value.length===1 ? t0.value : ('\\' + t0.value));
        continue;
      }
      out += t0.value;
    }
    return out;
  };

  const parseScriptArg = ()=>{
    const tok = peek();
    if (!tok) return node(_mml('mrow', null, ''));
    if (tok.type==='sym' && tok.value==='{') return parseGroup();
    return parsePrimary();
  };

  const parseMatrixEnv = (name)=>{
    const aligned = ['aligned','align','align*','split'].includes(name);
    // Only the alignment environments need nested table handling here.
    const nestedEnvs = [];
    const rows = [];
    let curRow = [];
    let curCell = [];
    let depth = 0;

    const flushCell = ()=>{
      curRow.push(curCell);
      curCell = [];
    };
    const flushRow = ()=>{
      flushCell();
      rows.push(curRow);
      curRow = [];
    };

    while(!eof()){
      const tok = peek();

      // Preserve nested environments as part of the current aligned cell,
      // including their own & and row separators.
      if (aligned && depth === 0 && tok.type === 'cmd' &&
          (tok.value === 'begin' || tok.value === 'end') &&
          tokens[i+1]?.type === 'sym' && tokens[i+1].value === '{'){
        let j = i + 2;
        let env = '';
        while (j < tokens.length && !(tokens[j].type === 'sym' && tokens[j].value === '}')){
          env += tokens[j++].value;
        }
        if (j < tokens.length && (tok.value === 'begin' || nestedEnvs.length)){
          if (tok.value === 'begin') nestedEnvs.push(env);
          else if (nestedEnvs[nestedEnvs.length-1] === env) nestedEnvs.pop();
          while (i <= j) curCell.push(next());
          continue;
        }
      }

      // End environment? \end{name}
      if (depth === 0 && nestedEnvs.length === 0 && tok.type==='cmd' && tok.value==='end'){
        next(); // end
        // expect {name}
        if (peek() && peek().type==='sym' && peek().value==='{'){
          next();
          let envName = '';
          while(!eof()){
            const tt = next();
            if (tt.type==='sym' && tt.value==='}') break;
            envName += tt.value;
          }
          if (envName.trim() === name) break;
        }
        break;
      }

      // Track group depth so we don't split inside {...}
      if (tok.type==='sym' && tok.value==='{') depth++;
      if (tok.type==='sym' && tok.value==='}') depth = Math.max(0, depth-1);

      // Row separator: \\ at depth 0
      if (depth === 0 && nestedEnvs.length === 0 && tok.type==='cmd' && tok.value==='\\\\'){
        next();
        flushRow();
        continue;
      }

      // Column separator: & at depth 0
      if (depth === 0 && nestedEnvs.length === 0 && tok.type==='sym' && tok.value==='&'){
        next();
        flushCell();
        continue;
      }

      curCell.push(next());
    }

    if (curCell.length || curRow.length) flushRow();

    const mtrs = rows.map(r=>{
      const mtds = r.map((cellToks, column)=>{
        const p2 = _texParser(cellToks);
        const cellExpr = p2.parseExpression();
        // TeX alignment alternates right/left for each equation pair.
        const alignment = column % 2 === 0 ? 'right' : 'left';
        const attrs = aligned ? {columnalign: alignment, style: `text-align:${alignment}`} : null;
        return _mml('mtd', attrs, cellExpr.mml);
      }).join('');
      return _mml('mtr', null, mtds);
    }).join('');

    // Spacing: browsers vary a bit in how tightly they pack mtable rows.
    // Use slightly roomier defaults so vectors/matrices don't look cramped.
    const table = _mml('mtable', aligned
      ? { rowspacing:'0.45em', columnspacing:'0.15em', columnalign:'right left' }
      : { rowspacing:'0.45em', columnspacing:'0.75em' }, mtrs);
    if (aligned) return node(table);

    const fences = {
      matrix: null,
      pmatrix: ['(', ')'],
      bmatrix: ['[', ']'],
      vmatrix: ['|', '|'],
      Vmatrix: ['‖', '‖'],
    };
    const f = fences[name] || null;
    if (!f) return node(table);
    return node(_mml('mrow', null, _mml('mo', null, _escXml(f[0])) + table + _mml('mo', null, _escXml(f[1]))));
  };
  const parseCasesEnv = ()=>{
    // Parses \begin{cases} ... \end{cases}
    // Split rows on \\ and columns on & at top-level (depth 0)
    const rows = [];
    let curRow = [];
    let curCell = [];
    let depth = 0;

    const flushCell = ()=>{
      curRow.push(curCell);
      curCell = [];
    };
    const flushRow = ()=>{
      flushCell();
      rows.push(curRow);
      curRow = [];
    };

    while(!eof()){
      const tok = peek();

      // End environment? \end{cases}
      if (depth === 0 && tok.type==='cmd' && tok.value==='end'){
        next(); // end
        if (peek() && peek().type==='sym' && peek().value==='{'){
          next();
          let envName = '';
          while(!eof()){
            const tt = next();
            if (tt.type==='sym' && tt.value==='}') break;
            envName += tt.value;
          }
          if (envName.trim() === 'cases') break;
        }
        break;
      }

      // Track group depth so we don't split inside {...}
      if (tok.type==='sym' && tok.value==='{'){ depth++; curCell.push(next()); continue; }
      if (tok.type==='sym' && tok.value==='}'){ depth = Math.max(0, depth-1); curCell.push(next()); continue; }

      // Column separator
      if (depth === 0 && tok.type==='sym' && tok.value==='&'){
        next();
        flushCell();
        continue;
      }

      // Row separator
      if (depth === 0 && tok.type==='cmd' && tok.value==='\\\\'){
        next();
        flushRow();
        continue;
      }

      curCell.push(next());
    }

    if (curCell.length || curRow.length) flushRow();

    const mtrs = rows.map(r=>{
      // Ensure 2 columns for cases: expr & condition
      const r2 = (r.length < 2) ? (r.concat([[]]).slice(0,2)) : r.slice(0,2);
      const mtds = r2.map(cellToks=>{
        const p2 = _texParser(cellToks);
        const cellExpr = p2.parseExpression();
        return _mml('mtd', null, cellExpr.mml);
      }).join('');
      return _mml('mtr', null, mtds);
    }).join('');

    const table = _mml('mtable', {
      columnalign: 'left left',
      rowspacing: '0.35em',
      columnspacing: '0.9em'
    }, mtrs);

    // Left curly brace + a little gap before the table
    const brace = _mml('mo', {fence:'true', stretchy:'true'}, _escXml('{'));
    const gap = _mml('mspace', {width:'0.25em'}, '');
    return node(_mml('mrow', null, brace + gap + table));
  };


  const parseAtom = ()=>{
    const tok = peek();
    if (!tok) return node(_mml('mrow', null, ''));

    // group
    if (tok.type==='sym' && tok.value==='{') return parseGroup();

    // numbers / identifiers
    if (tok.type==='num'){ next(); return mn(tok.value); }
    if (tok.type==='ident'){ next(); return mi(tok.value); }

    // delimiters
    if (tok.type==='sym' && '[]()'.includes(tok.value)){ next(); return mo(tok.value); }

    // raw operator char
    if (tok.type==='op'){ next(); return mo(tok.value); }

    // commands
    if (tok.type==='cmd'){
      next();

      // line breaks in non-matrix math: treat as space
      if (tok.value === '\\\\') return node('');

      // spacing commands (\, \; \! etc) show as nothing
      if (tok.value === ',' || tok.value === ';' || tok.value === '!' || tok.value === ' ' || tok.value === 'quad' || tok.value === 'qquad'){
        return node('');
      }

      // escaped special chars like \{, \}, \_, etc are stored as single-char cmd
      if (tok.value.length === 1 && '{}_^%$#&'.includes(tok.value)){
        return mo(tok.value);
      }

      // \left / \right: ignore, consuming an invisible delimiter if present.
      if (tok.value === 'left' || tok.value === 'right'){
        if (peek()?.type === 'op' && peek().value === '.') next();
        return node('');
      }

      if (tok.value === 'frac'){
        const num = parseGroup();
        const den = parseGroup();
        return node(_mml('mfrac', null, num.mml + den.mml));
      }

      if (tok.value === 'sqrt'){
        // optional root index: \sqrt[n]{x}
        if (peek() && peek().type==='sym' && peek().value==='['){
          next(); // [
          const idxExpr = parseExpression(']');
          if (peek() && peek().type==='sym' && peek().value===']') next();
          const rad = parseGroup();
          return node(_mml('mroot', null, rad.mml + idxExpr.mml));
        }
        const rad = parseGroup();
        return node(_mml('msqrt', null, rad.mml));
      }

      if (tok.value === 'text'){
        const txt = parseRawTextGroup();
        // Tokenizer strips whitespace, so add a small inter-word space after text blocks
        // (works well for typical cases like \text{wenn } x \ge 0).
        const t = _mml('mtext', null, _escXml(txt));
        const sp = _mml('mspace', {width:'0.2em'}, '');
        return node(_mml('mrow', null, t + sp));
      }

      // \boxed{...}
      // We intentionally *do not* rely on MathML <menclose> here because support is spotty
      // (and CSS borders on MathML nodes can clip badly). Boxing is handled at the
      // HTML wrapper level in the markdown renderer.
      if (tok.value === 'boxed'){
        const arg = (peek() && peek().type==='sym' && peek().value==='{') ? parseGroup() : parseAtom();
        return arg;
      }

      // Blackboard bold:

      // Blackboard bold: \mathbb{R}, \mathbb{D}_f, etc.
      // Render via MathML mathvariant="double-struck" (no external libs).
      if (tok.value === 'mathbb'){
        const arg = (peek() && peek().type==='sym' && peek().value==='{') ? parseGroup() : parseAtom();
        return node(_mml('mstyle', {mathvariant:'double-struck'}, arg.mml));
      }

      if (tok.value === 'begin'){
        // expect {envName}
        let envName = '';
        if (peek() && peek().type==='sym' && peek().value==='{'){
          next();
          while(!eof()){
            const tt = next();
            if (tt.type==='sym' && tt.value==='}') break;
            envName += tt.value;
          }
        }
        envName = envName.trim();
        if (['matrix','pmatrix','bmatrix','vmatrix','Vmatrix','aligned','align','align*','split'].includes(envName)){
          return parseMatrixEnv(envName);
        }
        if (envName === 'cases'){
          return parseCasesEnv();
        }
        return mi(envName || '');
      }

      // big operators
      if (tok.value === 'sum')  return mo('∑', { bigop:'sum' });
      if (tok.value === 'prod') return mo('∏', { bigop:'prod' });
      if (tok.value === 'int')  return mo('∫', { bigop:'int' });

      // accents
      if (tok.value === 'vec'){
        const arg = (peek() && peek().type==='sym' && peek().value==='{') ? parseGroup() : parseAtom();
        const accent = _mml('mo', {accent:'true'}, _escXml('⃗'));
        return node(_mml('mover', {accent:'true'}, arg.mml + accent));
      }

      // mapped symbols
      if (_TEX_SYMBOLS[tok.value]){
        const ch = _TEX_SYMBOLS[tok.value];
        return _TEX_OPS.has(tok.value) ? mo(ch) : mi(ch);
      }

      // default: treat unknown command as identifier (best effort)
      return mi(tok.value);
    }

    next();
    return mi(tok.value || '');
  };

  const applyScripts = (base)=>{
    let sub = null, sup = null;

    while(!eof()){
      const tok = peek();
      if (!tok || tok.type!=='sym' || (tok.value!=='_' && tok.value!=='^')) break;
      next(); // _ or ^
      const arg = parseScriptArg();
      if (tok.value === '_') sub = arg;
      else sup = arg;
    }

    if (!sub && !sup) return base;

    if (sub && sup){
      if (base.bigop === 'sum' || base.bigop === 'prod') return node(_mml('munderover', null, base.mml + sub.mml + sup.mml));
      return node(_mml('msubsup', null, base.mml + sub.mml + sup.mml));
    }
    if (sub){
      if (base.bigop === 'sum' || base.bigop === 'prod') return node(_mml('munder', null, base.mml + sub.mml));
      return node(_mml('msub', null, base.mml + sub.mml));
    }
    if (sup){
      if (base.bigop === 'sum' || base.bigop === 'prod') return node(_mml('mover', null, base.mml + sup.mml));
      return node(_mml('msup', null, base.mml + sup.mml));
    }
    return base;
  };

  const parsePrimary = ()=> applyScripts(parseAtom());

  return { parseExpression };
}

const texToMathML = (tex, display=false)=>{
  const raw = String(tex ?? '');
  const key = (display ? 'B|' : 'I|') + raw;
  if (_mathmlCache.has(key)) return _mathmlCache.get(key);

  let out = '';
  try{
    const tokens = _texTokenize(raw);
    const p = _texParser(tokens);
    const expr = p.parseExpression();
    const body = _mml('mstyle', {displaystyle: display ? 'true' : 'false'}, expr.mml);
    out = display ? _mml('math', {display:'block'}, body) : _mml('math', null, body);
  }catch(_e){
    out = `<code>${esc(raw)}</code>`;
  }

  _mathmlCache.set(key, out);
  return out;
};

  return { texToMathML };
}
