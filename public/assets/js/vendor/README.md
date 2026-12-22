# Vendored scripts

- `signalsmith-stretch-1.3.2.js` (the package's `SignalsmithStretch.mjs`, renamed `.js` so nginx serves it as JavaScript): Signalsmith Stretch for Web Audio (WASM in an
  AudioWorklet), MIT licence, from npm `signalsmith-stretch@1.3.2`
  (https://signalsmith-audio.co.uk/code/stretch/). Used by the player for playback speed
  with the pitch kept. Unmodified; loaded only when the speed changes.
  Needs `'wasm-unsafe-eval'` in the CSP.
