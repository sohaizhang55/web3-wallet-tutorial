// 所有页面共用：网络切换、API 调用、输出框、钱包选择条。
// 每个功能页只写自己的函数（见 web/pages/*.html 底部的 <script>）。
//
// 页面里跟网络有关的文字不写死，用标记让这里填：
//   <span data-net="label">   网络名，如 Sepolia / BSC Testnet
//   <span data-net="chain">   链名，如 Ethereum 测试网
//   <span data-net="native">  原生币，如 ETH / tBNB
//   <span data-net="token">   示例代币符号，如 LINK
//   <a data-net-href="faucet|explorer">  链接到水龙头 / 区块浏览器
// 页面想在切换网络时做额外的事，监听 document 上的 'netchange' 事件。

const WALLET_KEY  = 'web3tut.wallet';  // 跨页面记住「当前钱包」
const NETWORK_KEY = 'web3tut.network'; // 跨页面记住「当前网络」

let NETS = [];   // 后端 /api/config 给的网络列表
let net  = null; // 当前网络

const $ = id => document.getElementById(id);
function cur(){ return $('wallet') ? $('wallet').value : ''; }
function show(id, html, cls=''){ const e=$(id); e.className='out show '+cls; e.innerHTML=html; }
function esc(s){ return String(s).replace(/[&<>]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;'}[c])); }

// 复制到剪贴板，按钮上短暂显示「已复制 ✓」。
// 127.0.0.1 / localhost 算安全上下文，navigator.clipboard 能用；不行就退回老办法 execCommand
async function copyText(text, btn){
  if(!text) return;
  let ok = false;
  try{ await navigator.clipboard.writeText(text); ok = true; }
  catch(e){
    const ta = document.createElement('textarea');
    ta.value = text; ta.style.position='fixed'; ta.style.opacity='0';
    document.body.appendChild(ta); ta.select();
    try{ ok = document.execCommand('copy'); }catch(e2){}
    ta.remove();
  }
  if(btn){
    const old = btn.dataset.label || (btn.dataset.label = btn.textContent);
    btn.textContent = ok ? '已复制 ✓' : '复制失败';
    clearTimeout(btn._t); btn._t = setTimeout(()=>{ btn.textContent = old; }, 1200);
  }
}

function store(k, v){ try{ localStorage.setItem(k, v||''); }catch(e){} }
function load(k){ try{ return localStorage.getItem(k)||''; }catch(e){ return ''; } }

// 后端路由：/api/<action>?...  （由 server.py 转给 web/api.php），自动带上当前网络
async function api(action, query='', opts={}){
  const q = [query, net ? 'network='+encodeURIComponent(net.key) : ''].filter(Boolean).join('&');
  const r = await fetch('/api/'+action+(q?'?'+q:''), opts);
  const j = await r.json().catch(()=>({ok:false,error:'返回不是 JSON'}));
  if(!j.ok) throw new Error(j.error||('HTTP '+r.status));
  return j;
}
function post(action, data){
  return api(action, '', {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(data||{})});
}

// ---------- 网络 ----------
async function loadNetworks(){
  const sel = $('network');
  try{
    const j = await api('config');
    NETS = j.networks;
    sel.innerHTML = NETS.map(n=>`<option value="${n.key}">${esc(n.label)} · chainId ${n.chainId}</option>`).join('');
    const want = load(NETWORK_KEY);
    setNetwork(NETS.some(n=>n.key===want) ? want : j.default);
  }catch(e){ sel.innerHTML = `<option>网络加载失败：${esc(e.message)}</option>`; }
}

function setNetwork(key){
  net = NETS.find(n=>n.key===key) || NETS[0];
  $('network').value = net.key;
  store(NETWORK_KEY, net.key);
  const text = {label:net.label, chain:net.chain, native:net.native, token:net.tokenSymbol};
  document.querySelectorAll('[data-net]').forEach(e=>{ e.textContent = text[e.dataset.net] ?? ''; });
  document.querySelectorAll('[data-net-href]').forEach(e=>{ e.href = net[e.dataset.netHref] || '#'; });
  document.querySelectorAll('.out.show').forEach(e=>{ e.className='out'; }); // 旧网络的结果清掉，免得看混
  renderTokenBar();                                                         // 顶部代币栏 + 全局候选，每页都有
  document.dispatchEvent(new CustomEvent('netchange', {detail: net}));
}

// 全局代币栏 + <datalist id="tokenList">：从 config 的 tokens 填，任何页面都能复制/下拉选，不用回总览
function renderTokenBar(){
  const toks = (net && net.tokens) ? net.tokens : [];
  const chips = $('tokenChips');
  if(chips){
    chips.innerHTML = toks.length ? toks.map(t=>{
      const short = t.address.slice(0,8)+'…'+t.address.slice(-4);
      return `<span class="mono" title="${esc(t.address)}"><b>${esc(t.symbol)}</b> ${short}</span>`
           + ` <button class="ghost" onclick="copyText('${esc(t.address)}', this)" title="复制 ${esc(t.symbol)} 合约地址">复制</button>`;
    }).join(' &nbsp; ') : '（本网络没有配置代币）';
  }
  const dl = $('tokenList');
  if(dl) dl.innerHTML = toks.map(t=>`<option value="${esc(t.address)}">${esc(t.symbol)}</option>`).join('');
}

// ---------- 钱包（和网络无关：同一地址在所有 EVM 链上通用） ----------
async function loadWallets(){
  const sel = $('wallet'); if(!sel) return;
  const toPick = $('toPick'); // 只有转账页有
  try{
    const {wallets} = await api('wallets');
    const prev = sel.value || load(WALLET_KEY);
    sel.innerHTML='';
    if(toPick) toPick.innerHTML='<option value="">↙ 选我的另一个钱包</option>';
    if(!wallets.length){ sel.innerHTML='<option value="">（还没有钱包，先去「创建钱包」或「HD 钱包」生成）</option>'; }
    wallets.forEach(w=>{
      const label=(w.hd?'[HD] ':'')+w.address;
      sel.insertAdjacentHTML('beforeend', `<option value="${w.address}">${label}</option>`);
      if(toPick) toPick.insertAdjacentHTML('beforeend', `<option value="${w.address}">${label}</option>`);
    });
    if([...sel.options].some(o=>o.value===prev)) sel.value=prev;
    store(WALLET_KEY, sel.value);
    $('walletCount').textContent = wallets.length?`（共 ${wallets.length} 个）`:'';
  }catch(e){ $('walletCount').textContent='加载失败：'+e.message; }
}

// 新建钱包后刷新列表并选中它
async function selectWallet(addr){ store(WALLET_KEY, addr); await loadWallets(); }

document.addEventListener('DOMContentLoaded', async ()=>{
  $('network').addEventListener('change', e=>setNetwork(e.target.value));
  $('wallet').addEventListener('change', e=>store(WALLET_KEY, e.target.value));
  await loadNetworks();
  loadWallets();
});
