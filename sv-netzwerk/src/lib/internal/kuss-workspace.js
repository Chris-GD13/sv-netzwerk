const $ = id => document.getElementById(id);
const api = '/intern/api/kuss.php';
const states = {commissioned:'Beauftragt', accepted:'In Bearbeitung', closed:'Abgeschlossen', rejected:'Abgelehnt', canceled:'Storniert', archived:'Archiviert'};
const actions = {
  commissioned: [['accept','Auftrag annehmen'], ['reject','Auftrag ablehnen'], ['message','Nachricht senden'], ['document','Dokument übermitteln']],
  accepted: [['message','Nachricht senden'], ['appointment','Ortstermin melden'], ['document','Dokument übermitteln'], ['report','Berichtsdaten melden'], ['close','Auftrag abschließen']],
  closed: [['message','Nachricht senden'], ['document','Dokument übermitteln']],
};
let csrf = '';
let current = null;
let page = 1;
let last = 1;
let query = {};
let listRequest = 0;
let detailRequest = 0;
let inboxKnown = new Set();
let inboxStarted = false;
let connected = false;

function feedback(id, message, error = false) {
  const status = $(id);
  status.textContent = message;
  status.dataset.error = String(error);
}

async function request(action, params = {}, body, endpoint = api) {
  const options = {credentials:'same-origin', cache:'no-store'};
  if (body !== undefined) {
    options.method = 'POST';
    options.headers = {'X-Kuss-CSRF':csrf};
    if (body instanceof FormData) options.body = body;
    else {
      options.headers['Content-Type'] = 'application/json';
      options.body = JSON.stringify(body);
    }
  }
  const response = await fetch(endpoint + '?' + new URLSearchParams({action, ...params}), options);
  const data = await response.json().catch(() => null);
  if (!response.ok || !data?.ok) throw new Error(data?.error || 'Das Portal konnte den Vorgang nicht bestätigen.');
  return data;
}

function renderConnection(data) {
  csrf = data.csrf ?? csrf;
  const expires = data.expires_at ? new Date(data.expires_at.replace(' ', 'T') + 'Z') : null;
  const valid = data.connected && expires && expires > new Date();
  connected = Boolean(valid);
  $('kuss-settings').open = !valid;
  feedback('kuss-connection', valid
    ? 'API-Zugang gespeichert. Token gültig bis ' + expires.toLocaleDateString('de-DE') + '.'
    : 'Bitte den API-Token des R+V-Dienstleisterkontos hinterlegen.');
  $('kuss-search').querySelector('button').disabled = !valid;
  return valid;
}

async function loadInbox({refreshList = false} = {}) {
  if (!connected) return;
  const inbox = await request('inbox');
  $('kuss-webhook-enable').hidden = inbox.active;
  $('kuss-webhook-status').hidden = false;
  feedback('kuss-webhook-status', inbox.active
    ? 'Automatischer Auftragseingang aktiv.' + (inbox.unread ? ' Neue Aufträge: ' + inbox.unread + '.' : !inbox.received_at ? ' Die erste KUSS-Zustellung steht noch aus.' : '')
    : 'Automatischer Auftragseingang ist noch nicht aktiviert.');
  const list = $('kuss-new-jobs');
  list.replaceChildren(...inbox.jobs.map(job => {
    const item = document.createElement('li');
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'p2-action p2-action--secondary';
    const received = new Date(job.received_at.replace(' ', 'T') + 'Z');
    button.textContent = 'Neuen Auftrag öffnen · ' + received.toLocaleString('de-DE',{dateStyle:'short',timeStyle:'short'});
    button.addEventListener('click', () => loadDetail(job.job_id));
    item.append(button);
    return item;
  }));
  list.hidden = inbox.jobs.length === 0;
  const incoming = inboxStarted && inbox.jobs.some(job => !inboxKnown.has(job.job_id));
  inboxKnown = new Set(inbox.jobs.map(job => job.job_id));
  inboxStarted = true;
  if (refreshList && incoming) await loadList(page);
}

function refreshInbox(options) {
  return loadInbox(options).catch(error => {
    $('kuss-webhook-status').hidden = false;
    feedback('kuss-webhook-status',error.message,true);
  });
}

async function loadList(target) {
  const serial = ++listRequest;
  $('kuss-prev').disabled = $('kuss-next').disabled = true;
  feedback('kuss-status','Aufträge werden aus KUSS geladen …');
  try {
    const data = await request('jobs', {page:String(target), ...query});
    if (serial !== listRequest) return;
    page = data.page.current;
    last = data.page.last;
    const rows = data.jobs.map(job => {
      const tr = document.createElement('tr');
      const cell = tr.insertCell();
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'p2-action p2-action--secondary';
      button.textContent = [job.case || job.reference || job.id, job.subject].filter(Boolean).join(' · ');
      button.addEventListener('click', () => loadDetail(job.id));
      cell.append(button);
      for (const text of [states[job.state] || job.state, job.deadline, job.updated_at]) tr.insertCell().textContent = text || '–';
      return tr;
    });
    $('kuss-list').replaceChildren(...rows);
    feedback('kuss-status', data.page.total ? data.page.total + ' Aufträge · Seite ' + page + ' von ' + last : 'Keine Aufträge gefunden.');
    $('kuss-prev').disabled = page <= 1;
    $('kuss-next').disabled = page >= last;
  } catch (error) {
    if (serial !== listRequest) return;
    $('kuss-list').replaceChildren();
    feedback('kuss-status', error.message, true);
  }
}

function updateFields() {
  const operation = $('kuss-operation').value;
  for (const field of document.querySelectorAll('[data-kuss-fields]')) {
    field.hidden = field.dataset.kussFields !== operation;
    const control = field.querySelector('input, textarea, select');
    control.disabled = field.hidden;
    const optional = operation === 'accept' || (operation === 'report' && !control.hasAttribute('data-required'));
    control.required = !field.hidden && !optional;
  }
  $('kuss-action').querySelector('button').disabled = !operation;
}

async function loadDetail(id, {reset = true} = {}) {
  const serial = ++detailRequest;
  if (reset) {
    current = null;
    $('kuss-detail').hidden = true;
    $('kuss-case').hidden = true;
    feedback('kuss-action-status','');
    feedback('kuss-import-status','');
    $('kuss-action').reset();
  }
  try {
    const data = await request('job', {id});
    if (serial !== detailRequest) return;
    current = data.job;
    $('kuss-detail-title').textContent = [current.case || current.reference || id, current.subject].filter(Boolean).join(' · ');
    $('kuss-detail-meta').textContent = [current.insurer, states[current.state] || current.state, current.report_type, current.deadline].filter(Boolean).join(' · ');
    $('kuss-assignment').textContent = current.assignment;
    $('kuss-messages').replaceChildren(...(data.messages.length ? data.messages : [{content:'Keine Nachrichten vorhanden.'}]).map(message => {
      const li = document.createElement('li');
      const header = [message.created_at, message.author].filter(Boolean).join(' · ');
      li.textContent = [header, message.content, message.attachment_count ? message.attachment_count + ' Anhänge' : ''].filter(Boolean).join('\n');
      return li;
    }));
    $('kuss-operation').replaceChildren(new Option('Vorgang auswählen',''), ...(actions[current.state] ?? []).map(([value,label]) => new Option(label,value)));
    updateFields();
    $('kuss-detail').hidden = false;
    if (reset) $('kuss-detail-title').focus();
    if (inboxKnown.has(id)) void request('seen',{}, {id}).then(() => refreshInbox()).catch(() => {});
  } catch (error) {
    if (serial === detailRequest) feedback(reset ? 'kuss-status' : 'kuss-action-status', error.message, true);
  }
}

$('kuss-connect').addEventListener('submit', async event => {
  event.preventDefault();
  event.submitter.disabled = true;
  try {
    const data = await request('connect', {}, {token:$('kuss-token').value.trim()});
    $('kuss-token').value = '';
    if (renderConnection(data)) await Promise.all([loadList(1),refreshInbox()]);
  } catch (error) {
    feedback('kuss-connection', error.message, true);
  } finally {
    event.submitter.disabled = false;
  }
});

$('kuss-search').addEventListener('submit', event => {
  event.preventDefault();
  query = {search:$('kuss-query').value.trim(), state:$('kuss-filter').value};
  void loadList(1);
});
$('kuss-prev').addEventListener('click', () => loadList(page - 1));
$('kuss-next').addEventListener('click', () => loadList(page + 1));
$('kuss-webhook-enable').addEventListener('click', async event => {
  const button = event.currentTarget;
  button.disabled = true;
  feedback('kuss-webhook-status','Automatischer Auftragseingang wird in KUSS eingerichtet …');
  try {
    await request('webhook_enable',{}, {});
    await refreshInbox();
  } catch (error) {
    feedback('kuss-webhook-status',error.message,true);
  } finally {
    button.disabled = false;
  }
});
window.addEventListener('focus', () => refreshInbox({refreshList:true}));
window.setInterval(() => { if (!document.hidden) void refreshInbox({refreshList:true}); }, 30000);

$('kuss-import').addEventListener('click', async event => {
  const button = event.currentTarget;
  const id = current?.id;
  if (!id) return;
  button.disabled = true;
  feedback('kuss-import-status','Auftrag, Nachrichten und Unterlagen werden übernommen …');
  try {
    const {summary} = await request('kuss_import', {}, {job_id:id}, '/intern/api/google-drive-sync.php');
    if (current?.id !== id) return;
    if (!summary?.folder_id) throw new Error(summary?.skipped?.[0]?.reason || 'Die Fallakte konnte nicht vollständig übernommen werden.');
    $('kuss-case').href = '/intern/versicherungsfaelle/?' + new URLSearchParams({fallordner:summary.folder_id});
    $('kuss-case').hidden = false;
    feedback('kuss-import-status', 'Fallakte aktualisiert · ' + summary.messages_imported + ' neue Nachrichten · ' + summary.attachments_imported + ' neue Anhänge');
  } catch (error) {
    if (current?.id === id) feedback('kuss-import-status',error.message,true);
  } finally {
    button.disabled = false;
  }
});

$('kuss-operation').addEventListener('change', updateFields);
$('kuss-action').addEventListener('submit', async event => {
  event.preventDefault();
  const job = current;
  const operation = $('kuss-operation');
  if (!job || !operation.value) return;
  const label = operation.selectedOptions[0].textContent;
  if (!window.confirm(label + ' für ' + (job.case || job.reference || job.id) + ' verbindlich an R+V übermitteln?')) return;
  const button = event.submitter;
  const body = new FormData(event.currentTarget);
  body.set('id', job.id);
  body.set('expected_state', job.state);
  const documentUpload = operation.value === 'document';
  button.disabled = true;
  feedback('kuss-action-status','Rückmeldung wird an KUSS übermittelt …');
  try {
    await request(documentUpload ? 'document' : 'operation', {}, documentUpload ? body : Object.fromEntries(body));
    if (current?.id === job.id) {
      event.target.reset();
      feedback('kuss-action-status','KUSS hat die Rückmeldung bestätigt.');
      await loadDetail(job.id,{reset:false});
    }
    await loadList(page);
  } catch (error) {
    if (current?.id === job.id) feedback('kuss-action-status',error.message,true);
  } finally {
    updateFields();
  }
});

request('status').then(data => {
  if (renderConnection(data)) return Promise.all([loadList(1),refreshInbox()]);
  feedback('kuss-status','Für den Auftragseingang zuerst die KUSS-Verbindung einrichten.');
}).catch(error => {
  $('kuss-settings').open = true;
  feedback('kuss-connection',error.message,true);
});
