// Gapless proof: play fixture tracks through the engine, record, analyse.
import { createPlayer } from '../../js/player/index.js';

const out = document.getElementById('out');
const log = (s) => { out.textContent += s + '\n'; };

async function run(q) {
  const p = new URLSearchParams(q);
  const fmt = p.get('fmt') || 'flac';
  out.textContent = `Running ${q}\n`;
  const man = await (await fetch('fixtures/manifest.json')).json();
  let rec, ctxRef;
  const player = createPlayer({
    urlFor: (t) => `fixtures/${t.file}`,
    chunkBytes: +(p.get('chunk') || 65536),     // small, so tracks span many chunks
    contextRate: p.get('rate') ? +p.get('rate') : undefined,
    noWebCodecs: p.get('nowc') === '1',
    mediaSession: false,
    output: (ctx) => {
      ctxRef = ctx;
      const g = ctx.createGain();
      ctx.audioWorklet.addModule('recorder.js').then(() => {
        rec = new AudioWorkletNode(ctx, 'recorder', { numberOfInputs: 1, outputChannelCount: [2] });
        g.connect(rec); rec.connect(ctx.destination);
      });
      return g;
    },
  });
  const kinds = [];
  player.addEventListener('decoder', (e) => kinds.push(e.detail.kind));
  player.addEventListener('error', (e) => log(`error on track ${e.detail.index}: ${e.detail.error} -> ${e.detail.fallback}`));
  const ended = new Promise((res) => player.addEventListener('ended', res, { once: true }));
  const tracks = man.lengths.map((n, i) => ({ id: i + 1, file: `t${i + 1}.${fmt}`, format: fmt, duration: n / man.rate, sampleRate: man.rate, title: `t${i + 1}` }));
  player.load(tracks, 0);
  const t0 = performance.now();
  await Promise.race([ended, new Promise((r) => setTimeout(r, 60000))]);
  await new Promise((r) => setTimeout(r, 300));
  const data = await new Promise((res) => { rec.port.onmessage = (e) => res(e.data); rec.port.postMessage('dump'); });
  player.destroy();
  const join = (a) => { const n = a.reduce((s, x) => s + x.length, 0), o = new Float64Array(n); let k = 0; for (const x of a) { o.set(x, k); k += x.length; } return o; };
  const result = analyse(join(data.l), join(data.r), ctxRef.sampleRate, man, fmt);
  result.decoders = kinds; result.wallSeconds = +((performance.now() - t0) / 1000).toFixed(1); result.query = q;
  log(JSON.stringify(result, null, 1));
  out.className = result.pass ? 'pass' : 'fail';
  window.__result = result;
}

// Least-squares phase of a cosine at w over x[a..b), with n absolute.
function phase(x, a, b, w) {
  let cc = 0, ss = 0, cs = 0, xc = 0, xs = 0;
  for (let n = a; n < b; n++) { const c = Math.cos(w * n), s = Math.sin(w * n); cc += c * c; ss += s * s; cs += c * s; xc += x[n] * c; xs += x[n] * s; }
  const det = cc * ss - cs * cs, A = (xc * ss - xs * cs) / det, B = (xs * cc - xc * cs) / det;
  return { phi: Math.atan2(-B, A), amp: Math.hypot(A, B) };
}

function analyse(L, R, rate, man, fmt) {
  const ratio = rate / man.rate;
  let s0 = 0; while (s0 < L.length && Math.abs(L[s0]) < 1e-3) s0++;
  let s1 = L.length - 1; while (s1 > s0 && Math.max(Math.abs(L[s1]), Math.abs(R[s1])) < 1e-3) s1--;
  const expected = man.lengths.reduce((a, b) => a + b, 0) * ratio;
  const resid = (x, w) => { const k = 2 * Math.cos(w), r = new Float64Array(x.length); for (let n = 1; n < x.length - 1; n++) r[n] = Math.abs(x[n + 1] - k * x[n] + x[n - 1]); return r; };
  const wL = (2 * Math.PI * 997) / rate, wR = (2 * Math.PI * 1499) / rate;
  const rL = resid(L, wL);
  const W = 4096, G = 64, boundaries = [];
  let cum = 0, worstBase = 0;
  const peak = (a, b) => { let m = 0; for (let n = a; n < b; n++) m = Math.max(m, rL[n]); return m; };
  for (let k = 0; k < man.lengths.length; k++) {
    const st = s0 + Math.round(cum * ratio), en = s0 + Math.round((cum + man.lengths[k]) * ratio);
    worstBase = Math.max(worstBase, peak(st + 2048, en - 2048)); // mid-track baseline
    cum += man.lengths[k];
    if (k === man.lengths.length - 1) break;
    const b = en, off = (w, x) => {
      const p1 = phase(x, b - G - W, b - G, w), p2 = phase(x, b + G, b + G + W, w);
      let d = p2.phi - p1.phi; while (d > Math.PI) d -= 2 * Math.PI; while (d < -Math.PI) d += 2 * Math.PI;
      return { samples: +(-d / w).toFixed(3), amp: +p2.amp.toFixed(4) };
    };
    const oL = off(wL, L), oR = off(wR, R);
    boundaries.push({ at: b - s0, offsetL: oL.samples, offsetR: oR.samples, ampAfter: oL.amp, residualPeak: +peak(b - G, b + G).toExponential(2) });
  }
  // FLAC is lossless, so a boundary must look like the middle of a track.
  // MP3 encodes each track's edges on their own (LAME starts cold), so ffmpeg's
  // own gapless decode of the fixtures already has a residual of ~0.09 at the
  // t2/t3 join; there the test is exact length and phase, and nothing gap-sized
  // (a run of zeros gives ~0.5).
  const lossless = fmt !== 'mp3';
  const tolOff = lossless ? 0.01 : 0.5, tolRes = lossless ? Math.max(worstBase * 2, 1e-4) : 0.25;
  const pass = Math.abs(s1 + 1 - s0 - expected) <= 2 && boundaries.every((b) =>
    Math.abs(b.offsetL) <= tolOff && Math.abs(b.offsetR) <= tolOff && b.residualPeak <= tolRes);
  return {
    pass, contextRate: rate, recordedFrames: s1 + 1 - s0, expectedFrames: expected,
    baselineResidualPeak: +worstBase.toExponential(2), boundaries,
  };
}

document.querySelectorAll('button[data-q]').forEach((b) => b.addEventListener('click', () => run(b.dataset.q)));
const auto = new URLSearchParams(location.search);
if (auto.get('fmt')) run(location.search.slice(1));
