// Track sources: fetch byte ranges, find codec frames, decode them in order
// and hand out trimmed planar Float32 PCM at the file's own sample rate.
//
//   const src = await openSource(url, track, opts); // parses headers
//   await src.seek(frame);                         // sample-exact (MP3: see below)
//   const pcm = await src.read();                  // Float32Array[] or null at EOF
//
// Kinds: FLAC (WebCodecs, else decodeAudioData on mini-files of whole frames),
// MP3 (WebCodecs, LAME delay/padding trimmed), WAV (parsed here), and
// "whole" (decodeAudioData of the whole file, for M4A and MP3 without
// WebCodecs; capped by the memory budget).

const MP3_DECODER_DELAY = 529; // samples, FFmpeg/LAME convention (528 + 1)
const MP3_PREROLL = 10;        // frames decoded and discarded after a seek (bit reservoir)

export class TooBig extends Error {}

// ---------------------------------------------------------------- bytes

class ByteReader {
  constructor(url, chunk) { this.url = url; this.chunk = chunk; this.size = null; this.whole = null; }

  async read(off, len) {
    if (this.whole) return this.whole.subarray(off, Math.min(off + len, this.whole.length));
    if (this.size !== null) { if (off >= this.size) return new Uint8Array(0); len = Math.min(len, this.size - off); }
    const r = await fetch(this.url, { credentials: 'same-origin', headers: { Range: `bytes=${off}-${off + len - 1}` } });
    if (r.status === 416) { this.size = off; return new Uint8Array(0); }
    if (!r.ok) throw new Error(`HTTP ${r.status} for ${this.url}`);
    const body = new Uint8Array(await r.arrayBuffer());
    if (r.status === 200) { // server ignored Range: keep the whole file
      this.whole = body; this.size = body.length;
      return body.subarray(off, Math.min(off + len, body.length));
    }
    const m = /\/(\d+)\s*$/.exec(r.headers.get('Content-Range') || '');
    if (m) this.size = +m[1];
    return body;
  }

  async all() {
    if (this.whole) return this.whole;
    const r = await fetch(this.url, { credentials: 'same-origin' });
    if (!r.ok) throw new Error(`HTTP ${r.status} for ${this.url}`);
    this.whole = new Uint8Array(await r.arrayBuffer()); this.size = this.whole.length;
    return this.whole;
  }
}

const concat = (a, b) => { if (!a || !a.length) return b; const c = new Uint8Array(a.length + b.length); c.set(a); c.set(b, a.length); return c; };
const ascii = (b, o, n) => String.fromCharCode(...b.subarray(o, o + n));

// ---------------------------------------------------------------- decoders

const hasWebCodecs = typeof AudioDecoder !== 'undefined';
// Set once WebCodecs FLAC fails to decode: some browsers say a config is supported and
// then error on decode (iOS Safari). Later tracks go straight to the
// decodeAudioData path instead of falling back to <audio> (gaps).
let wcFlacBroken = false;

async function webCodecsOk(config) {
  if (!hasWebCodecs) return false;
  try { return (await AudioDecoder.isConfigSupported(config)).supported === true; } catch { return false; }
}

// WebCodecs AudioDecoder fed one frame per chunk. Never flushed mid-stream:
// a flush can reset codec state, which would click on MP3.
class WCDecoder {
  constructor(config) {
    this.out = []; this.inN = 0; this.outN = 0; this.err = null; this.wake = null;
    this.dec = new AudioDecoder({
      output: (ad) => {
        const ch = [];
        for (let c = 0; c < ad.numberOfChannels; c++) {
          const a = new Float32Array(ad.numberOfFrames);
          ad.copyTo(a, { planeIndex: c, format: 'f32-planar' });
          ch.push(a);
        }
        ad.close(); this.out.push(ch); this.outN++; this.wake?.();
      },
      error: (e) => { this.err = e; this.wake?.(); },
    });
    this.dec.configure(config);
  }
  decode(frames) {
    for (const f of frames) this.dec.decode(new EncodedAudioChunk({ type: 'key', timestamp: this.inN++ * 1000, data: f }));
  }
  async take(final) {
    if (final) await this.dec.flush();
    // Wait until every frame sent has come out (or 500 ms with nothing new).
    const start = this.outN;
    while (!this.err && this.outN < this.inN) {
      const before = this.outN;
      await new Promise((res) => { this.wake = res; setTimeout(res, this.outN > start || final ? 50 : 1000); });
      this.wake = null;
      if (this.outN === before) break;
    }
    if (this.err) throw this.err;
    return this.out.splice(0);
  }
  close() { try { this.dec.close(); } catch { /* already closed */ } }
}

function joinPlanar(blocks) {
  if (blocks.length === 1) return blocks[0];
  const n = blocks.reduce((s, b) => s + b[0].length, 0);
  return blocks[0].map((_, c) => { const a = new Float32Array(n); let o = 0; for (const b of blocks) { a.set(b[c], o); o += b[c].length; } return a; });
}

// ---------------------------------------------------------------- base

// Applies start skip and end trim, so subclasses only produce raw decoded PCM.
class Source {
  constructor(reader, opts) { this.r = reader; this.opts = opts; this.skip = 0; this.tailDrop = 0; this.held = null; this.done = false; }
  async read() {
    for (;;) {
      if (this.done) return null;
      let blk = await this.next();
      if (!blk) {
        this.done = true;
        if (!this.held) return null;
        const keep = Math.max(0, this.held[0].length - this.tailDrop);
        const out = this.held.map((a) => a.subarray(0, keep)); this.held = null;
        return keep ? out : null;
      }
      if (this.skip) {
        const s = Math.min(this.skip, blk[0].length);
        this.skip -= s; blk = blk.map((a) => a.subarray(s));
        if (!blk[0].length) continue;
      }
      if (this.tailDrop) { // hold back the last tailDrop samples until EOF
        const all = this.held ? joinPlanar([this.held, blk]) : blk;
        const cut = Math.max(0, all[0].length - this.tailDrop);
        this.held = all.map((a) => a.slice(cut));
        if (!cut) continue;
        return all.map((a) => a.subarray(0, cut));
      }
      return blk;
    }
  }
  close() { this.closed = true; this.dec?.close?.(); }
}

// ---------------------------------------------------------------- FLAC

const crc8 = (b, o, n) => { let c = 0; for (let i = o; i < o + n; i++) { c ^= b[i]; for (let k = 0; k < 8; k++) c = c & 0x80 ? ((c << 1) ^ 0x07) & 0xff : (c << 1) & 0xff; } return c; };

class FlacSource extends Source {
  async init() {
    let b = await this.r.read(0, 65536), bo = 0; // b starts at file offset bo
    if (ascii(b, 0, 4) !== 'fLaC') throw new Error('not FLAC');
    let p = 4, last = false;
    const need = async (n) => { // make b[p .. p+n) present; PICTURE blocks can be MBs, so re-base
      if (p + n <= b.length) return;
      bo += p; b = await this.r.read(bo, Math.max(n, 65536)); p = 0;
      if (b.length < n) throw new Error('truncated FLAC header');
    };
    while (!last) {
      await need(4);
      last = (b[p] & 0x80) !== 0;
      const type = b[p] & 0x7f, len = (b[p + 1] << 16) | (b[p + 2] << 8) | b[p + 3];
      if (type === 0 || type === 3) await need(4 + len);
      const d = p + 4;
      if (type === 0) {
        this.si = b.slice(d, d + 34);
        this.maxBlock = (b[d + 2] << 8) | b[d + 3];
        this.rate = (b[d + 10] << 12) | (b[d + 11] << 4) | (b[d + 12] >> 4);
        this.channels = ((b[d + 12] >> 1) & 7) + 1;
        this.total = (b[d + 13] & 0x0f) * 2 ** 32 + ((b[d + 14] << 24) >>> 0) + (b[d + 15] << 16) + (b[d + 16] << 8) + b[d + 17];
      } else if (type === 3) {
        this.seekTable = [];
        for (let q = d; q + 18 <= d + len; q += 18) {
          const v = new DataView(b.buffer, b.byteOffset + q, 18);
          const s = v.getUint32(0) * 2 ** 32 + v.getUint32(4);
          if (s !== 0xffffffffffffffff && s < 2 ** 53) this.seekTable.push([s, v.getUint32(8) * 2 ** 32 + v.getUint32(12)]);
        }
      }
      p = d + len;
    }
    if (!this.si) throw new Error('FLAC without STREAMINFO');
    this.audioStart = bo + p;
    this.length = this.total || null;
    // Header for decoders: fLaC + STREAMINFO (last block) with total samples
    // and MD5 zeroed, so a run of frames is a valid file on its own.
    const hdr = new Uint8Array(42);
    hdr.set([0x66, 0x4c, 0x61, 0x43, 0x80, 0, 0, 34]); hdr.set(this.si, 8);
    hdr[8 + 13] &= 0xf0; hdr.fill(0, 8 + 14, 42);
    this.header = hdr;
    const cfg = { codec: 'flac', sampleRate: this.rate, numberOfChannels: this.channels, description: hdr };
    if (!this.opts.noWebCodecs && !wcFlacBroken && await webCodecsOk(cfg)) this.dec = new WCDecoder(cfg);
    else this.offline = new OfflineAudioContext(this.channels, 1, this.rate);
    this.kind = this.dec ? 'flac/webcodecs' : 'flac/decodeAudioData';
  }

  // Parse a frame header at i. Returns {sample, block} or null.
  hdrAt(b, i) {
    if (b[i] !== 0xff || (b[i + 1] & 0xfe) !== 0xf8 || i + 6 > b.length) return null;
    const bsCode = b[i + 2] >> 4, srCode = b[i + 2] & 15, chan = b[i + 3] >> 4;
    if (!bsCode || srCode === 15 || chan > 10 || ((b[i + 3] >> 1) & 7) === 3 || (b[i + 3] & 1)) return null;
    if ((chan < 8 ? chan + 1 : 2) !== this.channels) return null;
    let q = i + 4, x = b[q++], extra = 0;
    while (x & (0x80 >> extra) && extra < 7) extra++;
    if (extra === 1 || extra > 7) return null;
    let num = extra ? x & (0x7f >> extra) : x;
    for (let k = 1; k < extra; k++) { const c = b[q++]; if ((c & 0xc0) !== 0x80) return null; num = num * 64 + (c & 0x3f); }
    let block;
    if (bsCode === 1) block = 192; else if (bsCode <= 5) block = 576 << (bsCode - 2);
    else if (bsCode === 6) block = b[q++] + 1; else if (bsCode === 7) { block = ((b[q] << 8) | b[q + 1]) + 1; q += 2; }
    else block = 256 << (bsCode - 8);
    if (srCode === 12) q++; else if (srCode === 13 || srCode === 14) q += 2;
    if (q >= b.length || crc8(b, i, q - i) !== b[q]) return null;
    const variable = b[i + 1] & 1;
    return { sample: variable ? num : num * this.maxBlock, block };
  }

  // First frame at or after i whose successor (if present in b) follows on.
  findFrame(b, i, eof) {
    for (; i < b.length - 5; i++) {
      const h = this.hdrAt(b, i);
      if (!h) continue;
      const nx = this.nextFrame(b, i + 2, h.sample + h.block);
      if (nx >= 0 || eof) return { at: i, ...h };
    }
    return null;
  }

  nextFrame(b, i, expect) {
    for (; i < b.length - 5; i++) {
      if (b[i] !== 0xff) continue;
      const h = this.hdrAt(b, i);
      if (h && h.sample === expect) return i;
    }
    return -1;
  }

  async seek(target) {
    this.done = false; this.held = null; this.pend = null; this.eof = false; this.flushed = false;
    if (this.dec) { this.dec.close(); this.dec = new WCDecoder({ codec: 'flac', sampleRate: this.rate, numberOfChannels: this.channels, description: this.header }); }
    let est = this.audioStart;
    if (target > 0) {
      if (this.seekTable?.length) { for (const [s, o] of this.seekTable) if (s <= target) est = this.audioStart + o; }
      else if (this.total && this.r.size) est = this.audioStart + Math.floor((target / this.total) * (this.r.size - this.audioStart)) - 65536;
    }
    for (let tries = 0; tries < 12; tries++) {
      est = Math.max(this.audioStart, est);
      const b = await this.r.read(est, 131072);
      const f = this.findFrame(b, 0, b.length < 131072);
      if (f && f.sample <= target) { this.pos = est + f.at; this.next_ = f; this.skip = target - f.sample; return; }
      if (est === this.audioStart) break;
      est -= 262144 << tries;
    }
    throw new Error('FLAC seek failed');
  }

  // Next decoded block: fetch a chunk, split it at frame boundaries, decode.
  async next() {
    if (this.pos === undefined) await this.seek(0);
    for (;;) {
      if (this.eof && !this.pend?.length) {
        if (this.dec && !this.flushed) { this.flushed = true; const o = await this.dec.take(true); if (o.length) return joinPlanar(o); }
        return null;
      }
      const got = await this.r.read(this.pos + (this.pend?.length || 0), this.opts.chunkBytes);
      if (!got.length) this.eof = true;
      const b = concat(this.pend, got);
      // Walk frames from b[0] (a frame start), each found by its successor.
      const frames = []; let at = 0, h = this.next_;
      for (;;) {
        const nx = this.nextFrame(b, at + 2, h.sample + h.block);
        if (nx < 0) break;
        frames.push(b.subarray(at, nx)); at = nx; h = this.hdrAt(b, nx);
      }
      if (this.eof && at < b.length) { frames.push(b.subarray(at)); at = b.length; }
      this.pos += at; this.pend = b.slice(at); this.next_ = h;
      if (!frames.length) continue;
      if (this.dec) {
        try {
          this.dec.decode(frames);
          const o = await this.dec.take(false);
          if (o.length) return joinPlanar(o);
          continue;
        } catch (e) {
          // WebCodecs failed: decode these same whole frames (and the rest of the
          // track) as mini-files instead. Frames are independent, so this is seamless.
          if (this.closed) throw e;   // skipped while decoding, not a browser that can't
          console.warn('WebCodecs FLAC failed; using decodeAudioData', e);
          wcFlacBroken = true;
          this.dec.close(); this.dec = null;
          this.offline = new OfflineAudioContext(this.channels, 1, this.rate);
          this.kind = 'flac/decodeAudioData';
        }
      }
      {
        const n = frames.reduce((s, f) => s + f.length, 0);
        const file = new Uint8Array(this.header.length + n); file.set(this.header);
        let o = this.header.length; for (const f of frames) { file.set(f, o); o += f.length; }
        const ab = await this.offline.decodeAudioData(file.buffer);
        return Array.from({ length: ab.numberOfChannels }, (_, c) => ab.getChannelData(c));
      }
    }
  }
}

// ---------------------------------------------------------------- MP3

const MP3_BR = [[0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320], [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160]];
const MP3_SR = { 3: [44100, 48000, 32000], 2: [22050, 24000, 16000], 0: [11025, 12000, 8000] };

function mp3Hdr(b, i) {
  if (i + 4 > b.length || b[i] !== 0xff || (b[i + 1] & 0xe0) !== 0xe0) return null;
  const ver = (b[i + 1] >> 3) & 3, layer = (b[i + 1] >> 1) & 3, bri = b[i + 2] >> 4, sri = (b[i + 2] >> 2) & 3;
  if (ver === 1 || layer !== 1 || bri === 0 || bri === 15 || sri === 3) return null;
  const rate = MP3_SR[ver][sri], br = MP3_BR[ver === 3 ? 0 : 1][bri] * 1000, pad = (b[i + 2] >> 1) & 1;
  const mono = (b[i + 3] >> 6) === 3;
  return { rate, ver, mono, spf: ver === 3 ? 1152 : 576, len: Math.floor(((ver === 3 ? 144 : 72) * br) / rate) + pad };
}

class Mp3Source extends Source {
  async init() {
    let b = await this.r.read(0, 65536), p = 0;
    if (ascii(b, 0, 3) === 'ID3') {
      p = 10 + ((b[6] << 21) | (b[7] << 14) | (b[8] << 7) | b[9]) + (b[5] & 0x10 ? 10 : 0);
      b = await this.r.read(p, 65536); this.base = p; p = 0;
    } else this.base = 0;
    // First frame followed by a second valid one.
    for (; p < b.length - 4; p++) { const h = mp3Hdr(b, p); if (h && mp3Hdr(b, p + h.len)) break; }
    const h = mp3Hdr(b, p);
    if (!h) throw new Error('no MP3 frames');
    Object.assign(this, { rate: h.rate, channels: h.mono ? 1 : 2, spf: h.spf, ver: h.ver, frameLen: h.len });
    this.audioStart = this.base + p;
    let delay = null, padding = null;
    const x = p + 4 + (h.ver === 3 ? (h.mono ? 17 : 32) : (h.mono ? 9 : 17));
    const tag = ascii(b, x, 4);
    if (tag === 'Xing' || tag === 'Info') {
      const fl = new DataView(b.buffer, b.byteOffset + x + 4, 4).getUint32(0);
      let q = x + 8;
      if (fl & 1) { this.frames = new DataView(b.buffer, b.byteOffset + q, 4).getUint32(0); q += 4; }
      if (fl & 2) q += 4;
      if (fl & 4) { this.toc = b.slice(q, q + 100); q += 100; }
      if (fl & 8) q += 4;
      if (/^(LAME|Lavc|Lavf|GOGO|L3.9)/.test(ascii(b, q, 4)) || b[q + 21] || b[q + 22]) {
        delay = (b[q + 21] << 4) | (b[q + 22] >> 4); padding = ((b[q + 22] & 15) << 8) | b[q + 23];
      }
      this.audioStart += h.len; // the Xing frame is metadata, not audio
    }
    const g = this.opts.gapless; // server-supplied values win (e.g. iTunSMPB)
    if (g && g.delay != null) { delay = g.delay; padding = g.padding; }
    this.delay = (delay || 0) + MP3_DECODER_DELAY;
    this.padding = padding;
    this.length = this.frames && padding != null ? this.frames * this.spf - delay - padding : null;
    this.cfg = { codec: 'mp3', sampleRate: this.rate, numberOfChannels: this.channels };
    if (this.opts.noWebCodecs || !(await webCodecsOk(this.cfg))) throw new Error('no WebCodecs mp3');
    this.kind = 'mp3/webcodecs';
  }

  async seek(target) {
    this.done = false; this.held = null; this.pend = null; this.eof = false; this.flushed = false;
    this.dec?.close(); this.dec = new WCDecoder(this.cfg);
    this.tailDrop = this.padding != null ? Math.max(0, this.padding - MP3_DECODER_DELAY) : 0;
    const D = target + this.delay;                    // index in the decoded stream
    const k = Math.max(0, Math.floor(D / this.spf) - MP3_PREROLL);
    let est = this.audioStart;
    const size = this.r.size || 0;
    if (k > 0 && this.frames) {
      const pct = (k / this.frames) * 100;
      if (this.toc) { const i = Math.min(99, Math.floor(pct)); const a = this.toc[i], z = i < 99 ? this.toc[i + 1] : 256; est = this.base + ((a + (z - a) * (pct - i)) / 256) * (size - this.base); }
      else est = this.audioStart + (k / this.frames) * (size - this.audioStart);
    } else if (k > 0) est = this.audioStart + k * this.frameLen; // CBR without a Xing header
    est = Math.max(this.audioStart, Math.floor(est));
    const b = await this.r.read(est, 65536);
    let p = 0;
    for (; p < b.length - 4; p++) { const h = mp3Hdr(b, p); if (h && h.rate === this.rate && mp3Hdr(b, p + h.len)) break; }
    this.pos = est + p;
    this.skip = D - k * this.spf; // exact from frame 0; approximate (TOC) mid-file
  }

  async next() {
    if (this.pos === undefined) await this.seek(0);
    for (;;) {
      if (this.eof) {
        if (!this.flushed) { this.flushed = true; const o = await this.dec.take(true); if (o.length) return joinPlanar(o); }
        return null;
      }
      const got = await this.r.read(this.pos + (this.pend?.length || 0), this.opts.chunkBytes);
      if (!got.length) this.eof = true;
      const b = concat(this.pend, got), frames = [];
      let at = 0;
      while (b.length - at >= 4) {
        const h = mp3Hdr(b, at);
        if (h && h.rate === this.rate) {
          if (at + h.len > b.length) break;             // partial frame: fetch more
          frames.push(b.subarray(at, at + h.len)); at += h.len; continue;
        }
        // Junk: resync on two consecutive frames, else it's a trailing tag.
        let q = at + 1;
        for (; q < b.length - 4; q++) { const g = mp3Hdr(b, q); if (g && g.rate === this.rate && mp3Hdr(b, q + g.len)) break; }
        if (q < b.length - 4) { at = q; continue; }
        if (this.eof || b.length - at > 16384) { this.eof = true; at = b.length; }
        break;
      }
      if (this.eof) at = b.length; // drop a truncated last frame
      this.pos += at; this.pend = b.slice(at);
      if (!frames.length) continue;
      this.dec.decode(frames);
      const o = await this.dec.take(false);
      if (o.length) return joinPlanar(o);
    }
  }
}

// ---------------------------------------------------------------- WAV

class WavSource extends Source {
  async init() {
    const b = await this.r.read(0, 65536);
    if (ascii(b, 0, 4) !== 'RIFF' || ascii(b, 8, 4) !== 'WAVE') throw new Error('not WAV');
    const v = new DataView(b.buffer, b.byteOffset, b.length);
    let p = 12;
    while (p + 8 <= b.length) {
      const id = ascii(b, p, 4), len = v.getUint32(p + 4, true);
      if (id === 'fmt ') {
        let fmt = v.getUint16(p + 8, true);
        this.channels = v.getUint16(p + 10, true); this.rate = v.getUint32(p + 12, true); this.bits = v.getUint16(p + 22, true);
        if (fmt === 0xfffe) fmt = v.getUint16(p + 32, true);
        this.float = fmt === 3;
        if (fmt !== 1 && fmt !== 3) throw new Error('WAV format ' + fmt);
      } else if (id === 'data') { this.audioStart = p + 8; this.dataLen = len; break; }
      p += 8 + len + (len & 1);
    }
    if (!this.audioStart || !this.rate) throw new Error('WAV without fmt/data');
    this.bpf = (this.bits / 8) * this.channels;
    this.length = Math.floor(this.dataLen / this.bpf);
    this.kind = 'wav';
  }
  async seek(target) { this.done = false; this.frame = Math.min(target, this.length); }
  async next() {
    if (this.frame === undefined) this.frame = 0;
    const want = Math.min(Math.floor(this.opts.chunkBytes / this.bpf), this.length - this.frame);
    if (want <= 0) return null;
    const b = await this.r.read(this.audioStart + this.frame * this.bpf, want * this.bpf);
    const n = Math.floor(b.length / this.bpf);
    if (!n) return null;
    const v = new DataView(b.buffer, b.byteOffset, b.length), by = this.bits / 8, C = this.channels;
    const out = Array.from({ length: C }, () => new Float32Array(n));
    for (let i = 0; i < n; i++) for (let c = 0; c < C; c++) {
      const o = (i * C + c) * by;
      out[c][i] = this.float ? (by === 4 ? v.getFloat32(o, true) : v.getFloat64(o, true))
        : by === 1 ? (b[o] - 128) / 128 : by === 2 ? v.getInt16(o, true) / 32768
        : by === 3 ? (((b[o + 2] << 24) | (b[o + 1] << 16) | (b[o] << 8)) >> 8) / 8388608 : v.getInt32(o, true) / 2147483648;
    }
    this.frame += n;
    return out;
  }
}

// ---------------------------------------------------------------- whole file

// decodeAudioData of the complete file. Used for M4A (AAC/ALAC) and MP3 where
// WebCodecs can't. Trims encoder delay/padding from the LAME tag or iTunSMPB,
// but only what the browser left in (it may have trimmed already).
class WholeSource extends Source {
  async init() {
    const est = (this.opts.duration || 600) * (this.opts.rateHint || 48000) * 2 * 4;
    if (est > this.opts.budget.free()) throw new TooBig(`needs ~${Math.round(est / 1e6)} MB decoded`);
    const bytes = await this.r.all();
    let delay = 0, samples = null, rate = this.opts.ctxRate;
    const lat = new TextDecoder('latin1');
    const head = lat.decode(bytes.subarray(0, Math.min(bytes.length, 1 << 20)));
    const se = head.search(/mp4a|alac/); // AudioSampleEntry: 16.16 rate 28 bytes after the type
    if (se > 0) { const r = (bytes[se + 28] << 8) | bytes[se + 29]; if (r >= 8000) rate = r; }
    const fileRate = rate;
    const m = /iTunSMPB[\s\S]{0,64}? ([0-9A-Fa-f]{8}) ([0-9A-Fa-f]{8}) ([0-9A-Fa-f]{8}) ([0-9A-Fa-f]{16})/
      .exec(head + lat.decode(bytes.subarray(Math.max(0, bytes.length - (1 << 20)))));
    if (m) { delay = parseInt(m[2], 16); samples = parseInt(m[4], 16); }
    if (this.opts.mp3) { // LAME numbers via the MP3 parser
      const mp = new Mp3Source(this.r, { ...this.opts, noWebCodecs: true });
      try { await mp.init(); } catch { /* it throws after parsing when WebCodecs is off */ }
      if (mp.rate) rate = mp.rate;
      if (mp.length) { delay = mp.delay; samples = mp.length; }
    }
    const g = this.opts.gapless;
    if (g && g.samples) ({ delay, samples } = g);
    const ctx = new OfflineAudioContext(2, 1, rate);
    this.ab = await ctx.decodeAudioData(bytes.slice().buffer);
    this.r.whole = null; // drop the encoded copy
    this.rate = this.ab.sampleRate; this.channels = this.ab.numberOfChannels;
    this.bytes = this.ab.length * this.channels * 4;
    this.opts.budget.take(this.bytes);
    let start = 0, len = this.ab.length;
    if (samples) {
      if (this.rate !== fileRate) { samples = Math.round(samples * this.rate / fileRate); delay = Math.round(delay * this.rate / fileRate); }
      const excess = this.ab.length - samples;
      if (excess > 0) { start = Math.min(delay, excess); len = samples; }
    }
    this.start = start; this.length = Math.min(len, this.ab.length - start);
    this.kind = 'whole/decodeAudioData';
  }
  async seek(target) { this.done = false; this.frame = Math.min(target, this.length); }
  async next() {
    if (this.frame === undefined) this.frame = 0;
    const n = Math.min(this.length - this.frame, 65536);
    if (n <= 0) return null;
    const o = this.start + this.frame; this.frame += n;
    return Array.from({ length: this.channels }, (_, c) => this.ab.getChannelData(c).slice(o, o + n));
  }
  close() { if (this.ab) { this.opts.budget.give(this.bytes); this.ab = null; } }
}

// ---------------------------------------------------------------- open

// opts: {chunkBytes, ctxRate, budget, duration, gapless, noWebCodecs}
export async function openSource(url, opts) {
  const r = new ByteReader(url, opts.chunkBytes);
  const b = await r.read(0, 12);
  const magic = ascii(b, 0, 4);
  const tries = [];
  if (magic === 'fLaC') tries.push(FlacSource);
  else if (magic === 'RIFF') tries.push(WavSource);
  else if (ascii(b, 4, 4) === 'ftyp') tries.push(WholeSource);
  else if (magic.startsWith('ID3') || mp3Hdr(b, 0)) { tries.push(Mp3Source, WholeSource); opts = { ...opts, mp3: true }; }
  else throw new Error('unrecognised audio format');
  let err;
  for (const K of tries) {
    const s = new K(r, opts);
    try { await s.init(); return s; } catch (e) { s.close(); err = e; if (e instanceof TooBig) break; }
  }
  throw err;
}
