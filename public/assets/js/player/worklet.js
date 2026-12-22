// Lossless and Found gapless output. Runs on the audio thread.
//
// The main thread pushes planar Float32 PCM blocks at the context rate and
// "mark" tokens between them. This processor plays the blocks back to back,
// so a track boundary is just the next sample: gapless by construction.
// It reports when it passes a mark (track change) and how many frames it has
// played since the last flush (the clock for currentTime).
//
// Messages in:  {t:'push', ch:[Float32Array, ...]}  {t:'mark', id}
//               {t:'flush', epoch}  {t:'cut', id} (drop from mark id on)
//               {t:'play'}  {t:'pause'}  {t:'end'}  {t:'unend'}
// Messages out: {t:'pos', played, buffered}  {t:'mark', id, at}
//               {t:'underrun'}  {t:'drained'}; all carry the flush epoch.

const RAMP = 256; // frames of fade on pause/resume, so neither clicks

class LafOutput extends AudioWorkletProcessor {
  constructor() {
    super();
    this.q = [];          // [{ch, off}] or [{mark}]
    this.buffered = 0;    // frames queued
    this.played = 0;      // frames output since the last flush
    this.playing = false;
    this.gain = 0;        // ramp state, 0..1
    this.ended = false;   // no more data will come (end of queue)
    this.starved = false;
    this.lastPos = 0;
    this.epoch = 0;
    this.port.onmessage = (e) => this.onMsg(e.data);
  }

  onMsg(m) {
    switch (m.t) {
      case 'push': this.q.push({ ch: m.ch, off: 0 }); this.buffered += m.ch[0].length; this.starved = false; break;
      case 'mark': this.q.push({ mark: m.id }); break;
      case 'flush': this.q = []; this.buffered = 0; this.played = 0; this.lastPos = 0; this.ended = false; this.starved = false; this.epoch = m.epoch; break;
      case 'cut': {
        const k = this.q.findIndex((x) => x.mark === m.id);
        if (k >= 0) { for (const x of this.q.splice(k)) if (x.ch) this.buffered -= x.ch[0].length - x.off; }
        break;
      }
      case 'unend': this.ended = false; break;
      case 'play': this.playing = true; break;
      case 'pause': this.playing = false; break;
      case 'end': this.ended = true; break;
    }
  }

  process(_in, outputs) {
    const out = outputs[0];
    const n = out[0].length;
    const L = out[0], R = out[1] || out[0];
    let i = 0;
    const target = this.playing ? 1 : 0;
    // While paused and fully faded, output silence and consume nothing.
    if (!this.playing && this.gain === 0) {
      L.fill(0); if (R !== L) R.fill(0);
      return true;
    }
    while (i < n) {
      const head = this.q[0];
      if (!head) break;
      if (head.mark !== undefined) {
        this.post({ t: 'mark', id: head.mark, at: this.played + i });
        this.q.shift();
        continue;
      }
      const src0 = head.ch[0], src1 = head.ch[1] || src0;
      const take = Math.min(n - i, src0.length - head.off);
      for (let k = 0; k < take; k++) {
        if (this.gain !== target) {
          this.gain = target > this.gain ? Math.min(1, this.gain + 1 / RAMP) : Math.max(0, this.gain - 1 / RAMP);
        }
        const g = this.gain;
        L[i + k] = src0[head.off + k] * g;
        if (R !== L) R[i + k] = src1[head.off + k] * g;
      }
      head.off += take; i += take; this.buffered -= take;
      if (head.off >= src0.length) this.q.shift();
      // Paused and faded out mid-block: stop consuming here.
      if (!this.playing && this.gain === 0) break;
    }
    if (i < n) {
      L.fill(0, i); if (R !== L) R.fill(0, i);
      if (this.playing && !this.q.length && !this.starved) {
        this.starved = true;
        this.post({ t: this.ended ? 'drained' : 'underrun' });
      }
    }
    this.played += i;
    if (this.played - this.lastPos >= 2048 || this.played < this.lastPos) {
      this.lastPos = this.played;
      this.post({ t: 'pos', played: this.played, buffered: this.buffered });
    }
    return true;
  }

  post(m) { m.epoch = this.epoch; this.port.postMessage(m); }
}

registerProcessor('laf-output', LafOutput);
