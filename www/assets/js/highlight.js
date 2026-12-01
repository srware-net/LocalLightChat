/* LocalLightChat native, display-only syntax lexer. No dependencies. */
const words = s => new Set(s.split(/\s+/).filter(Boolean));
const escape = s => s.replace(/[&<>"'\r]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;','\r':'&#13;'}[c]));
const definitions = Object.create(null), aliases = Object.create(null);
function define(id, name, alias, opts={}) {
  definitions[id] = {...opts, name, keywords:words(opts.keywords || ''), types:words(opts.types || ''), literals:words(opts.literals || 'true false null')};
  for (const a of [id,...alias.split(' ').filter(Boolean)]) aliases[a]=id;
}
const cstyle = {line:['//'], block:[['/*','*/']], strings:['"',"'"]};
const common='if else for while do switch case default break continue return throw try catch finally new class public private protected static const import export';
define('javascript','JavaScript','js mjs cjs jsx',{...cstyle,strings:['"',"'",'`'],keywords:common+' let var function async await yield of in typeof instanceof delete void debugger with extends super this get set',literals:'true false null undefined NaN Infinity',types:'Array Object String Number Boolean Promise Map Set Date RegExp Error Symbol BigInt'});
define('typescript','TypeScript','ts tsx',{...cstyle,strings:['"',"'",'`'],keywords:common+' let var function async await yield of in typeof instanceof delete void extends super this get set interface type enum namespace declare abstract implements readonly keyof infer satisfies as is asserts',types:'string number boolean unknown never any void bigint symbol object Array Promise Record Partial Readonly Map Set',literals:'true false null undefined NaN Infinity'});
define('python','Python','py python3',{line:['#'],strings:['"""',"'''",'"',"'"],keywords:'and as assert async await break class continue def del elif else except finally for from global if import in is lambda nonlocal not or pass raise return try while with yield match case',literals:'True False None NotImplemented Ellipsis',types:'int float str bool list dict tuple set bytes object type range'});
define('php','PHP','php8',{...cstyle,line:['//','#'],dollar:true,insensitive:true,keywords:common+' function fn echo print require require_once include include_once namespace use trait interface extends implements abstract final readonly match foreach as global isset empty unset array yield from endif endforeach endfor endwhile endswitch declare enddeclare self parent',types:'int float string bool array object mixed never void iterable callable',literals:'true false null'});
define('c','C','h',{...cstyle,preprocessor:true,keywords:'if else for while do switch case default break continue return goto sizeof typedef struct union enum const static extern volatile inline register auto restrict _Atomic _Generic',types:'int char float double void short long unsigned signed size_t bool',literals:'true false NULL'});
define('cpp','C++','c++ cxx cc hpp hxx',{...cstyle,preprocessor:true,keywords:common+' namespace using template typename concept requires constexpr consteval constinit noexcept mutable friend virtual override final operator delete this struct union enum typedef auto decltype sizeof alignof static_assert co_await co_return co_yield',types:'int char float double void short long unsigned signed bool size_t string vector std',literals:'true false nullptr NULL'});
define('csharp','C#','cs c#',{...cstyle,preprocessor:true,keywords:common+' using namespace struct record interface enum delegate event internal sealed abstract override virtual async await foreach in is as ref out params var get set init yield lock checked unchecked this base operator',types:'int uint long ulong short ushort byte sbyte float double decimal char string bool object void dynamic Task',literals:'true false null'});
define('java','Java','',{...cstyle,strings:['"""','"',"'"],keywords:common+' package interface enum record extends implements abstract final synchronized native transient volatile throws assert this super instanceof var sealed permits',types:'int long short byte float double char boolean void String Object Integer List Map Set',literals:'true false null'});
define('kotlin','Kotlin','kt kts',{...cstyle,strings:['"""','"',"'"],keywords:'fun val var class interface object companion data sealed enum annotation abstract override open internal public private protected suspend inline reified when if else for while do return break continue try catch finally throw is in as typealias import package this super by constructor init',types:'Int Long Short Byte Double Float Boolean Char String Unit Any Nothing List Map Set',literals:'true false null'});
define('swift','Swift','',{...cstyle,strings:['"""','"'],keywords:'import let var func class struct enum protocol extension public private fileprivate internal open static final override mutating nonmutating init deinit self super if else guard switch case default for in while repeat break continue return throw throws rethrows try catch do defer async await actor some any where typealias associatedtype as is',types:'Int UInt Double Float Bool String Character Array Dictionary Set Void Any',literals:'true false nil'});
define('rust','Rust','rs',{...cstyle,strings:['"',"'"],rust:true,keywords:'fn let mut pub crate mod use struct enum trait impl type const static unsafe extern move async await dyn ref match if else for while loop in break continue return as where self Self super',types:'i8 i16 i32 i64 i128 isize u8 u16 u32 u64 u128 usize f32 f64 bool char str String Vec Option Result',literals:'true false Some None Ok Err'});
define('go','Go','golang',{...cstyle,strings:['"',"'",'`'],keywords:'package import func var const type struct interface map chan go defer select case default if else for range switch break continue fallthrough goto return',types:'int int8 int16 int32 int64 uint uint8 uint16 uint32 uint64 uintptr float32 float64 complex64 complex128 bool byte rune string error any',literals:'true false nil iota'});
define('bash','Shell / Bash','sh shell zsh fish shellscript',{line:['#'],strings:['"',"'",'`'],dollar:true,keywords:'if then else elif fi for while until do done case esac in function select time coproc local export readonly declare unset return break continue source set echo printf read cd exit test'});
define('powershell','PowerShell','ps1 pwsh posh',{line:['#'],block:[['<#','#>']],strings:['"',"'"],dollar:true,insensitive:true,keywords:'function param begin process end if elseif else switch foreach for while do until break continue return throw try catch finally trap filter class enum using in exit',literals:'true false null'});
define('sql','SQL','mysql postgresql postgres plsql sqlite tsql',{line:['--'],block:[['/*','*/']],strings:["'",'"','`'],insensitive:true, doubled:true,keywords:'select from where join inner left right full outer cross on as distinct group by order having limit offset union all intersect except insert into values update set delete create alter drop table view index database schema trigger procedure function begin end transaction commit rollback with recursive case when then else exists in is not and or like between asc desc primary key foreign references constraint unique default nulls returning over partition window grant revoke truncate',types:'int integer bigint smallint decimal numeric float real double varchar char text date timestamp boolean blob json uuid',literals:'true false null'});
define('json','JSON','jsonc json5',{strings:['"'],json:true,literals:'true false null'});
define('yaml','YAML','yml',{line:['#'],strings:['"',"'"],keyColon:true,literals:'true false null yes no on off ~'});
define('toml','TOML','',{line:['#'],strings:['"""',"'''",'"',"'"],keyEqual:true});
define('ini','INI','cfg conf properties',{line:[';','#'],strings:['"',"'"],keyEqual:true});
define('lua','Lua','',{line:['--'],block:[['--[[',']]']],strings:['"',"'",'[['],keywords:'and break do else elseif end for function goto if in local not or repeat return then until while',literals:'true false nil'});
define('dockerfile','Dockerfile','docker',{line:['#'],strings:['"',"'"],dollar:true,insensitive:true,keywords:'from run cmd label expose env add copy entrypoint volume user workdir arg onbuild stopsignal healthcheck shell maintainer as'});
define('batch','Batch','bat cmd dos',{line:['::'],strings:['"'],insensitive:true,batch:true,keywords:'echo set setlocal endlocal if else for in do goto call exit rem shift pause start pushd popd copy del mkdir cd exist defined not equ neq lss leq gtr geq'});
define('css','CSS','scss less',{block:[['/*','*/']],strings:['"',"'"],css:true,keywords:'important inherit initial unset revert none auto'});
define('html','HTML','htm xhtml',{markup:true});
define('xml','XML','xsl xslt',{markup:true});
define('svg','SVG','',{markup:true});
define('markdown','Markdown','md mdx',{markdown:true});
define('diff','Diff','patch',{diff:true});
export function languageInfo(lang) {
  const key=String(lang || '').trim().toLowerCase().split(/\s+/)[0];
  const id=aliases[key];
  return id ? {id,name:definitions[id].name} : null;
}
const ident=/[\p{L}_$][\p{L}\p{N}_$]*/uy;
const number=/(?:0[xX][\da-fA-F_]+|0[bB][01_]+|0[oO][0-7_]+|(?:\d[\d_]*(?:\.[\d_]*)?|\.\d[\d_]*)(?:[eE][+-]?[\d_]+)?)(?:[fFuUlLnN](?![\w$]))?/y;
function matchAt(re,s,i){re.lastIndex=i;return re.exec(s)?.[0] || '';}
function quotedEnd(s,i,q,d) {
  const end=q==='[[' ? ']]' : q;
  let p=i+q.length;
  while(p<s.length){
    if(s[p]==='\\' && q!=='[[' && !d.markup){p=Math.min(s.length,p+2);continue;}
    if(s.startsWith(end,p)){
      if(d.doubled && s.startsWith(end+end,p)){p+=2*end.length;continue;}
      return p+end.length;
    }
    p++;
  }
  return p;
}
// Preserve nested JS template strings as a single string token. Interpolation
// contents are deliberately not parsed as full JS expressions.
function templateEnd(s,i,depth=0){
  if(depth>32)return s.length;
  let p=i+1;
  while(p<s.length){
    if(s[p]==='\\'){p=Math.min(s.length,p+2);continue;}
    if(s[p]==='`')return p+1;
    if(s.startsWith('${',p)){
      p+=2;let braces=1;
      while(p<s.length && braces){
        if(s[p]==='"'||s[p]==="'"){p=quotedEnd(s,p,s[p],{});continue;}
        if(s[p]==='`'){p=templateEnd(s,p,depth+1);continue;}
        if(s.startsWith('//',p)){const e=s.indexOf('\n',p+2);p=e<0?s.length:e;continue;}
        if(s.startsWith('/*',p)){const e=s.indexOf('*/',p+2);p=e<0?s.length:e+2;continue;}
        if(s[p]==='{')braces++;
        if(s[p]==='}')braces--;
        p++;
      }
      continue;
    }
    p++;
  }
  return p;
}
function phpEnd(s,i){
  let p=i+3;
  while(p<s.length){
    if(s.startsWith('?>',p))return p+2;
    if(s[p]==='"'||s[p]==="'"||s[p]==='`'){p=quotedEnd(s,p,s[p],{});continue;}
    if(s.startsWith('/*',p)){const e=s.indexOf('*/',p+2);p=e<0?s.length:e+2;continue;}
    if(s.startsWith('//',p)||s[p]==='#'){
      const e=s.indexOf('\n',p), close=s.slice(p,e<0?s.length:e).indexOf('?>');
      if(close>=0)return p+close+2;
      p=e<0?s.length:e;continue;
    }
    p++;
  }
  return p;
}
function* lexical(s,d,base=0,start=0,checkpoints=false) {
  let i=start, steps=0, lastCheckpoint=start;
  const terminators=Object.create(null);
  function terminator(ch,from){
    let next=terminators[ch];
    if(next===undefined || next<from){const at=s.indexOf(ch,from);next=terminators[ch]=at<0?Infinity:at;}
    return next;
  }
  function emit(kind,end){const t=[kind,base+i,base+end];i=end;return t;}
  while(i<s.length){
    if ((++steps & 1023)===0) yield null;
    const c=s[i];
    const lineStart=i===0||s[i-1]==='\n';
    if(lineStart && (d.diff||d.markdown||d.preprocessor||d.batch||d.keyEqual)){
      const e=s.indexOf('\n',i), end=e<0?s.length:e, line=s.slice(i,end);
      if(d.diff && /^(?:[+-]|@@|diff |index )/.test(line)){yield emit(line.startsWith('+++')||line.startsWith('---')||line.startsWith('@@')||/^(diff |index )/.test(line)?'meta':line[0]==='+'?'addition':'deletion',end);continue;}
      if(d.markdown && /^(?:\s{0,3}#{1,6}\s|\s*```|\s*~~~|\s*>)/.test(line)){yield emit('meta',end);continue;}
      if(d.preprocessor && /^\s*#/.test(line)){yield emit('meta',end);continue;}
      if(d.batch && /^\s*(?:rem\b|::)/i.test(line)){yield emit('comment',end);continue;}
      if(d.keyEqual && /^\s*\[.*\]/.test(line)){yield emit('meta',end);continue;}
    }
    const block=d.block?.find(([start])=>s.startsWith(start,i));
    if(block){const e=s.indexOf(block[1],i+block[0].length);yield emit('comment',e<0?s.length:e+block[1].length);continue;}
    if(d.line?.some(start=>s.startsWith(start,i)) && !(d===definitions.php && s.startsWith('#[',i))){let e=s.indexOf('\n',i);if(d===definitions.php){const close=s.slice(i,e<0?s.length:e).indexOf('?>');if(close>=0)e=i+close;}yield emit('comment',e<0?s.length:e);continue;}
    if(d===definitions.php && (s.slice(i,i+5).toLowerCase()==='<?php'||s.startsWith('<?=',i)||s.startsWith('?>',i))){yield emit('meta',i+(s.slice(i,i+5).toLowerCase()==='<?php'?5:s.startsWith('<?=',i)?3:2));continue;}
    const q=d.strings?.find(q=>s.startsWith(q,i));
    if(q && !(d.rust && q==="'" && matchAt(/'[a-zA-Z_]\w*(?![\w'])/y,s,i))){
      const end=q==='`' && (d===definitions.javascript||d===definitions.typescript) ? templateEnd(s,i) : quotedEnd(s,i,q,d); let kind='string';
      if(d.json||d.keyColon||d.keyEqual){const next=matchAt(/[ \t]*[:=]/y,s,end);if(next && (d.keyEqual?next.endsWith('='):next.endsWith(':')))kind='attribute';}
      yield emit(kind,end);continue;
    }
    if(d.markdown){
      const m=c==='[' && terminator(')',i+1)<terminator('\n',i+1) ? matchAt(/\[[^\[\]\n]+\]\([^\n)]*\)/y,s,i) : (c==='`'||c==='*') ? matchAt(/`[^`\n]*`|\*\*[^*\n]+\*\*/y,s,i) : '';
      if(m){yield emit('string',i+m.length);continue;}
    }
    if(d.dollar && c==='$'){
      const m=s.startsWith('${',i) && terminator('}',i+2)<terminator('\n',i+2) ? matchAt(/\$\{[^}\n]*\}/y,s,i) : matchAt(/\$(?:[\w:]+|[?@#!*\-$])/y,s,i);
      if(m){yield emit('variable',i+m.length);continue;}
    }
    if(d.batch && c==='%'){const m=matchAt(/%[\w]+%|%[0-9*]|%%[a-z]/iy,s,i);if(m){yield emit('variable',i+m.length);continue;}}
    if(d.css){const m=matchAt(/#[\da-fA-F]{3,8}(?![\w-])|@[\w-]+|--[\w-]+/y,s,i);if(m){yield emit(c==='#'?'number':c==='@'?'meta':'variable',i+m.length);continue;}}
    if(/[\d.]/.test(c)){const m=matchAt(number,s,i);if(m){yield emit('number',i+m.length);continue;}}
    const w=matchAt(d.css?/-?[\p{L}_][\p{L}\p{N}_-]*/uy:ident,s,i);
    if(w){const k=d.insensitive?w.toLowerCase():w;const end=i+w.length;
      let kind=d.literals.has(k)?'literal':d.keywords.has(k)?'keyword':d.types.has(k)?'type':'';
      if(!kind && (d.keyColon||d.css||d.keyEqual) && matchAt(d.keyEqual?/[ \t]*=/y:/[ \t]*:/y,s,end))kind='attribute';
      if(!kind && !d.json && !d.keyColon && !d.keyEqual && !d.diff && !d.markdown && matchAt(/[ \t]*\(/y,s,end))kind='function';
      if(kind)yield emit(kind,end);else i=end;
      continue;
    }
    i++;
    // Only resume outside a string/comment. Newlines and consumed JSON/JS
    // separators are stable when more characters arrive later.
    if(checkpoints && (c==='\n' || ((d.json||d===definitions.javascript||d===definitions.typescript) && i-lastCheckpoint>=512 && /[;,{}\[\]]/.test(c)))){
      lastCheckpoint=i;yield {offset:base+i};
    }
  }
}
function* markup(s,d,base=0,start=0,checkpoints=false) {
  let i=start, steps=0;
  while(i<s.length){
    if ((++steps & 1023)===0) yield null;
    if(s[i]!=='<'){const e=s.indexOf('<',i);const end=e<0?s.length:e;i=end;continue;}
    const special=[['<!--','-->','comment'],['<![CDATA[',']]>','string'],['<?xml','?>','meta'],['<!','>','meta']].find(([a])=>s.startsWith(a,i));
    if(special){const e=s.indexOf(special[1],i+special[0].length), end=e<0?s.length:e+special[1].length;yield [special[2],base+i,base+end];i=end;if(checkpoints && e>=0)yield {offset:base+i};continue;}
    if(d===definitions.html && (s.slice(i,i+5).toLowerCase()==='<?php'||s.startsWith('<?=',i))){const end=phpEnd(s,i);yield* lexical(s.slice(i,end),definitions.php,base+i);i=end;continue;}
    const tag=matchAt(/<\/?[a-zA-Z_][\w:.-]*/y,s,i);
    if(!tag){i++;continue;}
    yield ['tag',base+i,base+i+tag.length];i+=tag.length;let closed=false, terminated=false;
    while(i<s.length){
      if ((++steps & 1023)===0) yield null;
      const c=s[i];
      if(c==='>'||s.startsWith('/>',i)){const end=i+(c==='>'?1:2);yield ['tag',base+i,base+end];closed=c==='>';terminated=true;i=end;break;}
      if(c==='"'||c==="'"){const e=quotedEnd(s,i,c,{markup:true});yield ['string',base+i,base+e];i=e;continue;}
      const attr=matchAt(/[^\s=<>"'/]+/y,s,i);
      if(attr){yield ['attribute',base+i,base+i+attr.length];i+=attr.length;continue;}
      i++;
    }
    const tagName=tag.slice(1).toLowerCase();
    if(closed && (d===definitions.html||d===definitions.svg) && (tagName==='script'||tagName==='style')){
      const re=tagName==='script'?/<\/script(?=[\s>])/ig:/<\/style(?=[\s>])/ig;re.lastIndex=i;const m=re.exec(s),end=m?m.index:s.length;
      yield* lexical(s.slice(i,end),definitions[tagName==='script'?'javascript':'css'],base+i);i=end;
    }else if(checkpoints && terminated)yield {offset:base+i};
  }
}

// Offsets are UTF-16 (the same indexing used by DOM Range). The lexer always
// scans the whole block, including multiline tokens and embedded languages.
function lexerMode(s,lang){
  const id=languageInfo(lang)?.id;
  return id==='php' && /<\?(?:php\b|=)/i.test(s) ? 'html' : id;
}
function* tokenStream(s,mode,start=0,checkpoints=false){
  if(!mode || !s) return;
  const d=definitions[mode];
  if(d.markup)yield* markup(s,d,0,start,checkpoints);
  else yield* lexical(s,d,0,start,checkpoints);
}
export function* highlightTokens(code,lang) {
  const s=String(code ?? '');
  yield* tokenStream(s,lexerMode(s,lang));
}
// Pure HTML renderer for non-DOM callers; disabled is the original escape-only
// path. The live UI does not create token spans on modern browsers.
export function highlightCode(code,lang,{enabled=true}={}) {
  const s=String(code ?? '');
  if(!enabled || !languageInfo(lang)) return escape(s);
  const out=[];let end=0;
  for(const token of highlightTokens(s,lang)){
    if(!token)continue;
    const [kind,a,b]=token;
    if(a>end)out.push(escape(s.slice(end,a)));
    out.push(`<span class="hl-${kind}">${escape(s.slice(a,b))}</span>`);end=b;
  }
  out.push(escape(s.slice(end)));return out.join('');
}

// CSS Custom Highlight paints ranges without a DOM element for each token.
// Keep modest text-node sizes to avoid putting thousands of ranges on one node.
// A StaticRange is immutable, so appending text does not shift old offsets.
const CODE_SELECTOR='.codeblock-labeled pre > code[data-highlight-lang]';
const records=new Map(), pending=new Set(), colors=new Map();
const CHUNK=4096, SLICE_MS=5, SLICE_STEPS=512;
const now=()=>globalThis.performance?.now() ?? Date.now();
let timer=null, timerDue=Infinity;
function nativeAvailable(){
  return typeof globalThis.Highlight==='function' && typeof globalThis.StaticRange==='function' && !!globalThis.CSS?.highlights;
}
function colorSet(kind){
  let h=colors.get(kind);
  if(!h){h=new Highlight();CSS.highlights.set('llc-hl-'+kind,h);colors.set(kind,h);}
  return h;
}
function dropRanges(rec){
  for(const entry of rec.ranges) colors.get(entry.kind)?.delete(entry.range);
  rec.ranges=[];
}
function restorePlain(rec){
  if(!rec.code.isConnected)return;
  const pre=rec.code.parentElement, left=pre?.scrollLeft, top=pre?.scrollTop;
  rec.code.textContent=rec.source;
  if(pre){pre.scrollLeft=left;pre.scrollTop=top;}
}
function dispose(rec,restore=false){
  pending.delete(rec);records.delete(rec.code);dropRanges(rec);rec.job=null;
  if(restore)restorePlain(rec);
}
function sweepDetached(){
  for(const rec of records.values())if(!rec.code.isConnected)dispose(rec);
}
function trimColors(){
  for(const [kind,h] of colors)if(!h.size){CSS.highlights.delete('llc-hl-'+kind);colors.delete(kind);}
}
export function clearHighlights(root){
  if(!root){
    for(const kind of colors.keys())CSS.highlights.delete('llc-hl-'+kind);
    colors.clear();
    for(const rec of records.values())restorePlain(rec);
    records.clear();pending.clear();
  }else for(const rec of records.values())if(root.contains(rec.code))dispose(rec,true);
  trimColors();
  if(!pending.size && timer!==null){clearTimeout(timer);timer=null;timerDue=Infinity;}
}
// Avoid splitting a surrogate pair across text nodes.
function safeCut(s,end){return end>0 && end<s.length && ((/[\uD800-\uDBFF]/.test(s[end-1]) && /[\uDC00-\uDFFF]/.test(s[end])) || (s[end-1]==='\r' && s[end]==='\n')) ? end-1 : end;}
function appendText(rec,delta,offset){
  let i=0, last=rec.chunks.at(-1);
  if(last && delta){
    let room=Math.max(0,CHUNK-last.node.length);
    if((/[\uD800-\uDBFF]/.test(last.node.data.slice(-1)) && /^[\uDC00-\uDFFF]/.test(delta)) || (last.node.data.endsWith('\r') && delta.startsWith('\n')))room=Math.max(room,1);
    const end=safeCut(delta,Math.min(delta.length,room));
    if(end){last.node.appendData(delta.slice(0,end));i=end;}
  }
  const frag=rec.code.ownerDocument.createDocumentFragment();
  while(i<delta.length){
    const end=safeCut(delta,Math.min(delta.length,i+CHUNK));
    const node=rec.code.ownerDocument.createTextNode(delta.slice(i,end));
    rec.chunks.push({offset:offset+i,node});frag.appendChild(node);i=end;
  }
  rec.code.appendChild(frag);
}
function resetSource(rec,raw){
  dropRanges(rec);rec.job=null;rec.painted=null;rec.checkpoint=null;rec.mode=null;rec.chunks=[];
  rec.code.textContent='';
  if(rec.native)appendText(rec,raw,0);else rec.code.textContent=raw;
  rec.source=raw;
}
function updateSource(rec,raw){
  if(raw===rec.source)return;
  if(raw.startsWith(rec.source)){
    const delta=raw.slice(rec.source.length);
    if(rec.native)appendText(rec,delta,rec.source.length);
    else rec.code.appendChild(rec.code.ownerDocument.createTextNode(delta));
    rec.source=raw;
  }else resetSource(rec,raw);
}
function boundary(rec,offset,end){
  // Binary search for a chunk. End offsets at a boundary belong to the
  // preceding chunk (no zero-length fragment at the next node).
  const chunks=rec.chunks;let lo=0,hi=chunks.length-1;
  while(lo<hi){const mid=(lo+hi+1)>>1;if(chunks[mid].offset<offset || (!end && chunks[mid].offset===offset))lo=mid;else hi=mid-1;}
  const chunk=chunks[lo];return [chunk.node,offset-chunk.offset];
}
function applyToken(rec,job,token){
  const [kind,a,b]=token;
  if(rec.native){
    const i=job.index++, old=rec.ranges[i];
    if(old && old.kind===kind && old.a===a && old.b===b)return;
    if(old)colors.get(old.kind)?.delete(old.range);
    const [startContainer,startOffset]=boundary(rec,a,false), [endContainer,endOffset]=boundary(rec,b,true);
    const range=new StaticRange({startContainer,startOffset,endContainer,endOffset});
    colorSet(kind).add(range);rec.ranges[i]={kind,a,b,range};
  }else{
    const doc=rec.code.ownerDocument;
    if(a>job.end)job.fragment.appendChild(doc.createTextNode(job.source.slice(job.end,a)));
    const span=doc.createElement('span');span.className='hl-'+kind;span.textContent=job.source.slice(a,b);job.fragment.appendChild(span);job.end=b;
  }
}
function startJob(rec){
  const source=rec.source;
  rec.lastStart=now();
  const mode=lexerMode(source,rec.lang);
  const checkpoint=rec.native && rec.mode===mode && rec.checkpoint ? rec.checkpoint : {offset:0,index:0};
  rec.job={source,mode,checkpoint,iterator:tokenStream(source,mode,checkpoint.offset,rec.native),index:checkpoint.index,end:0,done:false,
    fragment:rec.native?null:rec.code.ownerDocument.createDocumentFragment()};
}
function finishJob(rec,job){
  if(!rec.native){
    // Legacy browsers receive full highlighting too. A growing block keeps its
    // raw text visible while the next full colored snapshot is prepared.
    const doc=rec.code.ownerDocument;
    job.fragment.appendChild(doc.createTextNode(job.source.slice(job.end)+rec.source.slice(job.source.length)));
    rec.code.replaceChildren(job.fragment);
  }
  rec.painted=job.source;rec.mode=job.mode;rec.checkpoint=job.checkpoint;rec.job=null;
}
function liveInterval(rec){return rec.source.length<10000?80:rec.source.length<60000?200:500;}
function due(rec){return rec.job||!rec.live||rec.painted===null?0:rec.lastStart+liveInterval(rec);}
function schedule(){
  if(!pending.size)return;
  let next=Infinity;
  for(const rec of pending)next=Math.min(next,due(rec));
  const target=Math.max(now(),next);
  if(timer!==null && timerDue<=target)return;
  if(timer!==null)clearTimeout(timer);
  timerDue=target;timer=setTimeout(run,Math.max(0,target-now()));
}
function run(){
  timer=null;timerDue=Infinity;
  const deadline=now()+SLICE_MS;
  // Rotate processed records so one huge block cannot starve the others.
  const ready=Array.from(pending);let steps=0;
  for(const rec of ready){
    if(steps>=SLICE_STEPS || now()>=deadline)break;
    if(!rec.code.isConnected){dispose(rec);continue;}
    if(due(rec)>now())continue;
    pending.delete(rec);
    try{
      if(!rec.job)startJob(rec);
      const job=rec.job;
      while(steps<SLICE_STEPS && now()<deadline){
        steps++;
        if(!job.done){
          const next=job.iterator.next();
          if(!next.done){
            if(Array.isArray(next.value))applyToken(rec,job,next.value);
            else if(next.value)job.checkpoint={offset:next.value.offset,index:job.index};
            continue;
          }
          job.done=true;
        }
        if(rec.native && rec.ranges.length>job.index){
          const old=rec.ranges.pop();colors.get(old.kind)?.delete(old.range);continue;
        }
        finishJob(rec,job);break;
      }
      if(rec.job || rec.painted!==rec.source)pending.add(rec);
    }catch(err){
      // A rendering failure must never affect the raw chat content.
      dispose(rec,true);console.error('Syntax highlighting failed',err);
    }
  }
  trimColors();schedule();
}
export function paintHighlights(root,live=false){
  sweepDetached();
  for(const code of root.querySelectorAll(CODE_SELECTOR)){
    const lang=code.dataset.highlightLang;
    if(!languageInfo(lang))continue;
    let rec=records.get(code);
    const raw=rec ? rec.source : code.textContent;
    if(rec && rec.lang!==lang){dispose(rec,true);rec=null;}
    if(!rec){
      rec={code,lang,native:nativeAvailable(),source:'',painted:null,chunks:[],ranges:[],job:null,lastStart:-Infinity,live:false};
      records.set(code,rec);resetSource(rec,raw);
    }else updateSource(rec,raw);
    rec.live=live && !!code.closest('[data-open="1"]');
    if(rec.job || rec.painted!==rec.source)pending.add(rec);
  }
  trimColors();schedule();
}
// Preserve completed code DOM and static ranges through ordinary message
// rerenders. During a stream append only the changed raw suffix. The fresh
// Markdown template still supplies all surrounding markup and controls.
export function reuseHighlightedCodes(oldRoot,newRoot,allowGrow=false){
  if(!records.size||!oldRoot||!newRoot)return;
  const old=oldRoot.querySelectorAll(CODE_SELECTOR), fresh=newRoot.querySelectorAll(CODE_SELECTOR);
  for(let i=0;i<fresh.length;i++){
    const code=old[i], rec=records.get(code), next=fresh[i];
    if(!rec || rec.lang!==next.dataset.highlightLang)continue;
    const raw=next.textContent;
    if(raw===rec.source || (allowGrow && raw.startsWith(rec.source))){
      updateSource(rec,raw);next.replaceWith(code);
    }
  }
}
export function renderHighlightedStream(root,plainHtml){
  const template=root.ownerDocument.createElement('template');template.innerHTML=plainHtml;
  reuseHighlightedCodes(root,template.content,true);
  root.replaceChildren(template.content);paintHighlights(root,true);
}
export function forgetHighlightedStream(root){clearHighlights(root);}
