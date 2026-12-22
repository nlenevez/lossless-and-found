// Streaming windowed-sinc resampler. State carries across calls, so two
// gapless tracks at the same source rate are resampled as one continuous
// signal (no edge artefact at the boundary).

const HALF = 16;        // taps each side
const PHASES = 512;     // table resolution between input samples

function kaiser(x, beta) { // x in [-1, 1]
  const i0 = (v) => { let s = 1, t = 1; for (let k = 1; k < 20; k++) { t *= (v / (2 * k)) ** 2; s += t; } return s; };
  return i0(beta * Math.sqrt(Math.max(0, 1 - x * x))) / i0(beta);
}

export class Resampler {
  constructor(inRate, outRate, channels) {
    this.inRate = inRate; this.outRate = outRate; this.channels = channels;
    this.step = inRate / outRate;
    const cutoff = Math.min(1, outRate / inRate) * 0.97;
    // table[p * 2HALF + k]: weight of input tap k for fractional phase p/PHASES
    this.table = new Float32Array((PHASES + 1) * 2 * HALF);
    for (let p = 0; p <= PHASES; p++) {
      const frac = p / PHASES;
      for (let k = 0; k < 2 * HALF; k++) {
        const x = k - (HALF - 1) - frac; // distance from tap to output point
        const s = x === 0 ? 1 : Math.sin(Math.PI * cutoff * x) / (Math.PI * cutoff * x);
        this.table[p * 2 * HALF + k] = cutoff * s * kaiser(x / HALF, 8);
      }
    }
    this.reset();
  }

  reset() {
    // hist holds input not yet fully used; t is the next output position as
    // an index into hist. HALF-1 leading zeros let output 0 sit on input 0.
    this.hist = Array.from({ length: this.channels }, () => new Float32Array(HALF - 1));
    this.t = HALF - 1;
  }

  // input: Float32Array[] (planar, at inRate). final: drain the tail.
  // Returns Float32Array[] at outRate.
  process(input, final = false) {
    const C = this.channels, W = 2 * HALF, tbl = this.table;
    const inLen = input ? input[0].length : 0;
    const end = this.hist[0].length + inLen;          // real samples in buffer
    const len = end + (final ? HALF : 0);             // plus zero padding
    const bufs = [];
    for (let c = 0; c < C; c++) {
      const b = new Float32Array(len);
      b.set(this.hist[c]);
      if (input) b.set(input[c] || input[0], this.hist[c].length);
      bufs.push(b);
    }
    const ok = final ? (pos) => pos < end : (pos) => Math.floor(pos) + HALF < len;
    let count = 0;
    for (let pos = this.t; ok(pos); pos += this.step) count++;
    const outs = Array.from({ length: C }, () => new Float32Array(count));
    let pos = this.t;
    for (let j = 0; j < count; j++, pos += this.step) {
      const ip = Math.floor(pos);
      const fp = (pos - ip) * PHASES, p0 = Math.floor(fp), f = fp - p0;
      const r0 = p0 * W, r1 = r0 + W;
      const start = ip - (HALF - 1);
      for (let c = 0; c < C; c++) {
        const b = bufs[c]; let s = 0;
        for (let k = 0; k < W; k++) s += b[start + k] * (tbl[r0 + k] + f * (tbl[r1 + k] - tbl[r0 + k]));
        outs[c][j] = s;
      }
    }
    if (final) { this.reset(); return outs; }
    const keep = Math.floor(pos) - (HALF - 1);
    for (let c = 0; c < C; c++) this.hist[c] = bufs[c].slice(keep, end);
    this.t = pos - keep;
    return outs;
  }
}
