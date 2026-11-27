<?php
/**
 * User interface of the Export Record PDFs module (project page).
 * Drives the export from the browser: start -> batches -> finish -> download.
 * Finished exports still on disk are listed on every page load, so Download / Delete
 * remain available after navigating away.
 */
if (!$module->userMayExport()) {
    echo '<div class="alert alert-danger">You are not allowed to use this page (Project Design rights required).</div>';
    return;
}
$ajax     = $module->getUrl('ajax.php');
$csrf     = $module->getCSRFToken();
$jobs     = $module->listJobs();
$hasToken = (bool)$module->getProjectSetting('api-token');
?>
<h4>Export one PDF per record</h4>
<p>Generates the PDF of every record of this project, zips them and keeps the ZIP private to your account.
   Keep this page open until the export is finished.</p>

<div id="erp-notoken" class="alert alert-warning" style="display:none">
  No API token is configured (it is erased after each successful export). Enter it again in the module settings to start a new export.
</div>
<button id="erp-start" class="btn btn-primary btn-sm">Start export</button>
<div class="progress mt-3" style="max-width:500px;display:none" id="erp-bar-wrap">
  <div id="erp-bar" class="progress-bar" style="width:0%">0%</div>
</div>
<p id="erp-msg" class="mt-3"></p>

<h5 class="mt-4">Available exports</h5>
<p class="text-muted">Stored exports are deleted automatically after 24 hours, or when the module is disabled on this project
   (download them before disabling it).</p>
<div id="erp-jobs"></div>

<script>
(function () {
  const AJAX = <?= json_encode($ajax) ?>, CSRF = <?= json_encode($csrf) ?>;
  const $ = id => document.getElementById(id);
  let job = null;

  async function call(action, extra) {
    const body = new URLSearchParams(Object.assign({action: action, job: job || '', redcap_csrf_token: CSRF}, extra || {}));
    const r = await fetch(AJAX, {method: 'POST', body: body});
    const j = await r.json();
    if (j.error) throw new Error(j.error);
    return j;
  }
  function progress(done, total) {
    const p = Math.round(100 * done / total);
    $('erp-bar').style.width = p + '%';
    $('erp-bar').textContent = p + '% (' + done + '/' + total + ')';
  }
  function setToken(has) {
    $('erp-start').disabled = !has;
    $('erp-notoken').style.display = has ? 'none' : '';
  }

  // Renders the list of stored exports (text nodes only: no HTML injection).
  function render(jobs) {
    const box = $('erp-jobs');
    box.textContent = '';
    if (!jobs.length) { box.textContent = 'None.'; return; }
    jobs.forEach(function (j) {
      const row = document.createElement('div');
      row.className = 'mb-2';
      const label = document.createElement('span');
      label.textContent = j.zip + ' (' + Math.round(j.size / 1024) + ' KB, created ' +
        new Date(j.created * 1000).toLocaleString() + ', expires ' + new Date(j.expires * 1000).toLocaleString() +
        (j.failed ? ', ' + j.failed + ' failure(s)' : '') + ') ';
      const dl = document.createElement('a');
      dl.className = 'btn btn-success btn-sm';
      dl.href = AJAX + '&action=download&job=' + encodeURIComponent(j.job);
      dl.textContent = 'Download ZIP';
      const del = document.createElement('button');
      del.className = 'btn btn-outline-danger btn-sm ml-1';
      del.textContent = 'Delete';
      del.onclick = async function () {
        if (!confirm('Delete this export permanently?')) return;
        job = j.job; await call('delete'); job = null;
        render(await call('list'));
      };
      row.append(label, dl, del);
      box.appendChild(row);
    });
  }

  $('erp-start').onclick = async function () {
    this.disabled = true;
    $('erp-bar-wrap').style.display = '';
    $('erp-msg').textContent = 'Reading records...';
    try {
      const s = await call('start');
      job = s.job;
      let done = 0;
      while (done < s.total) {
        const b = await call('batch');
        done = b.done; progress(done, s.total);
      }
      $('erp-msg').textContent = 'Zipping...';
      const f = await call('finish');
      $('erp-msg').textContent = 'Done: ' + f.zip + '. ' +
        (f.failed.length ? f.failed.length + ' record(s) failed (listed in FAILED_RECORDS.txt). ' : '') +
        (f.mailed ? 'Notification e-mail sent.' : 'Notification e-mail could not be sent.');
      job = null;
      render(await call('list'));
      setToken(false); // token was erased after the successful export
    } catch (e) {
      $('erp-msg').textContent = 'Error: ' + e.message;
      this.disabled = false;
    }
  };

  render(<?= json_encode($jobs) ?>);
  setToken(<?= json_encode($hasToken) ?>);
})();
</script>
