<?php
require __DIR__ . '/_nav.php';
$rangeDays = ((int)($rangeDays ?? 7) === 30) ? 30 : 7;
$overviewBase = '/manager' . ($unitQuery !== '' ? $unitQuery . '&' : '?');
?>

<div class="page-head" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.25rem;">
  <div>
    <h1>Pet Store Overview</h1>
  </div>
  <div class="row" style="gap: 0.4rem;" role="group" aria-label="Overview date range">
    <a href="<?= e($overviewBase) ?>range=7"
       class="btn btn-sm <?= $rangeDays === 7 ? 'primary' : 'secondary' ?>"
       data-bm1-range-link
       data-range="7"
       aria-pressed="<?= $rangeDays === 7 ? 'true' : 'false' ?>">7 Days</a>
    <a href="<?= e($overviewBase) ?>range=30"
       class="btn btn-sm <?= $rangeDays === 30 ? 'primary' : 'secondary' ?>"
       data-bm1-range-link
       data-range="30"
       aria-pressed="<?= $rangeDays === 30 ? 'true' : 'false' ?>">30 Days</a>
  </div>
</div>

<div id="bm1-overview-analytics" data-bm1-analytics-region style="transition: opacity 150ms ease;">
  <?php require __DIR__ . '/_overview_analytics.php'; ?>
</div>

<script>
(function () {
  var region = document.getElementById('bm1-overview-analytics');
  var links = document.querySelectorAll('[data-bm1-range-link]');
  if (!region || !links.length) return;

  var activeController = null;

  function setActiveRange(rangeVal) {
    links.forEach(function (a) {
      var isMatch = a.getAttribute('data-range') === String(rangeVal);
      a.classList.toggle('primary', isMatch);
      a.classList.toggle('secondary', !isMatch);
      a.setAttribute('aria-pressed', isMatch ? 'true' : 'false');
    });
  }

  links.forEach(function (link) {
    link.addEventListener('click', function (ev) {
      if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button !== 0) return;
      ev.preventDefault();

      var href = link.getAttribute('href') || '';
      var rangeVal = link.getAttribute('data-range') || '7';
      var ajaxUrl = href + (href.indexOf('?') !== -1 ? '&' : '?') + 'ajax=1';

      if (activeController && typeof activeController.abort === 'function') {
        activeController.abort();
      }
      activeController = typeof AbortController !== 'undefined' ? new AbortController() : null;

      setActiveRange(rangeVal);
      region.style.opacity = '0.55';
      region.setAttribute('aria-busy', 'true');

      fetch(ajaxUrl, {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        signal: activeController ? activeController.signal : undefined
      })
        .then(function (res) {
          if (!res.ok) throw new Error('HTTP ' + res.status);
          return res.text();
        })
        .then(function (html) {
          region.innerHTML = html;
          region.style.opacity = '1';
          region.removeAttribute('aria-busy');
          if (window.history && typeof window.history.replaceState === 'function') {
            window.history.replaceState(null, '', href);
          }
        })
        .catch(function (err) {
          if (err && err.name === 'AbortError') return;
          region.style.opacity = '1';
          region.removeAttribute('aria-busy');
          window.location.href = href;
        });
    });
  });
})();
</script>
