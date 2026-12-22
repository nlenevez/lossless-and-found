// Headless Chromium run of the gapless harness.
// node run.mjs http://127.0.0.1:18090/assets/dev/player-test/
import { chromium } from 'playwright';
const base = process.argv[2];
const runs = ['fmt=flac', 'fmt=flac&nowc=1', 'fmt=mp3', 'fmt=mp3&nowc=1', 'fmt=flac&rate=48000'];
const browser = await chromium.launch({ args: ['--autoplay-policy=no-user-gesture-required', '--mute-audio'] });
let ok = true;
for (const q of runs) {
  const page = await browser.newPage();
  page.on('console', (m) => m.type() === 'error' && console.log('  console:', m.text()));
  page.on('pageerror', (e) => console.log('  pageerror:', e.message));
  await page.goto(base + '?' + q);
  let r; // poll with evaluate: waitForFunction needs eval, which the page's CSP refuses
  for (let i = 0; i < 180 && !r; i++) { await page.waitForTimeout(500); r = await page.evaluate(() => window.__result); }
  if (!r) { console.log(q, 'timed out:', await page.textContent('#out')); ok = false; await page.close(); continue; }
  ok &&= r.pass;
  console.log(JSON.stringify(r));
  await page.close();
}
await browser.close();
process.exit(ok ? 0 : 1);
