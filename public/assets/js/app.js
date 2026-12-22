// Lossless and Found web UI: persistent shell, in-app navigation, player bar, queue.
// The gapless engine is public/assets/js/player/.
// ?v= : browsers cached the engine for a week, so a new engine (playback speed) never
// arrived. Scripts are now served no-cache (deploy/example/nginx.conf).
import { createPlayer } from '/assets/js/player/index.js?v=20261222';

const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];
const csrf = () => $('meta[name=csrf]')?.content || '';
const post = (url, body) => fetch(url, { method: 'POST', headers: { 'X-CSRF-Token': csrf(), 'Content-Type': 'application/x-www-form-urlencoded' }, body: body || '' });
const postJson = (url, data) => fetch(url, { method: 'POST', headers: { 'X-CSRF-Token': csrf(), 'Content-Type': 'application/json' }, body: JSON.stringify(data || {}) }).then(r => r.json());
const setStar = (b, on) => { b.textContent = on ? '★' : '☆'; b.classList.toggle('on', on); };
const fmt = s => { s = Math.max(0, Math.floor(s || 0)); const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = String(s % 60).padStart(2, '0'); return h ? `${h}:${String(m).padStart(2, '0')}:${x}` : `${m}:${x}`; };
const store = { get: (k, d) => { try { const v = localStorage.getItem('ts.' + k); return v === null ? d : JSON.parse(v); } catch { return d; } },
                set: (k, v) => { try { localStorage.setItem('ts.' + k, JSON.stringify(v)); } catch {} } };

// ---------------------------------------------------------------- player ---
const BROWSER_NATIVE = ['flac', 'mp3', 'm4a', 'mp4', 'aac', 'wav', 'ogg', 'oga', 'opus'];
const player = createPlayer({
  urlFor: (t, at) => {
    if (BROWSER_NATIVE.includes(t.format)) return `/stream/${t.id}`;
    return at > 0 ? { url: `/stream/${t.id}/at/${Math.floor(at)}`, startsAt: Math.floor(at) } : `/stream/${t.id}`;
  },
});
let queue = [];
player.volume = store.get('volume', 0.8);

function setQueue(tracks, index, { play = true } = {}) {
  queue = tracks.slice();
  player.load(queue, index, { play });
  renderQueue(); saveQueue();
}
function updateQueue(tracks, index) {
  queue = tracks.slice();
  if (player.track) player.setQueue(queue, index); else player.load(queue, 0, { play: false });
  renderQueue(); saveQueue();
}
// A star changed: the player bar, the rows on the page and the queue all show it.
async function toggleStar(id) {
  const r = await post(`/star/track/${id}`);
  if (!r.ok) return toast('Could not change the star');
  const { starred } = await r.json(), pt = pageTracks();
  [...queue, ...pt].forEach(t => { if (t.id === id) t.starred = starred; });
  $$('[data-act=star-track]').forEach(b => { if (pt[+b.closest('tr').dataset.i]?.id === id) setStar(b, starred); });
  if (player.track?.id === id) setStar($('#pstar'), starred);
}
// The songs of this page; on a folder of albums, those beneath it.
async function playPage(shuffle) {
  let tracks = pageTracks();
  if (!tracks.length) {
    const id = $('#main [data-folder]')?.dataset.folder; if (!id) return;
    const r = await fetch(`/player/folder/${id}${shuffle ? '?shuffle=1' : ''}`, { credentials: 'same-origin' });
    if (!r.ok) return toast('Could not load the songs');
    const j = await r.json(); tracks = j.tracks;
    if (!tracks.length) return toast('No songs here');
    if (j.more) toast(`Playing ${tracks.length.toLocaleString()} of the songs here`);
  } else if (shuffle) tracks = shuffled(tracks);
  setQueue(tracks, 0);
}
function insertNext(tracks) {
  if (!queue.length) return setQueue(tracks, 0);
  const i = player.index ?? 0;
  updateQueue([...queue.slice(0, i + 1), ...tracks, ...queue.slice(i + 1)], i);
}
function append(tracks) {
  if (!queue.length) return setQueue(tracks, 0, { play: false });
  updateQueue([...queue, ...tracks], player.index ?? 0);
}

// Now playing + play recording (a play counts after 50% or 4 minutes).
let reported = null;
player.addEventListener('trackchange', e => {
  const t = e.detail.track;
  reported = null;
  showTrack(t);
  if (t) post(`/player/now-playing/${t.id}`);
  saveQueue();
  markCurrent();
  renderQueue();
});
player.addEventListener('timeupdate', e => {
  const { currentTime: c, duration: d } = e.detail;
  $('#ptime').textContent = `${fmt(c)} / ${fmt(d)}`;
  $('#progbar').style.width = d ? `${Math.min(100, c / d * 100)}%` : '0';
  const t = player.track;
  if (t && reported !== t.id && d && (c >= d / 2 || c >= 240)) { reported = t.id; post(`/player/played/${t.id}`); }
});
player.addEventListener('play', () => { $('#pplay').textContent = '❚❚'; $('#pplay').setAttribute('aria-label', 'Pause'); $('#pplay').title = 'Pause'; });
player.addEventListener('pause', () => { $('#pplay').textContent = '▶'; $('#pplay').setAttribute('aria-label', 'Play'); $('#pplay').title = 'Play'; saveQueue(); });
player.addEventListener('ended', () => { $('#pplay').textContent = '▶'; $('#pplay').setAttribute('aria-label', 'Play'); $('#pplay').title = 'Play'; });
player.addEventListener('error', e => {
  console.warn('player', e.detail);
  // Reported so fallbacks can be diagnosed on phones (no console there).
  const d = e.detail || {}, err = d.error || {};
  postJson('/player/error', {
    track: d.track?.id, format: d.track?.format, fallback: d.fallback,
    error: `${err.name || 'Error'}: ${err.message || String(err)}`, webcodecs: typeof AudioDecoder !== 'undefined',
  }).catch(() => {});
});

$('#pstar').onclick = () => { if (player.track) toggleStar(player.track.id); };
$('#pplay').onclick = () => (queue.length ? player.toggle() : null);
$('#pnext').onclick = () => player.next();
$('#pprev').onclick = () => player.prev();
$('#prepeat').onclick = () => { const m = { off: 'all', all: 'one', one: 'off' }[player.repeat || 'off']; player.repeat = m; $('#prepeat').classList.toggle('on', m !== 'off'); $('#prepeat').title = `Repeat: ${m}`; };
$('#pshuffle').onclick = () => {
  if (queue.length < 2) return;
  const cur = queue[player.index], rest = queue.filter((_, i) => i !== player.index);
  for (let i = rest.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [rest[i], rest[j]] = [rest[j], rest[i]]; }
  updateQueue([cur, ...rest], 0);
};
$('#pvol').value = player.volume;
$('#pvol').oninput = e => { player.volume = +e.target.value; store.set('volume', player.volume); };
$('#progress').onclick = e => {
  const r = e.currentTarget.getBoundingClientRect(), d = player.duration;
  if (d) player.seek((e.clientX - r.left) / r.width * d);
};
$('#pqueue').onclick = () => toggleQueue();

// Loop A ↔ B: repeat a section of the current song until cancelled.
// The player's timeupdate is ~4/s, so a 40 ms timer watches for B (background tabs throttle
// timers, so a hidden tab may overshoot B a little). A track change cancels the loop.
const ab = { on: false, a: 0, b: 0, timer: null, track: null };
const abFmt = s => fmt(Math.round(s * 10) / 10) + (s % 1 >= 0.05 ? '.' + Math.floor((s % 1) * 10) : '');
function abMax() { return Math.max(0, (player.duration || 0) - 0.25); }
function abRender() {
  const d = player.duration || 0;
  $('#aba').max = $('#abb').max = String(abMax());
  $('#aba').value = String(ab.a); $('#abb').value = String(ab.b);
  $('#abat').textContent = abFmt(ab.a); $('#abbt').textContent = abFmt(ab.b);
  $('#abinfo').textContent = ab.on ? `looping ${abFmt(ab.b - ab.a)}` : '';
  const r = $('#abrange'); r.hidden = !ab.on || !d;
  if (d) { r.style.left = `${ab.a / d * 100}%`; r.style.width = `${(ab.b - ab.a) / d * 100}%`; }
  $('#pab').classList.toggle('on', ab.on);
}
function abStart() {
  const d = player.duration || 0;
  if (!player.track || !d) { toast('Play a song first'); return; }
  ab.track = player.track.id;
  ab.a = Math.min(Math.floor((player.currentTime || 0) * 10) / 10, Math.max(0, abMax() - 1));
  ab.b = Math.min(ab.a + 15, abMax());
  ab.on = true; $('#abpanel').hidden = false;
  clearInterval(ab.timer);
  ab.timer = setInterval(() => {
    if (!ab.on || player.paused) return;
    const t = player.currentTime || 0;
    if (t >= ab.b) player.seek(ab.a);
  }, 40);
  abRender();
}
function abStop() { ab.on = false; clearInterval(ab.timer); ab.timer = null; $('#abpanel').hidden = true; abRender(); }
$('#pab').onclick = () => (ab.on ? abStop() : abStart());
$('#aba').oninput = e => { ab.a = Math.min(+e.target.value, abMax()); if (ab.b < ab.a + 0.5) ab.b = Math.min(ab.a + 0.5, abMax()); abRender(); };
$('#abb').oninput = e => { ab.b = Math.max(+e.target.value, 0.5); if (ab.a > ab.b - 0.5) ab.a = Math.max(0, ab.b - 0.5); abRender(); };
$$('[data-ab]').forEach(b => b.onclick = () => {
  const t = Math.floor((player.currentTime || 0) * 10) / 10;
  if (b.dataset.ab === 'cancel') return abStop();
  if (b.dataset.ab === 'seta') { ab.a = Math.min(t, abMax()); if (ab.b < ab.a + 0.5) ab.b = Math.min(ab.a + 0.5, abMax()); }
  if (b.dataset.ab === 'setb') { ab.b = Math.max(t, 0.5); if (ab.a > ab.b - 0.5) ab.a = Math.max(0, ab.b - 0.5); }
  abRender();
});
player.addEventListener('trackchange', e => { if (ab.on && e.detail.track?.id !== ab.track) abStop(); });

// Playback speed 0.5×–1.5×, pitch kept. Not kept across page loads.
function speedRender() {
  const r = player.rate;
  $('#speed').value = String(r);
  $('#speedt').textContent = r.toFixed(2) + '×';
  $('#pspeed').textContent = (Math.round(r * 100) / 100) + '×';
  $('#pspeed').classList.toggle('on', r !== 1);
}
$('#pspeed').onclick = () => { $('#speedpanel').hidden = !$('#speedpanel').hidden; speedRender(); };
player.addEventListener('ratechange', e => {
  const m = e.detail.stretch;
  $('#speedpanel .hint').textContent = m === 'signalsmith' ? 'pitch stays the same (high-quality)' : m === 'browser' ? 'pitch stays the same (browser; may sound rough)' : 'pitch stays the same';
});
$('#speed').oninput = e => { $('#speedt').textContent = (+e.target.value).toFixed(2) + '×'; };
$('#speed').onchange = e => { player.rate = +e.target.value; speedRender(); };   // applied on release: switching paths re-seeks
$('[data-speed=reset]').onclick = () => { player.rate = 1; speedRender(); };
$$('[data-q]').forEach(b => b.onclick = () => {
  const a = b.dataset.q;
  if (a === 'close') toggleQueue(false);
  if (a === 'clear') { queue = []; player.load([], 0, { play: false }); renderQueue(); saveQueue(); }
  if (a === 'shuffle') $('#pshuffle').click();
});
function toggleQueue(show) { const q = $('#queue'); q.hidden = show === undefined ? !q.hidden : !show; }
// Queue persistence: the same server-side queue the Subsonic API uses (AVSub can resume it).
let saveTimer = null;
function saveQueue() {
  clearTimeout(saveTimer);
  saveTimer = setTimeout(() => postJson('/player/queue', { tracks: queue.map(t => t.id), index: player.index ?? 0, position: player.currentTime || 0 }), 1000);
}
setInterval(() => { if (queue.length && !player.paused) saveQueue(); }, 15000);
let restored = false;
async function restoreQueue() {
  // Once per page load only. (A stray call after every in-app navigation reloaded the
  // queue at its last saved position, which made the playing song jump.)
  if (restored) return; restored = true;
  try {
    const r = await fetch('/player/queue', { credentials: 'same-origin' }); if (!r.ok) return;
    const q = await r.json();
    if (queue.length) return;   // something was started before the saved queue arrived: keep it
    if (q.tracks?.length) { queue = q.tracks; player.load(queue, q.index || 0, { play: false, time: q.position || 0 }); renderQueue(); showTrack(queue[q.index || 0]); }
  } catch {}
}
function showTrack(t) {
  $('#nptitle').textContent = t?.title || '';
  $('#npartist').textContent = [t?.artist, t?.album].filter(Boolean).join(' — ');
  setStar($('#pstar'), !!t?.starred);
  const img = $('#npcover');
  if (t?.cover) { img.src = t.cover; img.hidden = false; } else img.hidden = true;
}

function renderQueue() {
  const ol = $('#qlist'); ol.textContent = '';
  queue.forEach((t, i) => {
    const li = document.createElement('li');
    li.textContent = `${t.title} — ${t.artist || ''}`;
    if (i === player.index) li.className = 'current';
    li.onclick = ev => { if (ev.target.classList.contains('rm')) return; player.playIndex(i); };
    const rm = document.createElement('span'); rm.className = 'rm'; rm.textContent = '✕'; rm.title = 'Remove';
    rm.onclick = () => { const cur = player.index; const next = queue.filter((_, j) => j !== i); if (i === cur) { setQueue(next, Math.min(i, next.length - 1), { play: !player.paused }); } else updateQueue(next, i < cur ? cur - 1 : cur); };
    li.append(rm); ol.append(li);
  });
  $('#qempty').hidden = queue.length > 0;
}
function markCurrent() {
  const t = player.track;
  const pt = pageTracks();
  $$('#tracks tbody tr').forEach(tr => tr.classList.toggle('current', !!t && pt[+tr.dataset.i]?.id === t.id));
}

// ------------------------------------------------------------ page logic ---
// Parsed once per page: re-parsing per row hung the browser on a 5,074-file folder.
let pageTracksCache = [], pageTracksEl;   // el starts undefined: a page without songs has null
function pageTracks() {
  const el = $('#pagetracks');
  if (el !== pageTracksEl) { pageTracksEl = el; try { pageTracksCache = JSON.parse(el?.textContent || '[]'); } catch { pageTracksCache = []; } }
  return pageTracksCache;
}
function shuffled(a) { a = a.slice(); for (let i = a.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [a[i], a[j]] = [a[j], a[i]]; } return a; }

function initPage() {
  sleeveColour();
  const nav = $('#main').dataset.nav;
  $$('.topnav a').forEach(a => a.classList.toggle('on', a.dataset.nav === nav));

  const tracks = pageTracks();
  $$('[data-act]', $('#main')).forEach(b => b.onclick = () => {
    const tr = b.closest('tr'), i = tr ? +tr.dataset.i : 0;
    switch (b.dataset.act) {
      case 'play-all': return playPage(false);
      case 'shuffle': return playPage(true);
      case 'add-all': return tracks.length && append(tracks);
      case 'play': return setQueue(tracks, i);
      case 'add': return append([tracks[i]]);
      case 'next': return insertNext([tracks[i]]);
      case 'star-track': return toggleStar(tracks[i].id);
      case 'star': return post(`/star/folder/${$('#main [data-folder]')?.dataset.folder || ''}`).then(r => r.json()).then(j => { setStar(b, j.starred); });
      case 'new-playlist': { const n = prompt('Name for the new playlist'); if (n) postJson('/playlists/new', { name: n, tracks: [] }).then(j => go(j.url)); return; }
      case 'pl-copy': return postJson(`/playlist/${plId()}/copy`).then(j => j.url && go(j.url));
      case 'pl-rename': { const n = prompt('Playlist name', $('#plname').textContent); if (n) postJson(`/playlist/${plId()}/update`, { name: n }).then(() => go(location.pathname, false)); return; }
      case 'pl-visibility': return postJson(`/playlist/${plId()}/update`, { visibility: b.dataset.visibility === 'shared' ? 'private' : 'shared' }).then(() => go(location.pathname, false));
      case 'pl-delete': if (confirm('Delete this playlist?')) postJson(`/playlist/${plId()}/delete`).then(j => go(j.url || '/playlists')); return;
      case 'pl-remove': return savePlaylistOrder(rowIds().filter((_, j) => j !== i));
      case 'share-link': return shareDialog();
      case 'folder-sort': { const first = location.pathname.replace(/\/~\d+$/, ''); return post(`/folder-sort/${b.dataset.sort}`).then(() => go(first, first !== location.pathname)); }
    }
  });
  const sel = $('#selection');
  if (sel) sel.onchange = () => {
    const picked = $$('#tracks tbody tr').filter(tr => $('input[type=checkbox]', tr)?.checked).map(tr => +tr.dataset.i);
    const act = sel.value; sel.value = '';
    if (!picked.length) { alert('Select some songs first (the checkboxes).'); return; }
    const chosen = picked.map(i => tracks[i]);
    if (act === 'play') setQueue(chosen, 0);
    else if (act === 'add') append(chosen);
    else if (act === 'next') insertNext(chosen);
    else if (act === 'playlist') addToPlaylist(chosen.map(t => t.id));
    else if (act === 'remove') savePlaylistOrder(rowIds().filter((_, j) => !picked.includes(j)));
  };
  initDrag();
  const all = $('#checkall'); if (all) all.onchange = () => $$('#tracks tbody input[type=checkbox]').forEach(c => { c.checked = all.checked; });

  const filter = $('#indexfilter');
  if (filter) filter.oninput = () => {
    const q = filter.value.trim().toLowerCase();
    $$('#bigindex section').forEach(sec => {
      let any = false;
      $$('a', sec).forEach(a => { const show = !q || a.textContent.toLowerCase().includes(q); a.hidden = !show; any ||= show; });
      sec.hidden = !any;
    });
  };

  // Chart geometry from data-* (CSP forbids inline style attributes; script-set styles are fine).
  $$('.chart .bars[data-n]').forEach(el => { el.style.gridTemplateColumns = `repeat(${+el.dataset.n}, 1fr)`; });
  $$('.chart .bar span[data-h]').forEach(el => { el.style.height = `${+el.dataset.h}%`; });

  // #t3 anchors highlight a track row.
  const m = location.hash.match(/^#t(\d+)$/);
  if (m) { const tr = $(`#t${m[1]}`); if (tr) { tr.scrollIntoView({ block: 'center' }); tr.classList.add('flash'); setTimeout(() => tr.classList.remove('flash'), 1500); } }
  markCurrent();
}

// ---------------------------------------------------------- playlists ---
const plId = () => $('#main [data-playlist]')?.dataset.playlist;
const rowIds = () => $$('#tracks tbody tr').map(tr => +tr.dataset.id);
function savePlaylistOrder(ids) { return postJson(`/playlist/${plId()}/set`, { tracks: ids }).then(() => go(location.pathname, false)); }
async function addToPlaylist(ids) {
  const dlg = $('#pldialog'); if (!dlg) return;
  const lists = (await (await fetch('/playlists.json')).json()).filter(p => p.mine);
  const box = $('#pllist'); box.textContent = '';
  for (const p of lists) {
    const btn = document.createElement('button'); btn.type = 'button'; btn.textContent = p.name;
    btn.onclick = () => postJson(`/playlist/${p.id}/add`, { tracks: ids }).then(() => { dlg.close(); toast(`Added ${ids.length} song${ids.length === 1 ? '' : 's'} to “${p.name}”`); });
    box.append(btn);
  }
  if (!lists.length) box.textContent = 'No playlists yet.';
  $('#plcreate').onclick = ev => { ev.preventDefault(); const n = $('#plnew').value.trim(); if (!n) return;
    postJson('/playlists/new', { name: n, visibility: $('#plshared').checked ? 'shared' : 'private', tracks: ids }).then(j => { dlg.close(); toast(`Created “${n}”`); }); };
  dlg.showModal();
}
function initDrag() {
  const tb = $('#tracks[data-editable] tbody'); if (!tb) return;
  let dragged = null;
  tb.addEventListener('dragstart', e => { dragged = e.target.closest('tr'); e.dataTransfer.effectAllowed = 'move'; });
  tb.addEventListener('dragover', e => { e.preventDefault(); const tr = e.target.closest('tr'); if (tr && tr !== dragged) { const r = tr.getBoundingClientRect(); tr.parentNode.insertBefore(dragged, e.clientY > r.top + r.height / 2 ? tr.nextSibling : tr); } });
  tb.addEventListener('drop', e => { e.preventDefault(); savePlaylistOrder(rowIds()); });
}
// Share links: pick an expiry, create, copy.
function shareDialog() {
  const head = $('#main [data-share-kind]'); if (!head) return;
  let dlg = $('#sharedialog');
  if (!dlg) {
    dlg = document.createElement('dialog'); dlg.id = 'sharedialog'; dlg.className = 'pldialog';
    dlg.innerHTML = `<form method="dialog"><h2>Share link</h2>
      <p class="hint">Anyone with the link can listen, no account needed. Plays count against your limits.</p>
      <label>Link works for <select id="sharedays"><option value="1">1 day</option><option value="7">1 week</option><option value="30" selected>1 month</option><option value="365">1 year</option><option value="0">Ever (until revoked)</option></select></label>
      <div id="shareout" hidden><input id="shareurl" readonly aria-label="Share link"><p class="hint">Manage links in Settings → Shares.</p></div>
      <menu><button value="cancel">Close</button><button id="sharecreate" value="create">Create link</button><button id="sharecopy" value="copy" hidden>Copy</button></menu></form>`;
    document.body.append(dlg);
  }
  $('#shareout', dlg).hidden = true; $('#sharecopy', dlg).hidden = true; $('#sharecreate', dlg).hidden = false;
  $('#sharecreate', dlg).onclick = ev => {
    ev.preventDefault();
    postJson('/shares/new', { kind: head.dataset.shareKind, id: +head.dataset.shareId, days: +$('#sharedays', dlg).value }).then(j => {
      if (!j.url) { toast(j.error || 'Could not create the link'); return; }
      $('#shareurl', dlg).value = j.url; $('#shareout', dlg).hidden = false;
      $('#sharecreate', dlg).hidden = true; $('#sharecopy', dlg).hidden = false; $('#shareurl', dlg).select();
    });
  };
  $('#sharecopy', dlg).onclick = ev => {
    ev.preventDefault();
    const u = $('#shareurl', dlg).value;
    (navigator.clipboard ? navigator.clipboard.writeText(u) : Promise.reject()).then(() => toast('Link copied'), () => { $('#shareurl', dlg).select(); document.execCommand('copy'); toast('Link copied'); });
  };
  dlg.showModal();
}
function toast(msg) { const t = document.createElement('div'); t.className = 'toast'; t.textContent = msg; document.body.append(t); setTimeout(() => t.remove(), 2500); }

// ------------------------------------------------- in-app navigation ---
// Playback only stops on pause, closing the tab or logging out: every
// page, Settings included, loads into the main pane, and forms there are sent in place.
const FULL_PAGE = /^\/(login|logout|rest|assets|cover|stream|player|playlists\.json|share|library|settings\/health\.csv)(\/|$)/;
function showPartial(r, html, u, push) {
  const main = $('#main');
  main.innerHTML = html;
  main.dataset.nav = r.headers.get('X-Page-Nav') || '';
  document.title = decodeURIComponent(r.headers.get('X-Page-Title') || 'Lossless and Found');
  applyLook(r.headers.get('X-Look'));
  const theme = r.headers.get('X-Theme'); if (theme) document.documentElement.dataset.theme = theme;
  if (push) history.pushState(null, '', u.pathname + u.search + u.hash);
  if (!u.hash) main.scrollTop = 0;
  initPage();
}
// Looks (Settings > Personal): every look's stylesheets are linked, only the current one's apply,
// so changing it never reloads the page or stops the music.
const look = () => document.documentElement.dataset.look || 'classic';
function applyLook(l) {
  if (!l || l === look()) return;
  document.documentElement.dataset.look = l;
  $$('link[data-looks]').forEach(el => { el.media = el.dataset.looks.split(' ').includes(l) ? 'all' : 'not all'; });
  document.body.classList.remove('mobileleft');
}
// Album pages: the cover's main colour, for the Sleeve look. Moved away from mid tones, so
// black or white text on it is always readable.
function sleeveColour() {
  const main = $('#main'), img = $('.albumpage .bigcover', main);
  main.classList.remove('sleeved', 'on-dark', 'on-light');
  if (!img) return;
  const apply = () => {
    if (!img.isConnected || !img.naturalWidth) return;
    const c = document.createElement('canvas'); c.width = c.height = 24;
    const x = c.getContext('2d', { willReadFrequently: true }); x.drawImage(img, 0, 0, 24, 24);
    const d = x.getImageData(0, 0, 24, 24).data, bins = {};
    for (let i = 0; i < d.length; i += 4) { const b = (bins[[d[i] >> 5, d[i + 1] >> 5, d[i + 2] >> 5]] ??= [0, 0, 0, 0]); b[0]++; b[1] += d[i]; b[2] += d[i + 1]; b[3] += d[i + 2]; }
    const top = Object.values(bins).sort((a, b) => b[0] - a[0])[0];
    let rgb = top.slice(1).map(v => v / top[0]);
    const lum = c => { const f = c.map(v => { v /= 255; return v <= .03928 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4; }); return .2126 * f[0] + .7152 * f[1] + .0722 * f[2]; };
    const dark = lum(rgb) < .2;
    for (let i = 0; i < 40 && (dark ? lum(rgb) > .11 : lum(rgb) < .38); i++) rgb = rgb.map(v => dark ? v * .95 : v + (255 - v) * .06);
    main.style.setProperty('--sleeve', `rgb(${rgb.map(Math.round).join(' ')})`);
    main.classList.add('sleeved', dark ? 'on-dark' : 'on-light');
  };
  if (img.complete) apply(); else img.addEventListener('load', apply, { once: true });
}
async function go(url, push = true) {
  const u = new URL(url, location.href);
  if (u.origin !== location.origin || FULL_PAGE.test(u.pathname)) { location.href = u.href; return; }
  const main = $('#main');
  main.classList.add('loading');
  try {
    const r = await fetch(u.pathname + u.search, { headers: { 'X-Partial': '1' }, credentials: 'same-origin' });
    if (r.headers.get('X-Redirect')) { location.href = r.headers.get('X-Redirect'); return; }
    if (r.redirected && !new URL(r.url).pathname.startsWith('/login')) { history.replaceState(null, '', new URL(r.url).pathname); }
    if (r.url && new URL(r.url).pathname.startsWith('/login')) { location.href = '/login'; return; }
    showPartial(r, await r.text(), u, push);
  } catch (e) { location.href = u.href; }
  finally { main.classList.remove('loading'); }
}
// Forms in the main pane (settings, users, devices, shares…): sent with fetch, the answer shown
// in the pane. Forms outside it (log out) still navigate, which is the point.
document.addEventListener('submit', async e => {
  const f = e.target;
  if (e.defaultPrevented || !f.closest('#main') || f.target) return;
  const action = new URL(e.submitter?.getAttribute('formaction') || f.getAttribute('action') || location.pathname, location.href);
  if (action.origin !== location.origin || FULL_PAGE.test(action.pathname)) return;
  e.preventDefault();
  const data = new FormData(f, e.submitter);
  if ((f.getAttribute('method') || 'get').toLowerCase() !== 'post') {
    for (const [k, v] of data) action.searchParams.append(k, v);
    return go(action.href);
  }
  const main = $('#main');
  main.classList.add('loading');
  try {
    const r = await fetch(action.pathname, { method: 'POST', body: data, headers: { 'X-Partial': '1' }, credentials: 'same-origin' });
    if (r.headers.get('X-Redirect')) { location.href = r.headers.get('X-Redirect'); return; }
    const end = new URL(r.url || action.href);
    if (end.pathname.startsWith('/login')) { location.href = '/login'; return; }
    if (!(r.headers.get('Content-Type') || '').includes('text/html')) { go(location.pathname, false); return; }
    showPartial(r, await r.text(), end, end.pathname !== location.pathname);
    refreshSidebar();   // e.g. the sidebar index setting, or libraries granted to yourself
  } catch (err) { f.submit(); }
  finally { main.classList.remove('loading'); }
});
// Library switcher and Browse folders / artists: change the setting, redraw the left column
// in place and navigate in-app, so whatever is playing keeps playing.
async function refreshSidebar() {
  try { const r = await fetch('/sidebar', { credentials: 'same-origin' }); if (r.ok) $('#sidebar').innerHTML = await r.text(); } catch {}
}
document.addEventListener('click', e => {
  const sw = e.target.closest('.libswitch button[formaction]');
  const a = e.target.closest('a[data-sidebar]');
  if ((!sw && !a) || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey) return;
  e.preventDefault(); e.stopImmediatePropagation();
  const change = sw ? post(sw.getAttribute('formaction')) : post(`/sidebar/${a.dataset.sidebar}`);
  change.then(refreshSidebar).then(() => go(sw ? '/' : a.href));
}, true);
document.addEventListener('click', e => {
  const a = e.target.closest('a[href]');
  if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || a.target) return;
  const href = a.getAttribute('href');
  if (href.startsWith('#') || !a.protocol.startsWith('http')) return;   // in-page jumps (index letters), other apps (otpauth:)
  e.preventDefault();
  go(a.href);
});
window.addEventListener('popstate', () => go(location.href, false));
$('#searchform').onsubmit = e => { e.preventDefault(); const q = e.target.q.value.trim(); if (q) go('/search/' + encodeURIComponent(q)); };

// Left column toggle (≡), remembered per browser.
const applyLeft = () => { const hide = store.get('hideLeft', false); document.body.classList.toggle('noleft', hide); document.body.classList.toggle('showleft', !hide); };
const narrow = () => look() === 'sleeve' || window.matchMedia('(max-width: 900px)').matches;   // the left column is a slide-over menu
// Sleeve, on a wide window: the menu can be pinned so it stays beside the page.
const canPin = () => look() === 'sleeve' && !window.matchMedia('(max-width: 900px)').matches;
const applyPin = () => { const on = store.get('pinLeft', false); document.body.classList.toggle('pinleft', on); $('#pin').setAttribute('aria-pressed', on); };
const setPin = on => { store.set('pinLeft', on); applyPin(); document.body.classList.remove('mobileleft'); if (!on) $('#burger').focus(); };
$('#pin').onclick = () => setPin(!store.get('pinLeft', false));
applyPin();
$('#burger').onclick = () => {
  if (canPin() && store.get('pinLeft', false)) { setPin(false); return; }
  if (narrow()) { document.body.classList.toggle('mobileleft'); return; }   // phone: slide-over menu
  store.set('hideLeft', !store.get('hideLeft', false)); applyLeft();
};
// Phone: picking something in the slide-over menu closes it.
$('#left').addEventListener('click', e => { if (narrow() && e.target.closest('a[href]:not([href^="#"])')) document.body.classList.remove('mobileleft'); });
// Shelf on a phone shows the main menu inside the slide-over.
$('.topnav').addEventListener('click', e => { if (narrow() && e.target.closest('a')) document.body.classList.remove('mobileleft'); });
applyLeft();

// Now playing panel (right): everyone's current tracks, refreshed every 20 s.
const applyRight = () => { const on = store.get('showRight', true); document.body.classList.toggle('withright', on); $('#pright').classList.toggle('on', on); };
$('#pright').onclick = () => { store.set('showRight', !store.get('showRight', true)); applyRight(); refreshNowPlaying(); };
$('#rclose').onclick = () => { store.set('showRight', false); applyRight(); };
async function refreshNowPlaying() {
  if (!store.get('showRight', true) || document.hidden) return;
  try {
    const list = await (await fetch('/playing.json', { credentials: 'same-origin' })).json();
    const box = $('#nplist'); box.textContent = '';
    if (!list.length) { const p = document.createElement('p'); p.className = 'hint'; p.textContent = 'Nobody is playing anything.'; box.append(p); return; }
    for (const n of list) {
      const a = document.createElement('a'); a.className = 'npitem'; a.href = n.url;
      const img = n.cover ? Object.assign(document.createElement('img'), { src: n.cover, alt: '' }) : Object.assign(document.createElement('span'), { className: 'ph' });
      const txt = document.createElement('span');
      const who = Object.assign(document.createElement('span'), { className: 'who', textContent: `${n.user}${n.ago ? ` · ${n.ago} min ago` : ''}` });
      const t = Object.assign(document.createElement('span'), { className: 't', textContent: n.title });
      const s = Object.assign(document.createElement('span'), { className: 's', textContent: [n.artist, n.album].filter(Boolean).join(' — ') });
      txt.append(who, document.createElement('br'), t, document.createElement('br'), s);
      a.append(img, txt); box.append(a);
    }
  } catch {}
}
applyRight(); refreshNowPlaying(); setInterval(refreshNowPlaying, 20000);
player.addEventListener('trackchange', () => setTimeout(refreshNowPlaying, 1500));

// Keyboard shortcuts (Subsonic's Mousetrap set).
let g = false;
document.addEventListener('keydown', e => {
  if (e.target.closest('input, textarea, select') || e.metaKey || e.ctrlKey || e.altKey) return;
  const k = e.key;
  if (g) { g = false; const to = { h: '/', i: '/index', p: '/playing', s: '/starred', l: '/playlists', t: '/stats' }[k]; if (to) go(to); return; }
  if (k === 'g') { g = true; setTimeout(() => { g = false; }, 1000); return; }
  if (k === ' ') { e.preventDefault(); if (queue.length) player.toggle(); }
  else if (k === 'ArrowRight') player.next();
  else if (k === 'ArrowLeft') player.prev();
  else if (k === 'q') toggleQueue();
  else if (k === '/') { e.preventDefault(); $('#searchform input').focus(); }
});

initPage();
restoreQueue();
