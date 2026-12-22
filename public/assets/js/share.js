// Share-link page: plays the shared songs in order with a plain <audio> element.
const $ = s => document.querySelector(s);
const tracks = JSON.parse($('#sharetracks')?.textContent || '[]');
const audio = $('#saudio');
let cur = -1;

function play(i) {
  if (i < 0 || i >= tracks.length) return;
  cur = i;
  audio.src = tracks[i].src;
  audio.play().catch(() => {});
  document.querySelectorAll('#slist li').forEach(li => li.classList.toggle('current', +li.dataset.i === i));
  $('#snow').textContent = [tracks[i].title, tracks[i].artist].filter(Boolean).join(' — ');
  if ('mediaSession' in navigator) {
    navigator.mediaSession.metadata = new MediaMetadata({ title: tracks[i].title, artist: tracks[i].artist, album: tracks[i].album,
      artwork: tracks[i].cover ? [{ src: tracks[i].cover, sizes: '300x300', type: 'image/jpeg' }] : [] });
  }
}
if (audio) {
  audio.addEventListener('ended', () => play(cur + 1));
  audio.addEventListener('play', () => { $('#splay').textContent = '❚❚'; });
  audio.addEventListener('pause', () => { $('#splay').textContent = '▶'; });
  $('#splay').onclick = () => (cur < 0 ? play(0) : audio.paused ? audio.play() : audio.pause());
  document.querySelectorAll('#slist li').forEach(li => { li.querySelector('button').onclick = () => play(+li.dataset.i); });
  if ('mediaSession' in navigator) {
    navigator.mediaSession.setActionHandler('nexttrack', () => play(cur + 1));
    navigator.mediaSession.setActionHandler('previoustrack', () => play(Math.max(0, cur - 1)));
  }
}
