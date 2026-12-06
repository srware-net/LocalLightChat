export function initMermaid(){
// ---------- Minimal Mermaid (flowchart) -> inline SVG renderer (client-side, no deps) ----------
/*
  Goal: "good enough" flowchart subset that LLMs often output.
  Supported:
  - graph/flowchart TB/TD/LR/RL
  - edges: -->, -.->, ==>
  - optional edge labels: -->|label|
  - nodes: A[txt], B{txt}, C(txt), plus optional :::class suffix (ignored)
  - ignores directives: classDef/class/style/linkStyle/subgraph/end/click + init blocks
  Render: inline SVG (no external libs). Layout is a simple layered layout (DAG-ish) with back-edge routing.
*/

const __mmdTextMeasurer = (() => {
  const c = document.createElement('canvas');
  const ctx = c.getContext('2d');
  // Keep this in sync with CSS (svg.mmd .mmd-label)
  ctx.font = '600 14px system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif';
  const ctxSmall = c.getContext('2d'); // same canvas, different font set on demand
  return {
    measure: (s, font) => {
      try{
        if(font) ctx.font = font;
        const w = ctx.measureText(String(s||'')).width || 0;
        return w;
      }catch(_){
        return (String(s||'').length || 0) * 7;
      }
    }
  };
})();

function mermaidToSvg(src){
  const raw = String(src||'');
  // detect diagram type (minimal subset)
  const first = raw.replace(/\r\n/g,'\n')
    .split('\n')
    .map(l=>l.trim())
    .find(l=>l && !l.startsWith('%%')) || '';

  if(/^pie\b/i.test(first)){
    const pie = parseMermaidPie(raw);
    if(!pie || !pie.items || pie.items.length===0) throw new Error('empty');
    return renderPieSvg(pie);
  }

  if(/^gantt\b/i.test(first)) return renderMermaidGantt(parseMermaidGantt(raw));
  if(/^gitGraph\b/i.test(first)) return renderMermaidGit(parseMermaidGit(raw));
  if(/^sequenceDiagram\b/i.test(first)) return renderMermaidSequence(parseMermaidSequence(raw));
  if(/^classDiagram\b/i.test(first)) return renderMermaidClass(parseMermaidClass(raw));
  if(/^stateDiagram(?:-v2)?\b/i.test(first)) return renderFlowchartSvg(layoutFlowchart(parseMermaidState(raw)));

  const parsed = parseMermaidFlowchart(raw);
  if(!parsed || !parsed.nodes || parsed.nodes.size===0) throw new Error('empty');
  const laid = layoutFlowchart(parsed);
  return renderFlowchartSvg(laid);
}

// -------- Sequence and class diagrams (local, dependency-free subsets) --------
const mmdFont = '600 14px system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif';
const mmdSmallFont = '400 13px system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif';
const mmdWidth = (s, font=mmdFont) => __mmdTextMeasurer.measure(s, font);
const mmdLines = s => String(s ?? '').replace(/<br\s*\/?\s*>/gi, '\n').split('\n');
const mmdClean = s => String(s ?? '').trim().replace(/^"(.*)"$/, '$1');
let mmdDiagramSerial = 0;
function mmdDiagramLines(raw){
  return String(raw).replace(/\r\n?/g, '\n').split('\n').map(s=>s.trim()).filter(s=>s && !s.startsWith('%%'));
}
function mmdText(s,x,y,anchor='middle',small=false){
  return `<text x="${x}" y="${y}" text-anchor="${anchor}" dominant-baseline="central" fill="currentColor" font-family="system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif" font-size="${small?13:14}" font-weight="${small?400:600}">${escSvg(s)}</text>`;
}
function mmdMultiline(s,x,y,anchor='middle',small=false){
  const lines=mmdLines(s);
  return lines.map((l,i)=>mmdText(l,x,y+(i-(lines.length-1)/2)*18,anchor,small)).join('');
}
function mmdRect(x,y,w,h,rx=2){
  return `<rect class="mmd-node" x="${x}" y="${y}" width="${w}" height="${h}" rx="${rx}" fill="none" stroke="currentColor" stroke-width="1.5"/>`;
}
function mmdPath(d,dashed=false,markers=''){
  return `<path class="mmd-edge${dashed?' mmd-edge-dashed':''}" d="${d}" fill="none" stroke="currentColor" stroke-width="1.5"${dashed?' stroke-dasharray="5 5"':''}${markers}/>`;
}
function mmdDiagramSvg(kind,w,h,body,defs=''){
  w=Math.ceil(w); h=Math.ceil(h);
  return `<svg class="mmd mmd-${kind}" xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}" data-vbw="${w}" data-vbh="${h}" viewBox="0 0 ${w} ${h}" preserveAspectRatio="xMidYMid meet" role="img" aria-label="${kind==='sequence'?'Sequence diagram':'Class diagram'}"><defs>${defs}</defs>${body}</svg>`;
}
function mmdMarker(id,shape,fill='none'){
  return `<marker id="${id}" viewBox="0 0 16 12" refX="15" refY="6" markerWidth="10" markerHeight="8" orient="auto-start-reverse"><path d="${shape}" fill="${fill}" stroke="currentColor" stroke-width="1.2" stroke-linejoin="round"/></marker>`;
}
function parseMermaidSequence(raw){
  const lines=mmdDiagramLines(raw);
  if(!/^sequenceDiagram$/i.test(lines.shift()||'')) throw new Error('unsupported sequence header');
  const people=new Map(), events=[];
  let numbered=false, count=0;
  const person=id=>{
    id=mmdClean(id);
    if(!id) throw new Error('empty participant');
    if(!people.has(id)) people.set(id,{id,label:id,actor:false});
    return people.get(id);
  };
  for(const line of lines){
    let m=line.match(/^(participant|actor)\s+([^\s]+)(?:\s+as\s+(.+))?$/i);
    if(m){const p=person(m[2]); p.actor=m[1].toLowerCase()==='actor'; if(m[3])p.label=mmdClean(m[3]); continue;}
    if(/^autonumber$/i.test(line)){numbered=true;continue;}
    m=line.match(/^Note\s+(left of|right of|over)\s+([^:]+):\s*(.*)$/i);
    if(m){
      const ids=m[2].split(',').map(s=>person(s).id);
      if(ids.length>2) throw new Error('unsupported note');
      events.push({type:'note',ids,where:m[1].toLowerCase(),label:m[3]});continue;
    }
    m=line.match(/^(.+?)\s*(-->>|->>|-->|->|--x|-x|--\)|-\))\s*([^:]+):\s*(.*)$/);
    if(m){
      const from=person(m[1]).id, to=mmdClean(m[3]);
      // Activation and advanced control-flow syntax require their own layout.
      if(/^[+-]/.test(to)) throw new Error('unsupported activation');
      events.push({type:'message',from,to:person(to).id,op:m[2],label:(numbered?`${++count}. `:'')+m[4]});continue;
    }
    throw new Error('unsupported sequence statement');
  }
  if(!people.size) throw new Error('empty sequence');
  return {people:[...people.values()],events};
}
function renderMermaidSequence(g){
  const id='mmdSeq'+(++mmdDiagramSerial)+'_'+Math.random().toString(36).slice(2,8);
  const maxText=s=>Math.max(0,...mmdLines(s).map(l=>mmdWidth(l,mmdSmallFont)));
  const people=g.people, index=new Map(people.map((p,i)=>[p.id,i]));
  const widths=people.map(p=>Math.max(106,...mmdLines(p.label).map(l=>mmdWidth(l)+24)));
  const gaps=widths.slice(1).map((w,i)=>Math.max(150,(widths[i]+w)/2+48));
  let left=32+widths[0]/2, right=32+widths.at(-1)/2;
  for(const e of g.events){
    if(e.type==='message'){
      const a=index.get(e.from), b=index.get(e.to), span=Math.abs(a-b), need=maxText(e.label)+40;
      if(span){for(let i=Math.min(a,b);i<Math.max(a,b);i++) gaps[i]=Math.max(gaps[i],need/span);}
      else if(a<gaps.length) gaps[a]=Math.max(gaps[a],need+60); else right=Math.max(right,need+60);
    }else{
      const a=index.get(e.ids[0]), b=index.get(e.ids.at(-1)), need=maxText(e.label)+30;
      if(e.where==='left of') {if(a===0)left=Math.max(left,need+30);else gaps[a-1]=Math.max(gaps[a-1],need+30);}
      else if(e.where==='right of') {if(a===gaps.length)right=Math.max(right,need+30);else gaps[a]=Math.max(gaps[a],need+30);}
      else if(a===b){if(a===0)left=Math.max(left,need/2+20);else gaps[a-1]=Math.max(gaps[a-1],need/2+30);if(a===gaps.length)right=Math.max(right,need/2+20);else gaps[a]=Math.max(gaps[a],need/2+30);}
      else {for(let i=Math.min(a,b);i<Math.max(a,b);i++)gaps[i]=Math.max(gaps[i],need/Math.abs(a-b));}
    }
  }
  const xs=[left]; for(const gap of gaps)xs.push(xs.at(-1)+gap);
  const w=xs.at(-1)+right, top=24;
  const headerH=Math.max(76,...people.map(p=>(p.actor?48:20)+mmdLines(p.label).length*18));
  const start=top+headerH;
  let y=start+24, events='';
  for(const e of g.events){
    const n=mmdLines(e.label).length, textH=n*18;
    if(e.type==='note'){
      const a=xs[index.get(e.ids[0])], b=xs[index.get(e.ids.at(-1))];
      const nw=Math.max(76,maxText(e.label)+20, e.where==='over'?Math.abs(a-b)+30:0);
      const nx=e.where==='left of'?a-nw-14:e.where==='right of'?a+14:(a+b)/2-nw/2;
      const nh=textH+16;
      events+=mmdRect(nx,y,nw,nh,4)+mmdMultiline(e.label,nx+nw/2,y+nh/2,'middle',true); y+=nh+20; continue;
    }
    const a=xs[index.get(e.from)], b=xs[index.get(e.to)], dashed=e.op.startsWith('--');
    const marker=e.op.endsWith('>>')?'arrow':e.op.endsWith('x')?'cross':e.op.endsWith(')')?'open':null;
    const end=marker?` marker-end="url(#${id}${marker})"`:'';
    const lineY=y+textH+7;
    if(a===b){
      const loop=44;
      events+=mmdMultiline(e.label,a+12,y+textH/2,'start',true)+mmdPath(`M ${a} ${lineY} h ${loop} v 22 H ${a}`,dashed,end);
      y=lineY+42;
    }else{
      events+=mmdMultiline(e.label,(a+b)/2,y+textH/2,'middle',true)+mmdPath(`M ${a} ${lineY} H ${b}`,dashed,end);
      y=lineY+24;
    }
  }
  const bottom=y+12, h=bottom+headerH+top;
  function header(p,i,at){
    const x=xs[i], pw=widths[i];
    if(!p.actor)return mmdRect(x-pw/2,at+12,pw,headerH-24,4)+mmdMultiline(p.label,x,at+headerH/2);
    return `<circle cx="${x}" cy="${at+10}" r="7" fill="none" stroke="currentColor" stroke-width="1.5"/>`+mmdPath(`M ${x} ${at+17} v 17 m -13 -10 h 26 M ${x} ${at+34} l -11 11 M ${x} ${at+34} l 11 11`)+mmdMultiline(p.label,x,at+48+mmdLines(p.label).length*9);
  }
  const lifelines=people.map((p,i)=>`<path d="M ${xs[i]} ${start} V ${bottom}" stroke="currentColor" stroke-opacity=".45" stroke-dasharray="5 5" fill="none"/>`).join('');
  const heads=people.map((p,i)=>header(p,i,top)+header(p,i,bottom)).join('');
  return mmdDiagramSvg('sequence',w,h,lifelines+events+heads,
    mmdMarker(id+'arrow','M 1 1 L 15 6 L 1 11 Z','currentColor')+mmdMarker(id+'open','M 1 1 L 15 6 L 1 11')+mmdMarker(id+'cross','M 3 1 L 13 11 M 3 11 L 13 1'));
}

function parseMermaidClass(raw){
  const lines=mmdDiagramLines(raw);
  if(!/^classDiagram$/i.test(lines.shift()||''))throw new Error('unsupported class header');
  const classes=new Map(), edges=[];
  let current=null;
  const get=id=>{if(!classes.has(id))classes.set(id,{id,label:id,fields:[],methods:[],annotations:[]});return classes.get(id);};
  const member=(c,s)=>{s=s.trim();if(!s)return;if(/^<<.*>>$/.test(s))c.annotations.push(s);else (s.includes('(')?c.methods:c.fields).push(s);};
  for(const line of lines){
    if(current){
      if(line==='}') {current=null;continue;}
      if(line.endsWith('}')){member(current,line.slice(0,-1));current=null;continue;}
      member(current,line);continue;
    }
    let m=line.match(/^class\s+([\w\p{L}$.-]+)(?:\s*\[\s*"([^"]*)"\s*\])?\s*(?:\{(.*))?$/u);
    if(m){const c=get(m[1]);if(m[2]!=null)c.label=m[2];if(m[3]!=null){if(m[3].endsWith('}'))member(c,m[3].slice(0,-1));else{current=c;member(c,m[3]);}}continue;}
    // Relationship with optional multiplicities and label.
    m=line.match(/^([\w\p{L}$.-]+?)\s*(?:"([^"]+)"\s*)?(<\|--|--\|>|<\|\.\.|\.\.\|>|\*--|--\*|o--|--o|<--|-->|<\.\.|\.\.>|--|\.\.)\s*(?:"([^"]+)"\s*)?([\w\p{L}$.-]+)(?:\s*:\s*(.*))?$/u);
    if(m){get(m[1]);get(m[5]);edges.push({from:m[1],to:m[5],left:m[2]||'',op:m[3],right:m[4]||'',label:m[6]||''});continue;}
    m=line.match(/^([\w\p{L}$.-]+)\s*:\s*(.+)$/u);
    if(m){member(get(m[1]),m[2]);continue;}
    m=line.match(/^(<<.*?>>)\s+([\w\p{L}$.-]+)$/u);
    if(m){get(m[2]).annotations.push(m[1]);continue;}
    // Direction is a layout hint; this compact renderer uses a horizontal layout.
    if(/^direction\s+(?:LR|RL|TB|TD|BT)$/i.test(line))continue;
    throw new Error('unsupported class statement');
  }
  if(current||!classes.size)throw new Error('incomplete class diagram');
  return {classes:[...classes.values()],edges};
}
function renderMermaidClass(g){
  const id='mmdClass'+(++mmdDiagramSerial)+'_'+Math.random().toString(36).slice(2,8);
  const measure=s=>mmdWidth(s,mmdSmallFont);
  const classes=g.classes.map(c=>({...c,w:Math.max(146,mmdWidth(c.label)+28,...[...c.fields,...c.methods,...c.annotations].map(s=>measure(s)+28)),header:36+c.annotations.length*18}));
  const index=new Map(classes.map((c,i)=>[c.id,i]));
  const gaps=classes.slice(1).map(()=>120), used=new Set();
  for(const e of g.edges){
    const a=index.get(e.from), b=index.get(e.to), key=[a,b].sort((a,b)=>a-b).join(':');
    e.direct=Math.abs(a-b)===1&&!used.has(key); used.add(key);
    if(e.direct)gaps[Math.min(a,b)]=Math.max(gaps[Math.min(a,b)],measure(e.label)+measure(e.left)+measure(e.right)+72);
  }
  const routed=g.edges.filter(e=>!e.direct), top=30+routed.length*46;
  let x=36;
  for(let i=0;i<classes.length;i++){
    const c=classes[i]; c.x=x;c.y=top;c.h=c.header+Math.max(24,c.fields.length*20+12)+Math.max(24,c.methods.length*20+12);x+=c.w+(gaps[i]||0);
  }
  const rightExtra=Math.max(36,...g.edges.filter(e=>!e.direct).map(e=>measure(e.label)/2+40));
  const w=x+rightExtra,h=top+Math.max(...classes.map(c=>c.h))+36;
  const defs=mmdMarker(id+'arrow','M 2 1 L 15 6 L 2 11')+
    mmdMarker(id+'triangle','M 2 1 L 15 6 L 2 11 Z','var(--bg-tertiary, white)')+
    mmdMarker(id+'diamond','M 1 6 L 8 1 L 15 6 L 8 11 Z','var(--bg-tertiary, white)')+
    mmdMarker(id+'filled','M 1 6 L 8 1 L 15 6 L 8 11 Z','currentColor');
  const markers=op=>{
    const start=op.startsWith('<|')?'triangle':op.startsWith('<')?'arrow':op.startsWith('*')?'filled':op.startsWith('o')?'diamond':'';
    const end=op.endsWith('|>')?'triangle':op.endsWith('>')?'arrow':op.endsWith('*')?'filled':op.endsWith('o')?'diamond':'';
    return (start?` marker-start="url(#${id}${start})"`:'')+(end?` marker-end="url(#${id}${end})"`:'');
  };
  let route=0;
  const edges=g.edges.map(e=>{
    const a=classes[index.get(e.from)], b=classes[index.get(e.to)];
    let d, labels='';
    if(e.direct){
      const forward=a.x<b.x, sx=forward?a.x+a.w:a.x, ex=forward?b.x:b.x+b.w, y=top+Math.min(a.h,b.h)/2, sign=forward?1:-1;
      d=`M ${sx} ${y} H ${ex}`;
      if(e.label)labels+=mmdText(e.label,(sx+ex)/2,y-18,'middle',true);
      if(e.left)labels+=mmdText(e.left,sx+sign*16,y+14,forward?'start':'end',true);
      if(e.right)labels+=mmdText(e.right,ex-sign*16,y+14,forward?'end':'start',true);
    }else{
      const sx=a.x+a.w*.38, ex=b.x+b.w*.62, y=top-24-(route++)*46;
      d=`M ${sx} ${top} V ${y} H ${ex} V ${top}`;
      if(e.label)labels+=mmdText(e.label,(sx+ex)/2,y-12,'middle',true);
      if(e.left)labels+=mmdText(e.left,sx-8,top-12,'end',true);
      if(e.right)labels+=mmdText(e.right,ex+8,top-12,'start',true);
    }
    return mmdPath(d,e.op.includes('..'),markers(e.op))+labels;
  }).join('');
  const boxes=classes.map(c=>{
    const {x,y,w,h,header}=c, div=y+header, div2=div+Math.max(24,c.fields.length*20+12);
    return mmdRect(x,y,w,h)+mmdPath(`M ${x} ${div} h ${w} M ${x} ${div2} h ${w}`)+
      c.annotations.map((s,i)=>mmdText(s,x+w/2,y+13+i*18,'middle',true)).join('')+
      mmdText(c.label,x+w/2,y+header-18)+
      c.fields.map((s,i)=>mmdText(s,x+12,div+16+i*20,'start',true)).join('')+
      c.methods.map((s,i)=>mmdText(s,x+12,div2+16+i*20,'start',true)).join('');
  }).join('');
  return mmdDiagramSvg('class',w,h,edges+boxes,defs);
}

// -------- Git history diagrams (local, dependency-free subset) --------
function parseMermaidGit(raw){
  const lines=mmdDiagramLines(raw);
  const header=(lines.shift()||'').match(/^gitGraph(?:\s+(LR|TB|BT)\s*:)?\s*$/i);
  if(!header) throw new Error('unsupported gitGraph header');
  const direction=(header[1]||'LR').toUpperCase();
  const branches=new Map([['main',{name:'main',order:0,head:null}]]), commits=[], ids=new Map();
  let current=branches.get('main');
  const valuePattern='(?:"(?:[^"\\\\]|\\\\.)*"|[^\\s]+)';
  const decode=s=>s[0]==='"'?s.slice(1,-1).replace(/\\(["\\])/g,'$1'):s;
  function nameAndRest(s){
    const m=s.match(new RegExp('^('+valuePattern+')(?:\\s+(.*))?$'));
    if(!m) throw new Error('missing branch');
    return [decode(m[1]),m[2]||''];
  }
  function attrs(s,allowed){
    const out=Object.create(null);
    while(s.trim()){
      const m=s.trim().match(new RegExp('^(\\w+)\\s*:\\s*('+valuePattern+')(?:\\s+|$)'));
      if(!m||!allowed.includes(m[1])||Object.hasOwn(out,m[1])) throw new Error('unsupported gitGraph attribute');
      out[m[1]]=decode(m[2]); s=s.trim().slice(m[0].length);
    }
    return out;
  }
  function add(a,other=null,picked=null){
    const type=a.type||'NORMAL';
    if(!['NORMAL','REVERSE','HIGHLIGHT'].includes(type)) throw new Error('unsupported commit type');
    let id=a.id;
    if(id===undefined){id=`c${commits.length+1}`;while(ids.has(id))id+='-';}
    if(!id||ids.has(id)) throw new Error('duplicate or empty commit id');
    const c={id,tag:a.tag||'',type,branch:current.name,parents:[...new Set([current.head,other].filter(Boolean))],merge:!!other,picked,index:commits.length};
    commits.push(c);ids.set(id,c);current.head=c;
  }
  for(const line of lines.flatMap(splitStatements).map(s=>s.trim()).filter(Boolean)){
    const m=line.match(/^(commit|branch|checkout|switch|merge|cherry-pick)(?:\s+(.*))?$/i);
    if(!m) throw new Error('unsupported gitGraph statement');
    const cmd=m[1].toLowerCase(), rest=m[2]||'';
    if(cmd==='commit'){add(attrs(rest,['id','tag','type']));continue;}
    if(cmd==='cherry-pick'){
      const a=attrs(rest,['id','tag','parent']), source=ids.get(a.id);
      if(!source||source.branch===current.name||!current.head)throw new Error('invalid cherry-pick');
      if(source.merge ? !source.parents.some(p=>p.id===a.parent) : a.parent!==undefined)throw new Error('invalid cherry-pick parent');
      add({tag:a.tag||`cherry-pick: ${source.id}`},null,source);continue;
    }
    const [name,tail]=nameAndRest(rest);
    if(cmd==='branch'){
      const a=attrs(tail,['order']);
      if(!name||branches.has(name)||!current.head|| (a.order!==undefined&&!/^\d+$/.test(a.order)))throw new Error('invalid branch');
      const branch={name,order:a.order===undefined?null:Number(a.order),head:current.head};
      branches.set(name,branch);current=branch;continue;
    }
    const target=branches.get(name);
    if(!target)throw new Error('unknown branch');
    if(cmd==='checkout'||cmd==='switch'){
      if(tail)throw new Error('unsupported checkout attribute');current=target;continue;
    }
    if(target===current||!target.head||!current.head||target.head===current.head)throw new Error('invalid merge');
    add(attrs(tail,['id','tag','type']),target.head);
  }
  if(!commits.length)throw new Error('empty gitGraph');
  const lanes=[...branches.values()].sort((a,b)=>a.name==='main'?-1:b.name==='main'?1:a.order===null?(b.order===null?0:-1):b.order===null?1:a.order-b.order);
  return {direction,lanes,commits};
}
function renderMermaidGit(g){
  const palette=['#60a5fa','#e8a34b','#34b99b','#c084fc','#f27894','#a3b95b','#38bdf8','#d8a85f'];
  const lanes=new Map(g.lanes.map((b,i)=>[b.name,i]));
  const color=b=>palette[lanes.get(b)%palette.length];
  const vertical=g.direction!=='LR', reverse=g.direction==='BT';
  const width=s=>mmdWidth(s,mmdSmallFont);
  const labelWidth=c=>Math.max(28,width(c.id),width(c.tag)+14);
  const laneWidths=g.lanes.map(b=>Math.max(106,mmdWidth(b.name)+24,...g.commits.filter(c=>c.branch===b.name).map(c=>labelWidth(c)+48)));
  const points=new Map();
  let w,h,body='',edges='',guides='';
  if(!vertical){
    const start=Math.max(86,...g.lanes.map(b=>mmdWidth(b.name)+38));
    let x=start+labelWidth(g.commits[0])/2+20;
    g.commits.forEach((c,i)=>{
      if(i)x+=Math.max(70,(labelWidth(g.commits[i-1])+labelWidth(c))/2+24);
      points.set(c,{x,y:42+lanes.get(c.branch)*104});
    });
    w=x+labelWidth(g.commits.at(-1))/2+26;h=42+(g.lanes.length-1)*104+68;
    g.lanes.forEach((b,i)=>{const y=42+i*104;guides+=`<path d="M ${start} ${y} H ${w-20}" stroke="${color(b.name)}" stroke-opacity=".22" stroke-dasharray="3 6" fill="none"/>`+mmdText(b.name,start-14,y,'end');});
  }else{
    let x=24;const xs=laneWidths.map(lw=>{const center=x+18;x+=lw;return center;});
    w=x+24;h=80+(g.commits.length-1)*88+58;
    g.commits.forEach((c,i)=>points.set(c,{x:xs[lanes.get(c.branch)],y:80+(reverse?g.commits.length-1-i:i)*88}));
    g.lanes.forEach((b,i)=>{const xx=xs[i];guides+=`<path d="M ${xx} 62 V ${h-22}" stroke="${color(b.name)}" stroke-opacity=".22" stroke-dasharray="3 6" fill="none"/>`+mmdText(b.name,xx,24,'start');});
  }
  for(const c of g.commits){
    const {x,y}=points.get(c), col=color(c.branch);
    for(const [i,p] of c.parents.entries()){
      const a=points.get(p), edgeColor=i===0?col:color(p.branch);
      // Bend at the destination's end of the timeline rather than through intermediate commits.
      let d;
      if(!vertical){const fork=i===0&&p.branch!==c.branch;d=a.y===y?`M ${a.x} ${a.y} H ${x}`:fork?`M ${a.x} ${a.y} C ${a.x+26} ${a.y} ${a.x+26} ${y} ${a.x+44} ${y} H ${x}`:`M ${a.x} ${a.y} H ${x-44} C ${x-18} ${a.y} ${x-26} ${y} ${x} ${y}`;}
      else{const sign=Math.sign(y-a.y),fork=i===0&&p.branch!==c.branch;d=a.x===x?`M ${a.x} ${a.y} V ${y}`:fork?`M ${a.x} ${a.y} C ${a.x} ${a.y+sign*24} ${x} ${a.y+sign*24} ${x} ${a.y+sign*44} V ${y}`:`M ${a.x} ${a.y} V ${y-sign*44} C ${a.x} ${y-sign*18} ${x} ${y-sign*26} ${x} ${y}`;}
      edges+=`<path d="${d}" fill="none" stroke="${edgeColor}" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>`;
    }
    const circle=(r,fill,sw=2)=>`<circle cx="${x}" cy="${y}" r="${r}" fill="${fill}" stroke="${col}" stroke-width="${sw}"/>`;
    let mark=c.type==='HIGHLIGHT'?`<rect x="${x-10}" y="${y-10}" width="20" height="20" rx="2" fill="${col}"/>`:circle(8,col);
    if(c.merge)mark=circle(12,'none')+mark;
    if(c.type==='REVERSE')mark=circle(10,col)+`<path d="M ${x-4} ${y-4} l 8 8 m -8 0 l 8 -8" stroke="#17202c" stroke-width="2"/>`;
    if(c.picked)mark=circle(11,'none')+circle(5,col);
    const lx=vertical?x+14:x,ly=vertical?y+18:y+23;
    body+=`<g><title>${escSvg(c.branch+': '+c.id+(c.picked?' (cherry-pick '+c.picked.id+')':'')+(c.tag?' — '+c.tag:''))}</title>${mark}${mmdText(c.id,lx,ly,vertical?'start':'middle',true)}`;
    if(c.tag){const tw=width(c.tag)+14, tx=vertical?lx:x-tw/2;body+=`<rect x="${tx}" y="${ly+10}" width="${tw}" height="20" rx="4" stroke="${col}" fill="none"/>`+mmdText(c.tag,tx+tw/2,ly+20,'middle',true);}
    body+='</g>';
  }
  return `<svg class="mmd mmd-git" xmlns="http://www.w3.org/2000/svg" width="${Math.ceil(w)}" height="${Math.ceil(h)}" data-vbw="${Math.ceil(w)}" data-vbh="${Math.ceil(h)}" viewBox="0 0 ${Math.ceil(w)} ${Math.ceil(h)}" preserveAspectRatio="xMidYMid meet" role="img" aria-label="Git branch diagram">${guides}${edges}${body}</svg>`;
}

// -------- Gantt charts (local, dependency-free subset) --------
const mmdGanttDay = 86400000;
const mmdGanttLimit = 36600 * mmdGanttDay;
const mmdGanttToday = () => {
  const d=new Date();
  return Date.UTC(d.getFullYear(),d.getMonth(),d.getDate());
};
function mmdGanttDateParser(format,today){
  const tokens=[], parts=[];
  const re=/YYYY|YY|MM|DD|HH|mm|ss|M|D|H|m|s/g;
  const literal=s=>s.replace(/[.*+?^${}()|[\]\\]/g,'\\$&');
  let end=0,m;
  while((m=re.exec(format))){
    const gap=format.slice(end,m.index);
    if(/[a-zA-Z]/.test(gap))throw new Error('unsupported gantt dateFormat');
    parts.push(literal(gap)); tokens.push(m[0]);
    parts.push(m[0]==='YYYY'?'(\\d{4})':m[0].length===2?'(\\d{2})':'(\\d{1,2})');
    end=re.lastIndex;
  }
  const tail=format.slice(end);
  if(!tokens.length||new Set(tokens.map(t=>t[0])).size!==tokens.length||/[a-zA-Z]/.test(tail))throw new Error('unsupported gantt dateFormat');
  const regex=new RegExp('^'+parts.join('')+literal(tail)+'$');
  const base=new Date(today), hasDate=tokens.some(t=>/^[YMD]/.test(t));
  return s=>{
    const match=regex.exec(s); if(!match)return null;
    const fields={Y:base.getUTCFullYear(),M:hasDate?1:base.getUTCMonth()+1,D:hasDate?1:base.getUTCDate(),H:0,m:0,s:0};
    tokens.forEach((t,i)=>{const v=Number(match[i+1]);fields[t[0]]=t==='YY'?(v>=69?1900+v:2000+v):v;});
    const {Y,M,D,H,m,s:sec}=fields;
    const date=new Date(0);date.setUTCFullYear(Y,M-1,D);date.setUTCHours(H,m,sec,0);
    if(date.getUTCFullYear()!==Y||date.getUTCMonth()!==M-1||date.getUTCDate()!==D||date.getUTCHours()!==H||date.getUTCMinutes()!==m||date.getUTCSeconds()!==sec)throw new Error('invalid gantt date');
    return date.getTime();
  };
}
function mmdGanttAxis(t,format){
  const d=new Date(t), pad=n=>String(n).padStart(2,'0');
  const months=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
  const weekdays=['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
  const vals={Y:String(d.getUTCFullYear()),y:pad(d.getUTCFullYear()%100),m:pad(d.getUTCMonth()+1),d:pad(d.getUTCDate()),e:String(d.getUTCDate()),H:pad(d.getUTCHours()),I:pad(d.getUTCHours()%12||12),p:d.getUTCHours()<12?'AM':'PM',M:pad(d.getUTCMinutes()),S:pad(d.getUTCSeconds()),L:String(d.getUTCMilliseconds()).padStart(3,'0'),b:months[d.getUTCMonth()],a:weekdays[d.getUTCDay()],'%':'%'};
  return format.replace(/%([a-zA-Z%])/g,(_,k)=>{if(!(k in vals))throw new Error('unsupported gantt axisFormat');return vals[k];});
}
function parseMermaidGantt(raw){
  const lines=String(raw).replace(/\r\n?/g,'\n').split('\n').map(l=>l.split('%%')[0].trim()).filter(Boolean);
  if(!/^gantt$/i.test(lines.shift()||''))throw new Error('unsupported gantt header');
  const today=mmdGanttToday(), tasks=[], ids=new Map(), sections=[], excludeTokens=[];
  let title='', dateFormat='YYYY-MM-DD', axisFormat='', todayMarker=true, weekend=6, section=null, topAxis=false;
  const makeSection=label=>{const s={label,tasks:[]};sections.push(s);return s;};
  for(const line of lines){
    let m=line.match(/^(title|dateFormat|axisFormat|section|excludes|weekend|todayMarker|topAxis)\s+(.+)$/i);
    if(m){
      const val=m[2].trim();
      switch(m[1].toLowerCase()){
        case 'title':title=val;break;
        case 'dateformat':dateFormat=val;break;
        case 'axisformat':axisFormat=val;break;
        case 'section':section=makeSection(val);break;
        case 'excludes':excludeTokens.push(...val.split(/[\s,]+/).filter(Boolean));break;
        case 'weekend':if(!/^(friday|saturday)$/i.test(val))throw new Error('unsupported gantt weekend');weekend=/^friday$/i.test(val)?5:6;break;
        case 'todaymarker':if(!/^off$/i.test(val))throw new Error('unsupported gantt todayMarker style');todayMarker=false;break;
        case 'topaxis':if(!/^(true|false)$/i.test(val))throw new Error('invalid gantt topAxis');topAxis=/^true$/i.test(val);break;
      }
      continue;
    }
    if(/^topAxis$/i.test(line)){topAxis=true;continue;}
    if(/^(click|tickInterval|includes|weekday)\b/i.test(line))throw new Error('unsupported gantt directive');
    m=line.match(/^([^:]+):\s*(.+)$/);
    if(!m||tasks.length>=250)throw new Error('unsupported gantt task');
    const label=m[1].trim(), parts=m[2].split(',').map(s=>s.trim()), flags=new Set();
    while(/^(done|active|crit|milestone)$/i.test(parts[0]||''))flags.add(parts.shift().toLowerCase());
    if(parts.length<1||parts.length>3||parts.some(s=>!s))throw new Error('invalid gantt task');
    const id=parts.length===3?parts.shift():null;
    if(id&&(!/^[^\s,]+$/.test(id)||ids.has(id)))throw new Error('invalid gantt task id');
    const task={label,id,flags,startSpec:parts.length===2?parts.shift():null,endSpec:parts[0],prev:tasks.at(-1),state:0};
    if(id)ids.set(id,task);
    tasks.push(task);if(!section)section=makeSection('');section.tasks.push(task);
  }
  if(!tasks.length)throw new Error('empty gantt');
  const parseDate=mmdGanttDateParser(dateFormat,today), isoDate=mmdGanttDateParser('YYYY-MM-DD',today);
  const dayFloor=t=>Math.floor(t/mmdGanttDay)*mmdGanttDay;
  const days=['sunday','monday','tuesday','wednesday','thursday','friday','saturday'], excludedDays=new Set(), excludedDates=new Set();
  for(const token of excludeTokens){
    const k=token.toLowerCase();
    if(k==='weekends'){excludedDays.add(weekend);excludedDays.add((weekend+1)%7);}
    else if(days.includes(k))excludedDays.add(days.indexOf(k));
    else {const t=isoDate(token)??parseDate(token);if(t===null)throw new Error('unsupported gantt exclusion');excludedDates.add(dayFloor(t));}
  }
  if(excludedDays.size===7)throw new Error('all weekdays excluded');
  const excluded=t=>excludedDays.has(new Date(t).getUTCDay())||excludedDates.has(dayFloor(t));
  const skip=t=>{let n=0;while(excluded(t)){if(++n>36600)throw new Error('gantt exclusion limit');t=dayFloor(t)+mmdGanttDay;}return t;};
  const units={ms:1,s:1000,m:60000,h:3600000,d:mmdGanttDay,w:7*mmdGanttDay};
  let work=0;
  function durationEnd(start,amount,unit){
    let remaining;
    if(unit==='M'||unit==='y'){
      const months=amount*(unit==='y'?12:1);
      if(!Number.isInteger(months)||months>1200)throw new Error('unsupported gantt calendar duration');
      const d=new Date(start), day=d.getUTCDate();d.setUTCDate(1);d.setUTCMonth(d.getUTCMonth()+months);
      const last=new Date(d);last.setUTCMonth(last.getUTCMonth()+1,0);d.setUTCDate(Math.min(day,last.getUTCDate()));remaining=d.getTime()-start;
    }else remaining=amount*units[unit];
    if(!Number.isFinite(remaining)||remaining<0||remaining>mmdGanttLimit)throw new Error('gantt duration limit');
    if(!remaining||!excludeTokens.length)return start+remaining;
    let t=start;
    while(remaining>0){
      if(++work>500000||t-start>mmdGanttLimit)throw new Error('gantt exclusion limit');
      t=skip(t);const used=Math.min(remaining,dayFloor(t)+mmdGanttDay-t);t+=used;remaining-=used;
    }
    return t;
  }
  function references(spec,keyword,field,combine){
    const names=spec.slice(keyword.length).trim().split(/\s+/);
    if(!names[0])throw new Error('empty gantt dependency');
    return combine(...names.map(name=>{const dep=ids.get(name);if(!dep)throw new Error('unknown gantt dependency');resolve(dep);return dep[field];}));
  }
  function resolve(t){
    if(t.state===2)return;if(t.state===1)throw new Error('cyclic gantt dependency');t.state=1;
    if(t.startSpec===null){if(t.prev){resolve(t.prev);t.start=skip(t.prev.end);}else t.start=skip(today);}
    else if(/^after\s+/i.test(t.startSpec))t.start=skip(references(t.startSpec,'after','end',Math.max));
    else {t.start=parseDate(t.startSpec);if(t.start===null)throw new Error('invalid gantt start');}
    const dur=t.endSpec.match(/^(\d+(?:\.\d+)?)\s*(ms|[smhdwMy])$/);
    if(dur){if(Number(dur[1])>0)t.start=skip(t.start);t.end=durationEnd(t.start,Number(dur[1]),dur[2]);}
    else if(/^until\s+/i.test(t.endSpec))t.end=references(t.endSpec,'until','start',Math.min);
    else t.end=parseDate(t.endSpec);
    if(t.end===null||!Number.isFinite(t.start)||!Number.isFinite(t.end)||t.end<t.start||t.end-t.start>mmdGanttLimit)throw new Error('invalid gantt interval');
    t.state=2;
  }
  tasks.forEach(resolve);
  const min=Math.min(...tasks.map(t=>t.start)),max=Math.max(...tasks.map(t=>t.end));
  if(max-min>mmdGanttLimit)throw new Error('gantt timespan limit');
  return {title,axisFormat,today,todayMarker,topAxis,sections:sections.filter(s=>s.tasks.length),tasks,min,max,excluded,hasExclusions:excludeTokens.length>0};
}
function renderMermaidGantt(g){
  const day=mmdGanttDay;
  const span=g.max-g.min, effectiveSpan=span||day;
  // Use calendar-aligned ticks for longer schedules, fixed UTC ticks for shorter ones.
  const steps=[1,5,10,50,100,250,500,1000,5000,15000,30000,60000,300000,900000,1800000,3600000,7200000,21600000,43200000,day,2*day,7*day,14*day];
  const plotW=780, target=effectiveSpan/7;
  let floor,next;
  if(target<=14*day){
    const step=steps.find(s=>s>=target)||14*day;
    floor=t=>Math.floor(t/step)*step;next=t=>t+step;
  }else{
    const months=target<=31*day?1:target<=93*day?3:target<=186*day?6:target<=366*day?12:target<=5*366*day?60:120;
    floor=t=>{const d=new Date(t), index=d.getUTCFullYear()*12+d.getUTCMonth(), n=Math.floor(index/months)*months;d.setUTCDate(1);d.setUTCHours(0,0,0,0);d.setUTCFullYear(Math.floor(n/12),n%12,1);return d.getTime();};
    next=t=>{const d=new Date(t);d.setUTCMonth(d.getUTCMonth()+months);return d.getTime();};
  }
  const lo=floor(g.min), last=floor(g.max), hi=last===g.max&&last>lo?last:next(last);
  const axisFormat=g.axisFormat||(hi-lo<1000?'%H:%M:%S.%L':hi-lo<60000?'%H:%M:%S':hi-lo<day?'%H:%M':hi-lo<730*day?'%Y-%m-%d':'%Y-%m');
  const labelW=Math.max(150,...g.tasks.map(t=>mmdWidth(t.label,mmdSmallFont)+24),...g.sections.map(s=>mmdWidth(s.label)+24));
  const axisLabelW=Math.max(mmdWidth(mmdGanttAxis(lo,axisFormat),mmdSmallFont),mmdWidth(mmdGanttAxis(hi,axisFormat),mmdSmallFont));
  const x0=labelW+24, width=Math.ceil(Math.max(x0+plotW+Math.max(28,axisLabelW/2+12),mmdWidth(g.title)+48));
  const x=t=>x0+(t-lo)/(hi-lo)*plotW;
  const titleH=g.title?34:0, top=24+titleH+(g.topAxis?24:0), rowH=34, sectionH=29;
  let y=top, rows='', bars='', bands='', grid='', labels='';
  const colors={normal:'#60a5fa',done:'#34b99b',active:'#e8a34b',crit:'#ef707f'};
  const legend=new Set();
  for(const [i,s] of g.sections.entries()){
    const sy=y;
    if(s.label){rows+=mmdText(s.label,16,y+sectionH/2,'start');y+=sectionH;}
    for(const t of s.tasks){
      const cy=y+rowH/2, a=x(t.start), b=x(t.end), milestone=t.flags.has('milestone');
      const status=t.flags.has('crit')?'crit':t.flags.has('active')?'active':t.flags.has('done')?'done':'normal';
      legend.add(status);if(milestone)legend.add('milestone');
      const color=colors[status], fmt=ts=>mmdGanttAxis(ts,'%Y-%m-%d %H:%M:%S');
      const tooltip=`${t.label}: ${fmt(t.start)} – ${fmt(t.end)}${t.flags.size?' ('+[...t.flags].join(', ')+')':''}`;
      rows+=mmdText(t.label,24,cy,'start',true);
      grid+=`<path d="M ${x0} ${y+rowH} H ${x0+plotW}" stroke="currentColor" stroke-opacity=".08"/>`;
      const style=`fill="${color}" fill-opacity=".78" stroke="${color}" stroke-width="1.5"`;
      let mark;
      if(milestone){const mx=(a+b)/2;mark=`<path d="M ${mx} ${cy-8} l 8 8 -8 8 -8 -8 Z" ${style}/>`;}
      else mark=`<rect x="${a}" y="${cy-10}" width="${Math.max(2,b-a)}" height="20" rx="4" ${style}${t.flags.has('done')?' stroke-dasharray="3 2"':''}/>`;
      bars+=`<g class="mmd-gantt-task" data-start="${t.start}" data-end="${t.end}" data-status="${status}"${milestone?' data-milestone="true"':''}><title>${escSvg(tooltip)}</title>${mark}</g>`;
      y+=rowH;
    }
    bands+=`<rect x="8" y="${sy}" width="${width-16}" height="${y-sy}" rx="4" fill="currentColor" fill-opacity="${i%2?.045:.018}"/>`;
  }
  const bottom=y;
  // Do not generate thousands of subpixel exclusion stripes for multi-year plans.
  if(g.hasExclusions&&(hi-lo)/day<=plotW){
    for(let d=Math.floor(lo/day)*day;d<hi;d+=day)if(g.excluded(d)){
      const a=x(Math.max(lo,d)),b=x(Math.min(hi,d+day));
      bands+=`<rect class="mmd-gantt-excluded" x="${a}" y="${top}" width="${b-a}" height="${bottom-top}" fill="currentColor" fill-opacity=".09"/>`;
    }
  }
  let lastLabel=-Infinity;
  for(let t=lo;t<=hi;t=next(t)){
    const xx=x(t),label=mmdGanttAxis(t,axisFormat),half=mmdWidth(label,mmdSmallFont)/2;
    grid+=`<path d="M ${xx} ${top} V ${bottom}" stroke="currentColor" stroke-opacity=".15"/>`;
    if(xx-half>=lastLabel+10){labels+=mmdText(label,xx,bottom+17,'middle',true);if(g.topAxis)labels+=mmdText(label,xx,top-12,'middle',true);lastLabel=xx+half;}
  }
  let marker='';
  if(g.todayMarker&&g.today>=lo&&g.today<=hi)marker=`<path class="mmd-gantt-today" d="M ${x(g.today)} ${top} V ${bottom}" stroke="#ef707f" stroke-width="1.5" stroke-dasharray="5 4"><title>Today</title></path>`;
  let lx=20,legendSvg='';
  const names={normal:'Planned',done:'Done',active:'Active',crit:'Critical',milestone:'Milestone'};
  for(const status of legend){
    const cy=bottom+48;
    legendSvg+=status==='milestone'?`<path d="M ${lx+7} ${cy-6} l 6 6 -6 6 -6 -6 Z" fill="currentColor"/>`:`<rect x="${lx}" y="${cy-6}" width="14" height="12" rx="2" fill="${colors[status]}"/>`;
    legendSvg+=mmdText(names[status],lx+20,cy,'start',true);lx+=mmdWidth(names[status],mmdSmallFont)+42;
  }
  const h=bottom+68, head=g.title?mmdText(g.title,width/2,24):'';
  return `<svg class="mmd mmd-gantt" xmlns="http://www.w3.org/2000/svg" width="${width}" height="${h}" data-vbw="${width}" data-vbh="${h}" viewBox="0 0 ${width} ${h}" preserveAspectRatio="xMidYMid meet" role="img" aria-label="Gantt chart">${bands}${grid}${head}${rows}${bars}${marker}${labels}${legendSvg}</svg>`;
}

function escSvg(s){
  return String(s ?? '')
    .replace(/&/g,'&amp;')
    .replace(/</g,'&lt;')
    .replace(/>/g,'&gt;')
    .replace(/"/g,'&quot;')
    .replace(/'/g,'&#39;');
}

function splitStatements(line){
  const out = [];
  let cur = '';
  let q = null;
  for(let i=0;i<line.length;i++){
    const ch = line[i];
    if(q){
      cur += ch;
      if(ch === q && line[i-1] !== '\\') q = null;
      continue;
    }
    if(ch === '"' || ch === "'"){ q = ch; cur += ch; continue; }
    if(ch === ';'){
      if(cur.trim()) out.push(cur.trim());
      cur = '';
      continue;
    }
    cur += ch;
  }
  if(cur.trim()) out.push(cur.trim());
  return out;
}


// -------- Mermaid (minimal subset) PIE -> inline SVG (client-side, no deps) --------
function parseMermaidPie(src){
  const raw = String(src||'').replace(/\r\n/g,'\n');
  const lines = raw.split('\n');
  let headerIdx = -1;
  for(let i=0;i<lines.length;i++){
    const t = lines[i].trim();
    if(!t || t.startsWith('%%')) continue;
    headerIdx = i; break;
  }
  if(headerIdx < 0) return null;
  const head = lines[headerIdx].trim();
  if(!/^pie\b/i.test(head)) return null;

  let title = '';
  let showData = false;
  const toks = head.split(/\s+/).filter(Boolean);
  for(let i=1;i<toks.length;i++){
    const tk = toks[i].toLowerCase();
    if(tk === 'showdata') showData = true;
    if(tk === 'title'){
      title = toks.slice(i+1).join(' ');
      break;
    }
  }

  const items = [];
  for(let i=headerIdx+1;i<lines.length;i++){
    let t = lines[i].trim();
    if(!t || t.startsWith('%%')) continue;
    if(/^(?:classDef|class|style|linkStyle|subgraph|end|click)\b/i.test(t)) continue;
    if(t.endsWith(';')) t = t.slice(0,-1).trim();

    // "Label" : 45   OR  Label : 45
    let m = t.match(/^"([^"]+)"\s*:\s*([-+]?\d+(?:\.\d+)?)\s*$/);
    if(!m) m = t.match(/^([^":]+?)\s*:\s*([-+]?\d+(?:\.\d+)?)\s*$/);
    if(!m) continue;

    const label = String(m[1]).trim();
    const val = Number(m[2]);
    if(!Number.isFinite(val)) continue;
    items.push({ label, value: val });
  }

  return { type:'pie', title, showData, items };
}

function renderPieSvg(pie){
  const items = (pie?.items || []).filter(it => Number.isFinite(it.value) && it.value > 0);
  if(items.length === 0) throw new Error('empty');

  const sum = items.reduce((a,b)=>a + b.value, 0);
  const title = String(pie?.title || '').trim();

  // Dark-ish palette (works on dark background)
  const palette = [
    '#14090c', '#4a1233', '#2f4650', '#4b331e', '#203244', '#4a245c',
    '#1b4f72', '#7d6608', '#6e2c00', '#196f3d'
  ];

  const titleFont = '700 34px system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif';
  const legendFont = '600 18px system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif';
  const pctFont    = '700 20px system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif';

  const pad = 26;
  const r = 200;
  const box = 16;
  const gap = 10;
  const rowH = 26;
  const titleH = title ? 54 : 18;

  const normLabel = (s)=> String(s||'')
    .replace(/<br\s*\/?\s*>/gi,' ')
    .replace(/\s+/g,' ')
    .trim();

  let maxLegendW = 0;
  for(const it of items){
    const w = __mmdTextMeasurer.measure(normLabel(it.label), legendFont);
    maxLegendW = Math.max(maxLegendW, w);
  }

  const legendW = (maxLegendW > 0 ? (box + gap + maxLegendW) : 0);
  const legendSpace = legendW ? (40 + legendW) : 0;

  const vbW = Math.ceil(pad*2 + r*2 + legendSpace);
  const vbH = Math.ceil(pad*2 + titleH + r*2);

  const cx = pad + r;
  const cy = pad + titleH + r;
  const legendX = cx + r + 40;
  const legendY0 = cy - ((items.length-1) * rowH)/2;

  let ang = -Math.PI/2;
  const slices = items.map((it,i)=>{
    const frac = it.value / sum;
    const a0 = ang;
    const a1 = ang + frac * Math.PI * 2;
    ang = a1;

    const x0 = cx + r * Math.cos(a0);
    const y0 = cy + r * Math.sin(a0);
    const x1 = cx + r * Math.cos(a1);
    const y1 = cy + r * Math.sin(a1);
    const large = (a1 - a0) > Math.PI ? 1 : 0;
    const d = `M ${cx} ${cy} L ${x0} ${y0} A ${r} ${r} 0 ${large} 1 ${x1} ${y1} Z`;
    const col = palette[i % palette.length];

    // percentage label
    const mid = (a0 + a1) / 2;
    const tx = cx + (r * 0.67) * Math.cos(mid);
    const ty = cy + (r * 0.67) * Math.sin(mid);
    const pct = Math.round(frac * 100);
    const pctText = pct ? (pct + '%') : '';

    return (
      `<path class="mmd-pie-slice" d="${d}" fill="${col}" stroke="rgba(0,0,0,.65)" stroke-width="2"></path>` +
      (pctText ? `<text class="mmd-pie-percent" x="${tx}" y="${ty}" text-anchor="middle" dominant-baseline="central">${escSvg(pctText)}</text>` : '')
    );
  }).join('');

  const titleSvg = title
    ? `<text class="mmd-pie-title" x="${vbW/2}" y="${pad + 18}" text-anchor="middle" dominant-baseline="central">${escSvg(title)}</text>`
    : '';

  const legendSvg = legendW ? (
    '<g class="mmd-pie-legend">' +
    items.map((it,i)=>{
      const y = legendY0 + i*rowH;
      const col = palette[i % palette.length];
      const lab = normLabel(it.label);
      return (
        `<rect class="mmd-pie-legend-swatch" x="${legendX}" y="${y - box/2}" width="${box}" height="${box}" rx="2" ry="2" fill="${col}" stroke="rgba(0,0,0,.65)" stroke-width="1"></rect>` +
        `<text class="mmd-pie-legend-text" x="${legendX + box + gap}" y="${y}" dominant-baseline="central">${escSvg(lab)}</text>`
      );
    }).join('') +
    '</g>'
  ) : '';

  const svg =
`<svg class="mmd mmd-pie" xmlns="http://www.w3.org/2000/svg"
  width="${vbW}" height="${vbH}"
  data-vbw="${vbW}" data-vbh="${vbH}"
  viewBox="0 0 ${vbW} ${vbH}"
  preserveAspectRatio="xMidYMid meet" role="img" aria-label="Pie chart">
  <style>
    .mmd-pie-title{font: ${titleFont};}
    .mmd-pie-percent{font: ${pctFont};}
    .mmd-pie-legend-text{font: ${legendFont};}
  </style>
  ${titleSvg}
  ${slices}
  ${legendSvg}
</svg>`;

  return svg;
}

function parseMermaidFlowchart(src){
  const raw = String(src||'').replace(/\r\n/g,'\n');
  const lines0 = raw.split('\n');

  let dir = 'TB';
  const nodes = new Map(); // id -> {id,label,shape,_order}
  const edges = [];
  const order = [];

  const ops = ['-.->','-->','==>'];
  let lastId = null; // continuation lines like "--> B" use the previous endpoint

  const normId = (id)=> String(id||'').trim();

  const autoNodeIdFromLabel = (label)=>{
    const s = String(label||'').trim();
    // FNV-1a 32-bit hash (stable id for "loose" labels like: Nicht schwanger)
    let h = 2166136261;
    for(let i=0;i<s.length;i++){
      h ^= s.charCodeAt(i);
      h = Math.imul(h, 16777619);
    }
    const hex = (h >>> 0).toString(16);
    let slug = s.toLowerCase()
      .replace(/<br\s*\/?>/gi,' ')
      .replace(/[^a-z0-9]+/g,'_')
      .replace(/^_+|_+$/g,'')
      .slice(0,24);
    if(!slug) slug = 'n';
    return slug + '_' + hex;
  };


  const remember = (id)=>{
    if(!nodes.has(id)) order.push(id);
  };

  const cleanEndpoint = (s)=>{
    // remove class suffixes like :::foo
    return String(s||'').trim().replace(/:::\s*[A-Za-z0-9_\-:]+(\s+:::\s*[A-Za-z0-9_\-:]+)*\s*$/,'').trim();
  };

  const stripOuterParens = (s)=>{
    s = String(s||'').trim();
    if(s.startsWith('(') && s.endsWith(')') && !s.includes('[') && !s.includes('{')){
      return s.slice(1,-1).trim();
    }
    return s;
  };

  const upsertNode = (id, label, shape)=>{
    id = normId(id);
    if(!id) return null;
    remember(id);
    const prev = nodes.get(id) || { id, label:id, shape:'rect', _order: order.length-1 };
    const next = { ...prev };
    if(label != null){
      let t = String(label).trim();
      if((t.startsWith('"') && t.endsWith('"')) || (t.startsWith("'") && t.endsWith("'"))){
        t = t.slice(1,-1);
      }
      next.label = t;
    }
    if(shape) next.shape = shape;
    next._order = prev._order;
    nodes.set(id, next);
    return next;
  };

  const parseEndpoint = (s)=>{
    s = cleanEndpoint(stripOuterParens(s));
    if(!s) return null;

    const idm = s.match(/^([A-Za-z0-9_:\-]+)\s*(.*)$/);
    if(!idm) return null;
    const id = idm[1];
    let rest = (idm[2]||'').trim();
    if(!rest){
      return upsertNode(id, nodes.get(id)?.label ?? id, nodes.get(id)?.shape ?? 'rect');
    }

    const first = rest[0];
    let close = '';
    let shape = 'rect';
    if(first==='['){ close = ']'; shape='rect'; }
    else if(first==='{'){ close = '}'; shape='diamond'; }
    else if(first==='('){ close = ')'; shape='round'; }
    else{
      // Heuristic (LLM-friendly): treat multi-word bare endpoints like "Nicht schwanger" as a single node label.
      const fullLabel = (id + ' ' + rest).trim();
      const autoId = autoNodeIdFromLabel(fullLabel);
      return upsertNode(autoId, fullLabel, nodes.get(autoId)?.shape ?? 'rect');
    }

    let label = '';
    let q = null;
    for(let i=1;i<rest.length;i++){
      const ch = rest[i];
      if(q){
        label += ch;
        if(ch === q && rest[i-1] !== '\\') q = null;
        continue;
      }
      if(ch === '"' || ch === "'"){ q = ch; label += ch; continue; }
      if(ch === close){
        let full = label.trim();
        const tail = String(rest.slice(i+1) || '').trim();
        if(tail){
          // Common LLM mistake: E[Title]<br>More text (outside brackets). Treat as part of the label.
          if(/^<br\s*\/?>/i.test(tail)){
            const more = tail.replace(/<br\s*\/?>/gi, '\n').trim();
            if(more) full = (full ? (full + '\n' + more) : more);
          }
        }
        return upsertNode(id, full, shape);
      }
      label += ch;
    }

    return upsertNode(id, nodes.get(id)?.label ?? id, nodes.get(id)?.shape ?? 'rect');
  };

  const findEdgeOp = (line, startAt=0)=>{
    // find -->, -.->, ==> outside quotes/brackets
    let q=null;
    let depth=0;
    for(let i=startAt;i<line.length;i++){
      const ch=line[i];
      if(q){
        if(ch===q && line[i-1]!=='\\') q=null;
        continue;
      }
      if(ch==='"' || ch==="'"){ q=ch; continue; }
      if(ch==='['||ch==='{'||ch==='(') depth++;
      if(ch===']'||ch==='}'||ch===')') depth=Math.max(0,depth-1);
      if(depth) continue;
      for(const op of ops){
        if(line.startsWith(op,i)) return { i, op };
      }
    }
    return null;
  };

  const splitEndpointToken = (s)=>{
    // returns { token, rest } where rest begins with the next edge op (or empty)
    let q=null;
    let depth=0;
    for(let i=0;i<s.length;i++){
      const ch=s[i];
      if(q){
        if(ch===q && s[i-1]!=='\\') q=null;
        continue;
      }
      if(ch==='"' || ch==="'"){ q=ch; continue; }
      if(ch==='['||ch==='{'||ch==='(') depth++;
      if(ch===']'||ch==='}'||ch===')') depth=Math.max(0,depth-1);
      if(depth) continue;
      for(const op of ops){
        if(s.startsWith(op,i)){
          return { token: s.slice(0,i).trim(), rest: s.slice(i).trim() };
        }
      }
    }
    return { token: s.trim(), rest: '' };
  };

  const parseEdgeChain = (stmt)=>{
    const src = String(stmt||'');
    const hit0 = findEdgeOp(src, 0);
    if(!hit0) return false;

    let s = src.trim();
    let fromId = null;
    let chainPreLabel = null; // supports: A -- "label" --> B and continuation lines

    // Continuation line? (starts with an op)
    let startsWithOp = false;
    for(const op of ops){
      if(s.startsWith(op)) { startsWithOp = true; break; }
    }

    if(startsWithOp){
      if(!lastId) return true; // can't attach; treat as handled
      fromId = lastId;
    }else{
      const hit = findEdgeOp(s, 0);
      let leftTok = s.slice(0, hit.i).trim();

      // Support Mermaid-style edge labels before the arrow:
      //   A -- "label" --> B
      //   -- "label" --> B   (continuation from previous node)
      // We treat the label as the label for the following arrow op.
      let preLabel = null;
      let endpointTok = leftTok;

      const pre = leftTok.match(/^(.*?)(?:\s+|^)--\s*(?:(?:"([^"]*)")|(?:'([^']*)')|([^]*?))\s*$/);
      if(pre){
        endpointTok = String(pre[1]||'').trim();
        preLabel = String(pre[2]||pre[3]||pre[4]||'').trim();
      }

      if(endpointTok){
        const a = parseEndpoint(endpointTok);
        if(a) fromId = a.id;
      }else{
        if(lastId) fromId = lastId; // continuation
      }

      if(preLabel) chainPreLabel = preLabel;

      s = s.slice(hit.i).trim(); // now begins with op
      if(!fromId) return true;
    }

    while(s){
      // swallow leading whitespace
      s = s.trimStart();
      let op = null;
      for(const o of ops){
        if(s.startsWith(o)) { op = o; break; }
      }
      if(!op) break;
      s = s.slice(op.length).trim();

      // optional |label|
      let elabel = '';
      if(s.startsWith('|')){
        let q=null;
        let j=1;
        for(; j<s.length; j++){
          const ch = s[j];
          if(q){
            if(ch===q && s[j-1] !== '\\') q=null;
            continue;
          }
          if(ch==='"' || ch==="'"){ q=ch; continue; }
          if(ch==='|') break;
        }
        if(j<s.length && s[j]==='|'){
          elabel = s.slice(1,j).trim();
          s = s.slice(j+1).trim();
        }
      }

      // if no |label| was provided, fall back to a pre-arrow label (A -- label --> B)
      if(!elabel && chainPreLabel){
        elabel = chainPreLabel;
        chainPreLabel = null; // only applies to the next edge
      }

      const spl = splitEndpointToken(s);
      const rightTok = spl.token;
      s = spl.rest;

      const b = parseEndpoint(rightTok);
      if(!b){
        // even if we can't parse a node, stop the chain
        break;
      }

      edges.push({
        from: fromId,
        to: b.id,
        style: op === '-.->' ? 'dashed' : (op === '==>' ? 'thick' : 'solid'),
        label: elabel
      });

      fromId = b.id;
      lastId = b.id;
    }

    return true;
  };

  for(const rawLine of lines0){
    const line0 = String(rawLine||'');
    const line = line0.trim();
    if(!line){ lastId = null; continue; }

    // Comments + init
    if(line.startsWith('%%')) continue;

    for(const stmt0 of splitStatements(line0.trim())){
      let stmt = stmt0.replace(/;+\s*$/,'').trim();
      if(!stmt) continue;

      const header = stmt.match(/^(graph|flowchart)\s+([A-Za-z]{2})\b/i);
      if(header){
        dir = header[2].toUpperCase();
        continue;
      }

      // ignore common directives (LLMs love sprinkling these)
      if(/^(classDef|class|style|linkStyle|click|subgraph|end|direction)\b/i.test(stmt)){
        continue;
      }

      if(parseEdgeChain(stmt)) continue;

      const n = parseEndpoint(stmt);
      if(n) lastId = n.id;
    }
  }

  return { dir, nodes, edges, order };
}

// -------- State diagrams (flat states, transitions and start/end) --------
function parseMermaidState(raw){
  const lines = mmdDiagramLines(raw);
  if(!/^stateDiagram(?:-v2)?$/i.test(lines.shift() || '')) throw new Error('unsupported state header');
  const nodes = new Map(), edges = [], order = [];
  let dir = 'TB';
  const validId = /^[\p{L}\p{N}_][\p{L}\p{N}_.$-]*$/u;
  const get = (id, label, shape='round')=>{
    if(!nodes.has(id)){
      order.push(id);
      nodes.set(id,{id,label:label ?? id,shape,_order:order.length-1});
    }else if(label != null){
      nodes.get(id).label = label;
    }
    return id;
  };
  const endpoint = (id, from)=>{
    if(id==='[*]') return get(from?'\u0000start':'\u0000end','',from?'state-start':'state-end');
    if(!validId.test(id)) throw new Error('unsupported state endpoint');
    return get(id);
  };
  for(const line of lines){
    let m = line.match(/^direction\s+(TB|TD|LR)$/i);
    if(m){dir=m[1].toUpperCase(); if(dir==='TD')dir='TB'; continue;}
    m = line.match(/^([^\s:]+)\s*-->\s*([^\s:]+)(?:\s*:\s*(.*))?$/u);
    if(m){
      const from=endpoint(m[1],true), to=endpoint(m[2],false);
      edges.push({from,to,style:'solid',label:m[3] || ''});
      continue;
    }
    m = line.match(/^state\s+"([^"\r\n]*)"\s+as\s+(\S+)$/u);
    if(m && validId.test(m[2])){get(m[2],m[1]);continue;}
    m = line.match(/^state\s+(\S+)$/u);
    if(m && validId.test(m[1])){get(m[1]);continue;}
    m = line.match(/^([^\s:]+)\s*:\s*(.+)$/u);
    if(m && validId.test(m[1])){get(m[1],m[2]);continue;}
    if(validId.test(line) && !/^(state|direction|note|end|classDef|class|style|hide)$/i.test(line)){get(line);continue;}
    // Never pass unsupported composite/concurrent state syntax to flowchart parsing.
    throw new Error('unsupported state statement');
  }
  if(!nodes.size)throw new Error('empty state diagram');
  return {dir,nodes,edges,order,kind:'state'};
}

function layoutFlowchart(g){
  const dir = (g.dir || 'TB').toUpperCase();
  const isLR = (dir === 'LR' || dir === 'RL');

  const nodesArr = Array.from(g.nodes.values()).sort((a,b)=> (a._order??0) - (b._order??0));

  const adj = new Map();
  const radj = new Map();
  for(const n of nodesArr){ adj.set(n.id, []); radj.set(n.id, []); }

  for(const e of g.edges){
    if(!adj.has(e.from)) adj.set(e.from, []);
    if(!radj.has(e.to)) radj.set(e.to, []);
    adj.get(e.from).push(e.to);
    radj.get(e.to).push(e.from);
  }

  // Back-edge detection (cycles) via DFS
  const state = new Map(); // 0=unseen,1=visiting,2=done
  const back = new Set();  // "from->to"
  const dfs = (u)=>{
    state.set(u,1);
    for(const v of (adj.get(u)||[])){
      const st = state.get(v)||0;
      if(st===0) dfs(v);
      else if(st===1) back.add(u+'->'+v);
    }
    state.set(u,2);
  };
  for(const n of nodesArr){
    if((state.get(n.id)||0)===0) dfs(n.id);
  }

  // ---- Node sizing (real-ish text measurement + wrapping)
  const FONT_MAIN = '600 14px system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif';
  const LINE_H = 18;
  const PAD_X = 22;
  const PAD_Y = 16;
  const MIN_W = 104;
  const MAX_W = 520;
  const MAX_TEXT_W = 240; // target wrap width
  const MIN_H_RECT = 44;
  const MIN_H_DIA  = 68;

  const measure = (s, font)=> __mmdTextMeasurer.measure(s, font || FONT_MAIN);

  const hardWrapWord = (word, maxW)=>{
    const chars = Array.from(String(word||''));
    const out = [];
    let cur='';
    for(const ch of chars){
      const t = cur + ch;
      if(cur && measure(t, FONT_MAIN) > maxW){
        out.push(cur);
        cur = ch;
      }else cur = t;
    }
    if(cur) out.push(cur);
    return out.length ? out : [''];
  };

  const wrapText = (label)=>{
    const raw = String(label ?? '').trim();
    if(!raw) return [''];
    const parts = raw.replace(/<br\s*\/?>/gi, '\n').split('\n');
    const lines = [];
    for(const part0 of parts){
      const part = String(part0||'').trim();
      if(!part){ lines.push(''); continue; }
      const words = part.split(/\s+/).filter(Boolean);
      let cur = '';
      for(const w of words){
        const cand = cur ? (cur + ' ' + w) : w;
        if(measure(cand, FONT_MAIN) <= MAX_TEXT_W){
          cur = cand;
        }else{
          if(cur) lines.push(cur);
          if(measure(w, FONT_MAIN) > MAX_TEXT_W){
            const chunks = hardWrapWord(w, MAX_TEXT_W);
            for(let i=0;i<chunks.length;i++){
              if(i===chunks.length-1) cur = chunks[i];
              else lines.push(chunks[i]);
            }
          }else{
            cur = w;
          }
        }
      }
      if(cur) lines.push(cur);
    }
    return lines.length ? lines : [''];
  };

  const measureNode = (label, shape)=>{
    if(shape==='state-start' || shape==='state-end')return {w:24,h:24,lines:[]};
    const lines = wrapText(label);
    let maxLineW = 0;
    for(const l of lines) maxLineW = Math.max(maxLineW, measure(l, FONT_MAIN));

    let w = Math.max(MIN_W, Math.min(MAX_W, maxLineW + PAD_X));
    let h = Math.max(MIN_H_RECT, Math.min(280, (lines.length * LINE_H) + PAD_Y));

    if(shape === 'diamond'){
      h = Math.max(MIN_H_DIA, h);
      w = Math.max(w, Math.min(MAX_W, h * 1.55));
      w = Math.max(w, 160);
    }

    return { w, h, lines };
  };

  const nodeMeta = new Map();
  for(const n of nodesArr){
    nodeMeta.set(n.id, measureNode(n.label, n.shape));
  }

  // ---- Layering (ignore back-edges)
  const indeg = new Map(nodesArr.map(n=>[n.id,0]));
  for(const e of g.edges){
    if(back.has(e.from+'->'+e.to)) continue;
    indeg.set(e.to, (indeg.get(e.to)||0) + 1);
  }
  const q = [];
  for(const [id,d] of indeg.entries()) if(d===0) q.push(id);
  q.sort((a,b)=> (g.nodes.get(a)?._order??0) - (g.nodes.get(b)?._order??0));

  const topo = [];
  while(q.length){
    const u = q.shift();
    topo.push(u);
    for(const v of (adj.get(u)||[])){
      if(back.has(u+'->'+v)) continue;
      indeg.set(v, (indeg.get(v)||0) - 1);
      if(indeg.get(v)===0){
        q.push(v);
        q.sort((a,b)=> (g.nodes.get(a)?._order??0) - (g.nodes.get(b)?._order??0));
      }
    }
  }

  // Longest-path ranks (topo order)
  const layer = new Map(nodesArr.map(n=>[n.id,0]));
  for(const u of topo){
    const lu = layer.get(u)||0;
    for(const v of (adj.get(u)||[])){
      if(back.has(u+'->'+v)) continue;
      layer.set(v, Math.max(layer.get(v)||0, lu+1));
    }
  }

  let maxL = 0;
  for(const n of nodesArr) maxL = Math.max(maxL, layer.get(n.id)||0);
  const layers = Array.from({length:maxL+1}, ()=>[]);
  for(const n of nodesArr){
    const L = layer.get(n.id)||0;
    layers[L].push(n.id);
  }

  // State transitions often have longer labels than flowchart edges.
  const stateLabelWidth = g.kind==='state' ? Math.max(0,...g.edges.map(e=>measure(e.label,'600 12px system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif'))) : 0;
  // ---- Placement
  const PAD = 28;

  if(isLR){
    const GAP_Y = 46;
    const GAP_X = g.kind==='state' ? Math.max(110,stateLabelWidth+28) : 110;

    const colW = layers.map(ids=>{
      let mw = 0;
      for(const id of ids) mw = Math.max(mw, nodeMeta.get(id).w);
      return mw || MIN_W;
    });

    const colH = layers.map(ids=>{
      let h = 0;
      for(let i=0;i<ids.length;i++){
        h += nodeMeta.get(ids[i]).h;
        if(i) h += GAP_Y;
      }
      return h || MIN_H_RECT;
    });

    const totalH = Math.max(...colH, 160) + PAD*2;
    let x = PAD;
    const pos = new Map();

    for(let li=0; li<layers.length; li++){
      const ids = layers[li];
      const cw = colW[li];
      const ch = colH[li];
      const cx = x + cw/2;
      let y = (totalH - ch)/2;

      for(const id of ids){
        const m = nodeMeta.get(id);
        const cy = y + m.h/2;
        pos.set(id, { x:cx, y:cy, w:m.w, h:m.h, layer:li });
        y += m.h + GAP_Y;
      }

      x += cw + GAP_X;
    }

    const totalW = (x - GAP_X) + PAD;

    // Nicer look: single source in first column sits between its children.
    if(layers[0] && layers[0].length===1){
      const id = layers[0][0];
      const outs = (adj.get(id)||[]).filter(v=>!back.has(id+'->'+v));
      const ys = outs.map(v=>pos.get(v)?.y).filter(Number.isFinite);
      if(ys.length){
        pos.get(id).y = ys.reduce((a,b)=>a+b,0) / ys.length;
      }
    }

    // Mirror for RL
    if(dir === 'RL'){
      for(const [id,p] of pos.entries()){
        pos.set(id, { ...p, x: (totalW - p.x) });
      }
    }

    return { dir, nodes:g.nodes, edges:g.edges, meta:nodeMeta, pos, back, width:totalW, height:totalH, kind:g.kind };
  }

  // TB/BT-ish: vertical layers, nodes spread horizontally within a layer
  const GAP_X = g.kind==='state' ? Math.max(30,stateLabelWidth+28) : 30;
  const GAP_Y = 62;

  const layerHeights = layers.map(ids=>{
    let mh = 0;
    for(const id of ids) mh = Math.max(mh, nodeMeta.get(id).h);
    return mh || MIN_H_RECT;
  });

  const layerWidths = layers.map(ids=>{
    let w = 0;
    for(let i=0;i<ids.length;i++){
      w += nodeMeta.get(ids[i]).w;
      if(i) w += GAP_X;
    }
    return w;
  });

  const innerW = Math.max(...layerWidths, 240);
  const totalW = innerW + PAD*2;

  const yByLayer = [];
  let y = PAD;
  for(let i=0;i<layers.length;i++){
    y += layerHeights[i]/2;
    yByLayer.push(y);
    y += layerHeights[i]/2 + GAP_Y;
  }
  const totalH = y - GAP_Y + PAD;

  const pos = new Map();
  for(let li=0; li<layers.length; li++){
    const ids = layers[li];
    const lw = layerWidths[li];
    let x = (totalW - lw)/2;
    for(let i=0;i<ids.length;i++){
      const id = ids[i];
      const m = nodeMeta.get(id);
      const cx = x + m.w/2;
      const cy = yByLayer[li];
      pos.set(id, { x:cx, y:cy, w:m.w, h:m.h, layer:li });
      x += m.w + GAP_X;
    }
  }

  return { dir, nodes:g.nodes, edges:g.edges, meta:nodeMeta, pos, back, width:totalW, height:totalH, kind:g.kind };
}

function renderFlowchartSvg(g){
  const arrowId = 'mmdArrow' + Math.random().toString(36).slice(2,7);

  // helper: anchor points
  const anchor = (p, which)=>{
    if(which==='top') return [p.x, p.y - p.h/2];
    if(which==='bot') return [p.x, p.y + p.h/2];
    if(which==='left') return [p.x - p.w/2, p.y];
    if(which==='right') return [p.x + p.w/2, p.y];
    return [p.x,p.y];
  };

  // compute routing extents
  let maxX = -Infinity, maxY = -Infinity, minX = Infinity, minY = Infinity;
  const bump = (x,y)=>{
    if(!Number.isFinite(x) || !Number.isFinite(y)) return;
    minX = Math.min(minX, x);
    minY = Math.min(minY, y);
    maxX = Math.max(maxX, x);
    maxY = Math.max(maxY, y);
  };

  for(const p of g.pos.values()){
    bump(p.x - p.w/2, p.y - p.h/2);
    bump(p.x + p.w/2, p.y + p.h/2);
  }

  // for back-edge routing
  let rightMost = -Infinity, bottomMost = -Infinity, leftMost = Infinity;
  for(const p of g.pos.values()){
    rightMost = Math.max(rightMost, p.x + p.w/2);
    leftMost = Math.min(leftMost, p.x - p.w/2);
    bottomMost = Math.max(bottomMost, p.y + p.h/2);
  }

  const pathFor = (e)=>{
    const a = g.pos.get(e.from);
    const b = g.pos.get(e.to);
    if(!a || !b) return { d:'', labelPos:null, pts:[] };

    const isLR = (g.dir==='LR' || g.dir==='RL');
    const isBack = g.back.has(e.from+'->'+e.to) || (!isLR && (b.layer <= a.layer)) || (isLR && (b.x <= a.x));

    const pts = [];
    if(isBack){
      const loop = 44;
      if(!isLR){
        // Prefer a separate side entry so the return arrow does not merge
        // with a forward edge entering the top of the target.
        const sideClear = (p, side)=>{
          const [x,y] = anchor(p,side);
          for(const other of g.pos.values()){
            if(other===p) continue;
            if(y < other.y-other.h/2-4 || y > other.y+other.h/2+4) continue;
            if(side==='right' ? other.x+other.w/2 > x : other.x-other.w/2 < x) return false;
          }
          return true;
        };
        if(a!==b && a.y!==b.y){
          for(const side of ['right','left']){
            if(!sideClear(a,side) || !sideClear(b,side)) continue;
            const [sx,sy] = anchor(a,side);
            const [ex,ey] = anchor(b,side);
            const outX = side==='right' ? rightMost+loop : leftMost-loop;
            const d = `M ${sx} ${sy} L ${outX} ${sy} L ${outX} ${ey} L ${ex} ${ey}`;
            pts.push([sx,sy],[outX,sy],[outX,ey],[ex,ey]);
            const labelGap = g.kind==='state' && e.label ? mmdWidth(e.label,'600 12px system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif')/2+8 : 8;
            return { d, labelPos: e.label? [outX+(side==='right'?labelGap:-labelGap), (sy+ey)/2] : null, pts };
          }
        }
        const [sx,sy] = anchor(a,'right');
        const [ex,ey] = anchor(b,'top');
        const outX = rightMost + loop;
        const y1 = sy;
        const y2 = Math.min(ey - 18, sy + 18);
        const d = `M ${sx} ${sy} L ${outX} ${y1} L ${outX} ${y2} L ${ex} ${y2} L ${ex} ${ey}`;
        pts.push([sx,sy],[outX,y1],[outX,y2],[ex,y2],[ex,ey]);
        return { d, labelPos: e.label? [outX-8, (y1+y2)/2] : null, pts };
      }else{
        const [sx,sy] = anchor(a,'bot');
        const [ex,ey] = anchor(b,'left');
        const outY = bottomMost + loop;
        const x2 = Math.min(ex - 18, sx + 18);
        const d = `M ${sx} ${sy} L ${sx} ${outY} L ${x2} ${outY} L ${x2} ${ey} L ${ex} ${ey}`;
        pts.push([sx,sy],[sx,outY],[x2,outY],[x2,ey],[ex,ey]);
        return { d, labelPos: e.label? [(sx+ex)/2, outY-8] : null, pts };
      }
    }

    if(!isLR){
      const [sx,sy] = anchor(a,'bot');
      const [ex,ey] = anchor(b,'top');
      const dy = Math.max(40, Math.abs(ey - sy) * 0.5);
      const c1x = sx, c1y = sy + dy;
      const c2x = ex, c2y = ey - dy;
      const d = `M ${sx} ${sy} C ${c1x} ${c1y} ${c2x} ${c2y} ${ex} ${ey}`;
      pts.push([sx,sy],[c1x,c1y],[c2x,c2y],[ex,ey]);
      return { d, labelPos: e.label? [(sx+ex)/2, (sy+ey)/2 - 8] : null, pts };
    }else{
      const [sx,sy] = anchor(a,'right');
      const [ex,ey] = anchor(b,'left');
      const dx = Math.max(52, Math.abs(ex - sx) * 0.5);
      const c1x = sx + dx, c1y = sy;
      const c2x = ex - dx, c2y = ey;
      const d = `M ${sx} ${sy} C ${c1x} ${c1y} ${c2x} ${c2y} ${ex} ${ey}`;
      pts.push([sx,sy],[c1x,c1y],[c2x,c2y],[ex,ey]);
      return { d, labelPos: e.label? [(sx+ex)/2, (sy+ey)/2 - 8] : null, pts };
    }
  };

  const edgePathSvg = (e)=>{
    const info = pathFor(e);
    if(!info.d) return '';
    for(const [x,y] of info.pts) bump(x,y);

    let cls = 'mmd-edge';
    if(e.style==='dashed') cls += ' mmd-edge-dashed';
    if(e.style==='thick') cls += ' mmd-edge-thick';

    // arrow on last segment
    const path = `<path class="${cls}" d="${info.d}" marker-end="url(#${arrowId})"></path>`;

    let lbl = '';
    if(e.label && info.labelPos){
      const [lx,ly] = info.labelPos;
      // bump a small label box
      const lw = __mmdTextMeasurer.measure(e.label, '600 12px system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif');
      bump(lx - lw/2, ly-10);
      bump(lx + lw/2, ly+10);
      lbl = `<text class="mmd-edge-label" x="${lx}" y="${ly}" text-anchor="middle" dominant-baseline="central">${escSvg(e.label)}</text>`;
    }
    return path + lbl;
  };

  const nodeSvg = (n)=>{
    const p = g.pos.get(n.id);
    const meta = g.meta.get(n.id);
    if(!p || !meta) return '';
    const x0 = p.x - p.w/2;
    const y0 = p.y - p.h/2;

    let shapeSvg = '';
    if(n.shape==='state-start' || n.shape==='state-end'){
      const cx=p.x, cy=p.y;
      if(n.shape==='state-start')return `<circle cx="${cx}" cy="${cy}" r="12" fill="currentColor"/>`;
      return `<g><circle cx="${cx}" cy="${cy}" r="11" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="${cx}" cy="${cy}" r="7" fill="currentColor"/></g>`;
    }
    if(n.shape === 'diamond'){
      const cx = p.x, cy = p.y;
      const w = p.w, hh = p.h;
      const pts = [
        [cx, cy - hh/2],
        [cx + w/2, cy],
        [cx, cy + hh/2],
        [cx - w/2, cy]
      ];
      shapeSvg = `<polygon class="mmd-node" points="${pts.map(pt=>pt.join(',')).join(' ')}"></polygon>`;
    }else if(n.shape === 'round'){
      const r = 14;
      shapeSvg = `<rect class="mmd-node" x="${x0}" y="${y0}" width="${p.w}" height="${p.h}" rx="${r}" ry="${r}"></rect>`;
    }else{
      shapeSvg = `<rect class="mmd-node" x="${x0}" y="${y0}" width="${p.w}" height="${p.h}" rx="2" ry="2"></rect>`;
    }

    // Labels (centered, multiline)
    const lines = meta.lines || [n.label||''];
    const lineH = 18;
    const startY = p.y - ((lines.length-1) * lineH)/2;
    const text = lines.map((ln,i)=>{
      const yy = startY + i*lineH;
      return `<text class="mmd-label" x="${p.x}" y="${yy}" text-anchor="middle" dominant-baseline="central">${escSvg(ln)}</text>`;
    }).join('');

    return `<g class="mmd-n">${shapeSvg}${text}</g>`;
  };

  const edgesSvg = g.edges.map(edgePathSvg).join('');
  const nodesSvg = Array.from(g.nodes.values()).sort((a,b)=> (a._order??0)-(b._order??0)).map(nodeSvg).join('');

  const margin = 28;
  const vbX = Math.floor((Number.isFinite(minX)?minX:0) - margin);
  const vbY = Math.floor((Number.isFinite(minY)?minY:0) - margin);
  const vbW = Math.ceil(((Number.isFinite(maxX)?maxX:0) - (Number.isFinite(minX)?minX:0)) + margin*2);
  const vbH = Math.ceil(((Number.isFinite(maxY)?maxY:0) - (Number.isFinite(minY)?minY:0)) + margin*2);

  // Provide intrinsic pixel size; JS/CSS will downscale to fit (and cap upscaling).
  const svg =
`<svg class="mmd${g.kind==='state'?' mmd-state':''}" xmlns="http://www.w3.org/2000/svg"
  width="${vbW}" height="${vbH}"
  data-vbw="${vbW}" data-vbh="${vbH}"
  viewBox="${vbX} ${vbY} ${vbW} ${vbH}"
  preserveAspectRatio="xMidYMid meet" role="img" aria-label="${g.kind==='state'?'State diagram':'Diagram'}">
  <defs>
    <marker id="${arrowId}" viewBox="0 0 10 10" refX="8.5" refY="5" markerWidth="6" markerHeight="6" orient="auto">
      <path d="M 0 0 L 10 5 L 0 10 z" fill="currentColor"></path>
    </marker>
  </defs>
  ${edgesSvg}
  ${nodesSvg}
</svg>`;
  return svg;
}

// Fit diagrams to container without insane upscaling.
let __mmdFitRaf = 0;
function fitMermaidSvgs(root){
  const scope = root || document;
  const svgs = scope.querySelectorAll ? scope.querySelectorAll('svg.mmd[data-vbw]') : [];
  const MAX_UP_SMALL = 1.55; // allow small graphs to grow
  const MAX_UP_MED   = 1.25;
  const MAX_UP_LARGE = 1.10;
  svgs.forEach(svg=>{
    const vbw = Number(svg.dataset.vbw||0);
    if(!vbw) return;
    const wrap = svg.closest('.mmd-wrap');
    const w = wrap ? wrap.clientWidth : (svg.parentElement ? svg.parentElement.clientWidth : 0);
    if(!w) return;
    const maxUp = vbw < 520 ? MAX_UP_SMALL : (vbw < 820 ? MAX_UP_MED : MAX_UP_LARGE);
    const desired = Math.min(w, vbw * maxUp);
    svg.style.width = Math.max(60, Math.floor(desired)) + 'px';
    svg.style.height = 'auto';
  });
}
function scheduleFitMermaid(root){
  if(__mmdFitRaf) cancelAnimationFrame(__mmdFitRaf);
  __mmdFitRaf = requestAnimationFrame(()=>{ __mmdFitRaf=0; fitMermaidSvgs(root); });
}
window.addEventListener('resize', ()=>scheduleFitMermaid(document));
// ---------- /Minimal Mermaid renderer ----------

  return { mermaidToSvg, scheduleFitMermaid };
}
