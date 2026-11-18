// Lightweight mode and theme must be decided before the first paint (no flash of wrong theme or heavy glass).
// Loaded as a plain blocking script in <head>; kept out of index.html so the page needs no inline scripts.
(function () {
  try {
    var theme = localStorage.getItem('kurastream_theme') || 'dark';
    var accent = localStorage.getItem('kurastream_accent') || 'indigo';
    var docEl = document.documentElement;
    docEl.setAttribute('data-theme', theme);
    if (accent) docEl.setAttribute('data-accent', accent);

    var mode = localStorage.getItem('kurastream_perf_mode'); // 'lite' | 'full' | null (auto)
    var lowEnd = (navigator.hardwareConcurrency && navigator.hardwareConcurrency <= 4) ||
      (navigator.deviceMemory && navigator.deviceMemory <= 4) ||
      (window.matchMedia && window.matchMedia('(prefers-reduced-transparency: reduce)').matches);
    if (mode === 'lite' || (mode !== 'full' && lowEnd)) {
      docEl.className += (docEl.className ? ' ' : '') + 'perf-lite';
    }
  } catch { /* storage blocked: keep full mode and defaults */ }
})();
