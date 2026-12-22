// Test tap: records its input, outputs silence (so nothing is heard).
class Recorder extends AudioWorkletProcessor {
  constructor() { super(); this.l = []; this.r = []; this.port.onmessage = () => this.port.postMessage({ l: this.l, r: this.r }); }
  process(inputs, outputs) {
    const i = inputs[0];
    if (i.length) { this.l.push(i[0].slice()); this.r.push((i[1] || i[0]).slice()); }
    outputs[0].forEach((c) => c.fill(0));
    return true;
  }
}
registerProcessor('recorder', Recorder);
