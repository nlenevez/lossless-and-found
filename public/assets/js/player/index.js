// Lossless and Found player engine.
//
// Web Audio path: sources.js decodes each track in order, resampler.js
// matches the context rate when needed, and worklet.js plays the PCM back
// to back. The next track is decoded into the same output queue while the
// current one is still playing, so transitions are sample-exact.
// Anything the engine can't decode plays through a plain <audio> element.

// ?v= on every engine module: iOS Safari reused a cached sources.js under a new index.js
// despite no-cache. Bump V here AND the index.js import in app.js together.
import { openSource } from './sources.js?v=20261222';
import { Resampler } from './resampler.js?v=20261222';

const GAPLESS = new Set(['flac', 'mp3', 'wav', 'm4a', 'aac', 'alac']);
const here = (f) => new URL(f, import.meta.url).href;

export class Player extends EventTarget {
  constructor(opts) {
    super();
    this.o = {
      bufferSeconds: 20,           // decoded audio kept ahead of the play head
      chunkBytes: 1 << 20,         // HTTP Range request size
      budgetBytes: 300e6,          // cap for whole-file decodes (M4A, MP3 without WebCodecs)
      mode: 'auto',                // 'auto' | 'webaudio' | 'element'
      mediaSession: true,
      repeat: 'off',               // 'off' | 'all' | 'one'
      workletUrl: here('worklet.js?v=20261222'),
      silenceUrl: here('silence.wav'),
      ...opts,
    };
    if (typeof this.o.urlFor !== 'function') throw new Error('urlFor(track, startSeconds) is required');
    this.queue = [];
    this.cur = { index: -1, offset: 0, frame: 0 }; // what is audible now
    this.paused = true;
    this.gen = 0;
    this.marks = new Map();
    this.markSeq = 0;
    this.played = 0; this.buffered = 0; this.posted = 0;
    this.vol = 1;
    let used = 0;
    const budget = this.o.budgetBytes;
    this.budget = { free: () => budget - used, take: (n) => { used += n; }, give: (n) => { used -= n; } };
    this.el = new Audio(); this.el.preload = 'auto';
    this.el.addEventListener('ended', () => this.engine === 'element' && this.advance());
    this.el.addEventListener('timeupdate', () => this.engine === 'element' && this.tick());
    this.el.addEventListener('error', () => this.engine === 'element' && this.elementError());
    this.engine = null; // 'webaudio' | 'element' for the current track
    this.speed = 1;     // playback rate; anything but 1 plays through <audio> (pitch kept)
    this.elRoute = null; // { src, gain, stretch }: <audio> routed through Web Audio for speed changes
    if (this.o.mediaSession) this.hookMediaSession();
  }

  // ------------------------------------------------------------ public API

  get index() { return this.cur.index; }
  get track() { return this.queue[this.cur.index] || null; }
  get duration() { return this.durationOf(this.cur.index); }
  get currentTime() {
    if (this.engine === 'element') return (this.elStartsAt || 0) + (this.el.currentTime || 0);
    if (!this.ctx || this.cur.frame === null) return this.cur.offset;
    return this.cur.offset + Math.max(0, this.played - this.cur.frame) / this.ctx.sampleRate;
  }
  // Playback speed, 0.5–1.5, pitch preserved. Web Audio can't change speed
  // without changing pitch, so any speed but 1 plays through the <audio> element, whose
  // preservesPitch time-stretch the browser does; back at 1 the gapless engine resumes.
  get rate() { return this.speed; }
  set rate(r) {
    r = Math.min(1.5, Math.max(0.5, Math.round((+r || 1) * 100) / 100));
    this.speed = r;
    this.el.defaultPlaybackRate = r; this.el.playbackRate = r;
    this.routeElement();
    const i = this.cur.index;
    if (i >= 0 && this.queue[i]) {
      const el = this.wantsElement(this.queue[i]);
      if ((el && this.engine === 'webaudio') || (!el && this.engine === 'element')) this.jump(i, this.currentTime);
    }
    this.positionState();
  }
  // The browser's own preservesPitch is made for speech and sounds distorted on music.
  // So at a changed speed the <audio> plays at that speed with its pitch moving,
  // and Signalsmith Stretch (vendor/, MIT) shifts the pitch back by -12·log2(speed) semitones.
  // If it can't load (old browser, no WASM), the browser's preservesPitch is the fallback.
  async routeElement() {
    const want = this.speed !== 1;
    if (!want && !this.elRoute) return;
    this.ensureContext();
    if (!this.ctx) return;
    try {
      if (!this.elRoute) {
        const src = this.ctx.createMediaElementSource(this.el);
        const gain = this.ctx.createGain();
        gain.connect(this.ctx.destination);
        this.elRoute = { src, gain, stretch: null, loading: null };
        this.el.volume = 1; gain.gain.value = this.vol;   // volume on the gain from now on
        src.connect(gain);
      }
      const R = this.elRoute;
      if (want && !R.stretch) {
        R.loading ??= (async () => {
          const mod = await import('/assets/js/vendor/signalsmith-stretch-1.3.2.js');
          const Stretch = mod.default;
          Stretch.moduleUrl = '/assets/js/vendor/signalsmith-stretch-1.3.2.js';   // CSP: no blob: worklets
          R.stretch = await Stretch(this.ctx);
          R.stretch.connect(R.gain);
        })();
        await R.loading;
      }
      R.src.disconnect();
      if (this.speed !== 1 && R.stretch) {
        this.el.preservesPitch = false; this.el.webkitPreservesPitch = false;
        R.src.connect(R.stretch);
        R.stretch.schedule({ active: true, semitones: -12 * Math.log2(this.speed) });
        this.stretchMode = 'signalsmith';
      } else {
        R.stretch?.schedule({ active: false });
        this.el.preservesPitch = true; this.el.webkitPreservesPitch = true;
        R.src.connect(R.gain);
        this.stretchMode = this.speed !== 1 ? 'browser' : null;
      }
      this.emit('ratechange', { rate: this.speed, stretch: this.stretchMode });
      if (!this.paused) this.ctx.resume();
    } catch (e) {
      // Fallback: the browser's own time-stretch.
      if (this.elRoute) { try { this.elRoute.src.disconnect(); this.elRoute.src.connect(this.elRoute.gain); } catch { /* ignore */ } }
      this.el.preservesPitch = true; this.el.webkitPreservesPitch = true;
      this.stretchMode = 'browser';
      this.emit('error', { index: this.cur.index, track: this.track, error: e, fallback: 'preservesPitch' });
      this.emit('ratechange', { rate: this.speed, stretch: this.stretchMode });
    }
  }
  get volume() { return this.vol; }
  set volume(v) {
    this.vol = Math.max(0, Math.min(1, v));
    if (this.gain) this.gain.gain.value = this.vol;
    if (this.elRoute) this.elRoute.gain.gain.value = this.vol;
    else this.el.volume = this.vol; // ignored on iOS (hardware volume only)
    this.emit('volumechange', { volume: this.vol });
  }
  set repeat(r) { this.o.repeat = r; this.requeue(); }
  get repeat() { return this.o.repeat; }

  // Replace the queue and start at `index`.
  load(tracks, index = 0, { play = true, time = 0 } = {}) {
    this.queue = tracks.slice();
    this.cur = { index: -1, offset: 0, frame: null };
    if (play) this.play(index); // inside the user gesture, before anything async
    this.jump(index, time);
    this.emit('queuechange', { queue: this.queue });
  }

  // Change the queue without interrupting the current track. `index` is
  // where the playing track now sits. Anything already decoded past the
  // current track is dropped and re-decoded from the new next track.
  setQueue(tracks, index) {
    this.queue = tracks.slice();
    this.cur.index = index;
    for (const m of this.marks.values()) if (m.current) m.index = index;
    const later = [...this.marks.values()].some((m) => m.newTrack && !m.reached);
    if (this.feed && !later) this.feed.index = index; // still decoding the current track
    this.requeue();
    this.emit('queuechange', { queue: this.queue });
  }

  play(_starting) {
    if (this.queue.length === 0) return;
    this.paused = false;
    if (this.engine === 'element') {
      if (this.elRoute) this.ctx?.resume();   // <audio> is routed through Web Audio (speed)
      this.el.play().catch((e) => this.emit('error', { index: this.cur.index, track: this.track, error: e }));
    }
    else {
      this.ensureContext();
      if (this.ctx) { this.ctx.resume(); this.node?.port.postMessage({ t: 'play' }); }
      this.keepAlive(true);
    }
    if (this.cur.index < 0 && _starting === undefined) this.jump(0, 0);
    this.emit('play');
    this.positionState();
  }

  pause() {
    this.paused = true;
    this.el.pause();
    this.keepAlive(false);
    if (this.node) {
      this.node.port.postMessage({ t: 'pause' });
      clearTimeout(this.suspendTimer); // suspend after the fade-out
      this.suspendTimer = setTimeout(() => this.paused && this.ctx.suspend(), 60);
    }
    this.emit('pause');
    this.positionState();
  }

  toggle() { if (this.paused) this.play(); else this.pause(); }
  next() { const i = this.nextIndex(this.cur.index, true); if (i !== null) this.jump(i, 0); }
  prev() {
    if (this.currentTime > 3) return this.seek(0);
    const i = this.cur.index > 0 ? this.cur.index - 1 : (this.o.repeat === 'all' ? this.queue.length - 1 : 0);
    this.jump(i, 0);
  }
  playIndex(i, time = 0) { this.play(i); this.jump(i, time); }

  // Seek within the current track; past its end carries into the next ones.
  seek(t) {
    let i = this.cur.index;
    t = Math.max(0, t);
    // <audio> playing an original file (e.g. at a changed speed): move within it, no reload.
    const d0 = this.durationOf(i);
    if (this.engine === 'element' && !(this.elStartsAt > 0) && this.el.src && (!d0 || t < d0)) {
      this.el.currentTime = t;
      this.emit('timeupdate', { currentTime: t, duration: this.duration });
      return;
    }
    for (;;) {
      const d = this.durationOf(i);
      const n = this.nextIndex(i, true);
      if (!d || t < d || n === null) break;
      t -= d; i = n;
    }
    this.jump(i, t);
  }

  destroy() {
    this.gen++;
    this.feed?.src?.close();
    this.el.pause(); this.el.removeAttribute('src');
    this.keepAlive(false);
    this.ctx?.close();
  }

  // ------------------------------------------------------------ internals

  emit(type, detail = {}) { this.dispatchEvent(new CustomEvent(type, { detail })); }

  durationOf(i) {
    const t = this.queue[i];
    if (!t) return 0;
    if (this.feed?.index === i && this.feed.src?.length) return this.feed.src.length / this.feed.src.rate;
    return this.lengths?.get(t) || t.duration || 0;
  }

  nextIndex(i, manual = false) {
    if (this.o.repeat === 'one' && !manual) return i;
    if (i + 1 < this.queue.length) return i + 1;
    return this.o.repeat === 'all' && this.queue.length ? 0 : null;
  }

  urlFor(track, t) {
    const u = this.o.urlFor(track, t);
    return typeof u === 'string' ? { url: u, startsAt: 0 } : { startsAt: 0, ...u };
  }

  // Create the AudioContext synchronously (Safari wants it in the gesture).
  ensureContext() {
    if (this.ctx || this.o.mode === 'element' || typeof AudioContext === 'undefined') return;
    const first = this.queue[Math.max(0, this.cur.index)];
    const rate = this.o.contextRate || first?.sampleRate;
    try { this.ctx = new AudioContext({ latencyHint: 'playback', ...(rate ? { sampleRate: rate } : {}) }); }
    catch { this.ctx = new AudioContext({ latencyHint: 'playback' }); }
    if (!this.ctx.audioWorklet) { this.ctx.close(); this.ctx = null; this.o.mode = 'element'; return; }
    if (navigator.audioSession) try { navigator.audioSession.type = 'playback'; } catch { /* older Safari */ }
    this.gain = this.ctx.createGain(); this.gain.gain.value = this.vol;
    this.gain.connect(this.o.output ? this.o.output(this.ctx) : this.ctx.destination);
    this.ctx.onstatechange = () => { // iOS interruptions (calls, Siri) suspend us
      if (this.ctx.state !== 'running' && !this.paused && this.engine === 'webaudio') this.pause();
    };
    this.ready = this.ctx.audioWorklet.addModule(this.o.workletUrl).then(() => {
      this.node = new AudioWorkletNode(this.ctx, 'laf-output', { numberOfInputs: 0, outputChannelCount: [2] });
      this.node.connect(this.gain);
      this.node.port.onmessage = (e) => this.onWorklet(e.data);
      if (!this.paused) this.node.port.postMessage({ t: 'play' });
    });
  }

  keepAlive(on) {
    // A silent looping <audio> makes the page a media session in every
    // browser (Web Audio alone doesn't get media keys or lock-screen controls).
    if (!this.o.mediaSession || this.o.mode === 'element') return;
    if (!this.keep) { this.keep = new Audio(this.o.silenceUrl); this.keep.loop = true; }
    if (on) this.keep.play().catch(() => {}); else this.keep.pause();
  }

  wantsElement(track) {
    if (this.o.mode === 'element' || !this.ctx || this.speed !== 1) return true;
    if (track.format && !GAPLESS.has(String(track.format).toLowerCase())) return true;
    return this.urlFor(track, 0).startsAt !== 0; // transcoded stream
  }

  // Stop everything and start track i at time t.
  async jump(i, t) {
    if (!this.queue[i]) return;
    const gen = ++this.gen;
    this.feed?.src?.close(); this.feed = null; this.rs = null;
    this.marks.clear(); this.posted = 0; this.buffered = 0; this.played = 0; this.endPosted = false;
    const changed = i !== this.cur.index;
    this.cur = { index: i, offset: t, frame: null };
    if (changed) this.trackChanged();
    this.emit('timeupdate', { currentTime: t, duration: this.duration });
    this.ensureContext();
    if (this.wantsElement(this.queue[i])) { this.flush(); return this.playElement(i, t); }
    this.stopElement();
    if (this.ready) await this.ready;
    if (gen !== this.gen) return;
    this.flush();
    this.engine = 'webaudio';
    if (!this.paused) { this.ctx.resume(); this.node.port.postMessage({ t: 'play' }); this.keepAlive(true); }
    await this.startFeed(i, t, gen, true);
    this.pump(gen);
  }

  // Open track i at t and queue a mark so we know when it becomes audible.
  async startFeed(i, t, gen, fromJump = false) {
    const track = this.queue[i];
    let src = null;
    if (!this.wantsElement(track)) {
      try {
        src = await openSource(this.urlFor(track, 0).url, {
          chunkBytes: this.o.chunkBytes, ctxRate: this.ctx.sampleRate, budget: this.budget,
          duration: track.duration, gapless: track.gapless, noWebCodecs: this.o.noWebCodecs,
        });
        if (t > 0) await src.seek(Math.round(t * src.rate));
      } catch (e) {
        src?.close(); src = null;
        if (gen === this.gen) this.emit('error', { index: i, track, error: e, fallback: 'element' });
      }
    }
    if (gen !== this.gen) { src?.close(); return; }
    // Changing rate or channel count ends the old resampler's stream.
    const key = src && src.rate !== this.ctx.sampleRate ? `${src.rate}/${src.channels}` : null;
    if (this.rs && (this.rs.key !== key || fromJump)) { this.push(this.rs.r.process(null, true)); this.rs = null; }
    if (key && !this.rs) this.rs = { key, r: new Resampler(src.rate, this.ctx.sampleRate, src.channels) };
    if (src?.length) (this.lengths ||= new WeakMap()).set(track, src.length / src.rate);
    this.mark({ index: i, offset: t, element: !src, newTrack: true, fromJump });
    this.feed = src ? { index: i, src, offset: t, fed: 0 } : null;
    if (!src) this.node.port.postMessage({ t: 'end' }); // drain, then the mark hands over
    else this.emit('decoder', { index: i, kind: src.kind, rate: src.rate });
  }

  flush() {
    this.epoch = (this.epoch || 0) + 1;
    this.node?.port.postMessage({ t: 'flush', epoch: this.epoch });
  }

  mark(m) {
    const id = ++this.markSeq;
    this.marks.set(id, m);
    this.node.port.postMessage({ t: 'mark', id });
  }

  push(ch) {
    if (!ch[0].length) return;
    this.posted += ch[0].length;
    this.node.port.postMessage({ t: 'push', ch }, ch.map((a) => a.buffer).filter((b, k, all) => all.indexOf(b) === k));
  }

  // Keep bufferSeconds of audio queued in the worklet.
  async pump(gen) {
    if (this.pumping === gen) return;   // one per jump: a new song never waits for the old one's decoder
    this.pumping = gen;
    try {
      while (gen === this.gen && this.feed && this.buffered + this.posted < this.o.bufferSeconds * this.ctx.sampleRate) {
        const f = this.feed;
        let pcm;
        try { pcm = await f.src.read(); } catch (e) {
          if (gen !== this.gen) return;
          // Mid-track decode failure: play the rest through <audio>.
          const at = f.offset + f.fed / f.src.rate;
          f.src.close(); this.feed = null;
          this.emit('error', { index: f.index, track: this.queue[f.index], error: e, fallback: 'element' });
          this.mark({ index: f.index, offset: at, element: true });
          this.node.port.postMessage({ t: 'end' });
          return;
        }
        if (gen !== this.gen) return;
        if (pcm) {
          f.fed += pcm[0].length;
          // Copy views so the transfer doesn't detach a decoder's buffer.
          const ch = pcm.map((a) => (a.byteOffset || a.byteLength !== a.buffer.byteLength ? a.slice() : a));
          this.push(this.rs ? this.rs.r.process(ch) : ch);
          continue;
        }
        f.src.close();
        const n = this.nextIndex(f.index);
        if (n === null) {
          if (this.rs) { this.push(this.rs.r.process(null, true)); this.rs = null; }
          this.feed = null; this.endPosted = true;
          this.node.port.postMessage({ t: 'end' });
          return;
        }
        await this.startFeed(n, 0, gen);
      }
    } finally {
      if (this.pumping === gen) this.pumping = null;
    }
  }

  requeue() {
    // Drop decoded audio of later tracks and decode the (new) next track.
    if (this.engine !== 'webaudio' || !this.node) return;
    const later = [...this.marks].filter(([, m]) => m.newTrack && !m.reached);
    if (!later.length && !this.endPosted) return; // still decoding the current track
    const gen = ++this.gen;
    if (later.length) this.node.port.postMessage({ t: 'cut', id: later[0][0] });
    for (const [id] of later) this.marks.delete(id);
    this.feed?.src?.close(); this.feed = null;
    if (this.rs) { this.rs.r.reset(); }
    this.posted = 0;
    const n = this.nextIndex(this.cur.index);
    if (n === null) { this.endPosted = true; this.node.port.postMessage({ t: 'end' }); return; }
    this.endPosted = false;
    this.node.port.postMessage({ t: 'unend' });
    this.startFeed(n, 0, gen).then(() => this.pump(gen));
  }

  onWorklet(m) {
    if (m.epoch !== this.epoch) return; // from before the last flush
    if (m.t === 'pos') {
      this.played = m.played; this.buffered = m.buffered; this.posted = 0;
      if (this.buffering && m.buffered > 0) { this.buffering = false; this.emit('buffering', { buffering: false }); }
      this.pump(this.gen);
      this.tick();
    } else if (m.t === 'mark') {
      const mk = this.marks.get(m.id);
      if (!mk) return;
      for (const x of this.marks.values()) x.current = false;
      mk.reached = true; mk.current = true;
      this.cur = { index: mk.index, offset: mk.offset, frame: m.at };
      if (mk.newTrack && !mk.fromJump) this.trackChanged();
      if (mk.element) this.playElement(mk.index, mk.offset);
    } else if (m.t === 'underrun') {
      if (!this.buffering) { this.buffering = true; this.emit('buffering', { buffering: true }); }
    } else if (m.t === 'drained') {
      if (this.engine === 'webaudio' && !this.feed) { this.stopAtEnd(); }
    }
  }

  tick() {
    const now = performance.now();
    if (now - (this.lastTick || 0) < 250) return;
    this.lastTick = now;
    this.emit('timeupdate', { currentTime: this.currentTime, duration: this.duration });
    if (now - (this.lastPosState || 0) > 5000) this.positionState();
  }

  trackChanged() {
    const track = this.track;
    this.emit('trackchange', { index: this.cur.index, track });
    if (this.o.mediaSession && 'mediaSession' in navigator && track && typeof MediaMetadata !== 'undefined') {
      navigator.mediaSession.metadata = new MediaMetadata({
        title: track.title || '', artist: track.artist || '', album: track.album || '',
        artwork: track.artwork || (track.cover ? [{ src: track.cover }] : []),
      });
    }
    this.positionState();
  }

  // ------------------------------------------------------------ <audio> path

  playElement(i, t) {
    this.gen++; // stop any Web Audio feeding
    this.feed?.src?.close(); this.feed = null;
    if (this.node) { this.node.port.postMessage({ t: 'pause' }); this.node.port.postMessage({ t: 'flush' }); }
    this.keepAlive(false);
    this.engine = 'element';
    if (i !== this.cur.index) { this.cur = { index: i, offset: t, frame: null }; this.trackChanged(); }
    const { url, startsAt } = this.urlFor(this.queue[i], t);
    this.elStartsAt = startsAt;
    const kept = !(this.elRoute?.stretch && this.speed !== 1);   // Signalsmith restores the pitch instead
    this.el.preservesPitch = kept; this.el.webkitPreservesPitch = kept;
    this.el.defaultPlaybackRate = this.speed;
    this.el.src = url;
    this.el.playbackRate = this.speed;
    const skip = t - startsAt;
    if (skip > 0.05) this.el.addEventListener('loadedmetadata', () => { this.el.currentTime = skip; }, { once: true });
    if (this.elRoute) { this.elRoute.gain.gain.value = this.vol; this.ctx?.resume(); } else this.el.volume = this.vol;
    if (!this.paused) this.el.play().catch((e) => this.emit('error', { index: i, track: this.queue[i], error: e }));
  }

  stopElement() {
    if (this.engine !== 'element') return;
    this.el.pause(); this.el.removeAttribute('src'); this.el.load();
  }

  elementError() {
    const i = this.cur.index;
    this.emit('error', { index: i, track: this.track, error: this.el.error, fallback: 'skip' });
    this.advance();
  }

  advance() {
    const n = this.nextIndex(this.cur.index);
    if (n === null) return this.stopAtEnd();
    this.jump(n, 0);
  }

  stopAtEnd() {
    this.paused = true;
    this.keepAlive(false);
    if (this.node) { this.node.port.postMessage({ t: 'pause' }); this.ctx.suspend(); }
    this.positionState();
    this.emit('ended');
  }

  // ------------------------------------------------------------ Media Session

  hookMediaSession() {
    if (!('mediaSession' in navigator)) return;
    const ms = navigator.mediaSession;
    const set = (a, f) => { try { ms.setActionHandler(a, f); } catch { /* unsupported action */ } };
    set('play', () => this.play());
    set('pause', () => this.pause());
    set('stop', () => this.pause());
    set('previoustrack', () => this.prev());
    set('nexttrack', () => this.next());
    set('seekto', (d) => this.seek(d.seekTime));
    set('seekbackward', (d) => this.seek(this.currentTime - (d.seekOffset || 10)));
    set('seekforward', (d) => this.seek(this.currentTime + (d.seekOffset || 10)));
  }

  positionState() {
    if (!this.o.mediaSession || !('mediaSession' in navigator)) return;
    this.lastPosState = performance.now();
    navigator.mediaSession.playbackState = this.paused ? 'paused' : 'playing';
    const d = this.duration;
    if (d > 0 && navigator.mediaSession.setPositionState) {
      try { navigator.mediaSession.setPositionState({ duration: d, position: Math.min(d, this.currentTime), playbackRate: this.speed }); } catch { /* bad state */ }
    }
  }
}

export const createPlayer = (opts) => new Player(opts);
