const api = '/intern/api/info-mailbox.php';
const byId = (id) => document.getElementById('mail-' + id);
const folderNames = { inbox: 'Posteingang', sent: 'Gesendet', drafts: 'Entwürfe', archive: 'Archiv', trash: 'Papierkorb' };
const state = { folder: 'inbox', page: 0, query: '', validity: '', folders: [], folderLabels: {}, selected: null, request: 0, selection: 0 };
const folderLabel = (folder) => state.folderLabels[folder] ?? folderNames[folder];
const controls = byId('controls');
const panel = byId('workspace');
const status = byId('status');
const list = byId('list');
const reader = byId('message');
const dialog = byId('composer');
const form = byId('form');
const composeStatus = byId('compose-status');
const keepFiles = byId('keep-files');
const fields = Object.fromEntries([...form.querySelectorAll('[name]')].map((element) => [element.name, element]));
let composer = null;
let submitting = false;

function url(action, options = {}) {
  const value = new URL(api, window.location.origin);
  value.search = new URLSearchParams({ action, ...options }).toString();
  return value;
}

async function request(action, options = {}, init = {}) {
  const response = await fetch(url(action, options), { cache: 'no-store', ...init });
  const result = await response.json().catch(() => ({}));
  if (!response.ok || !result.ok) throw new Error(result.error || result.message || 'Die Anfrage ist fehlgeschlagen.');
  return result;
}

const post = (body) => ({ method: 'POST', headers: { 'X-Portal-Mailbox': '1' }, body });
const locate = (message) => ({ folder: message.folder ?? state.folder, validity: message.validity ?? state.validity, uid: message.uid });
const messageKey = (message) => locate(message).folder + ':' + message.uid;
const postJson = (value) => ({ ...post(JSON.stringify(value)), headers: { ...post().headers, 'Content-Type': 'application/json' } });

function dateLabel(value) {
  const timestamp = new Date(value);
  return Number.isNaN(timestamp.getTime()) ? '' : Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' }).format(timestamp);
}

function showSelection(message) {
  if (!message) {
    reader.hidden = true;
    byId('hint').hidden = false;
    return;
  }
  reader.hidden = false;
  byId('hint').hidden = true;
  byId('subject').textContent = message.subject || '(Ohne Betreff)';
  byId('details').textContent = [message.sender, dateLabel(message.date), message.to && 'An ' + message.to].filter(Boolean).join(' · ');
  byId('body').textContent = message.body || '';
  byId('seen').textContent = message.seen ? 'Als ungelesen markieren' : 'Als gelesen markieren';
  byId('reply').textContent = message.folder === 'drafts' ? 'Entwurf öffnen' : 'Antworten';
  byId('reply').disabled = message.folder !== 'drafts' && !message.reply;
  byId('forward').hidden = message.folder === 'drafts';
  byId('delete').hidden = message.folder === 'trash' || !state.folders.includes('trash');
  byId('move').replaceChildren(new Option('Verschieben nach …', ''), ...state.folders.filter((folder) => folder !== message.folder && folder !== 'trash').map((folder) => new Option(folderLabel(folder), folder)));
  byId('attachments').replaceChildren(...message.attachments.map(({ index, name }) => {
    const item = document.createElement('li');
    const link = document.createElement('a');
    link.textContent = name;
    link.href = url('attachment', { ...locate(message), index }).href;
    link.download = '';
    item.append(link);
    return item;
  }));
}

async function load(reset = false) {
  const ticket = ++state.request;
  if (reset) {
    state.selection++;
    state.selected = null;
    showSelection(null);
  }
  const query = state.query;
  status.textContent = query ? 'Alle Ordner werden durchsucht …' : 'Postfach wird geladen …';
  try {
    const data = query
      ? await request('search', {}, postJson({ query, page: state.page }))
      : await request('list', { folder: state.folder, page: state.page });
    if (ticket !== state.request) return;
    if (data.folder && data.folder !== state.folder) {
      state.folder = data.folder;
      state.selection++;
      state.selected = null;
      showSelection(null);
    }
    state.page = data.page ?? state.page;
    state.folders = data.folders;
    state.folderLabels = data.folderLabels || {};
    state.signature = data.signature;
    if (!query && state.selected && state.validity !== data.validity) {
      state.selection++;
      state.selected = null;
      showSelection(null);
    }
    state.validity = data.validity;
    controls.hidden = panel.hidden = byId('search').hidden = false;
    byId('clear-search').hidden = !query;
    byId('empty-trash').hidden = !!query || state.folder !== 'trash';
    byId('folders').replaceChildren(...data.folders.map((folder) => new Option(folderLabel(folder), folder, false, folder === state.folder)));
    list.replaceChildren(...data.messages.map((message) => {
      const row = document.createElement('li');
      const button = document.createElement('button');
      button.type = 'button';
      const target = locate(message);
      button.dataset.uid = message.uid;
      button.dataset.messageKey = messageKey(target);
      button.toggleAttribute('data-unread', !message.seen);
      button.setAttribute('aria-current', String(!!state.selected && messageKey(state.selected) === messageKey(target)));
      const subject = document.createElement('strong');
      subject.textContent = message.subject || '(Ohne Betreff)';
      const details = document.createElement('span');
      details.textContent = [query && folderLabel(target.folder), target.folder === 'sent' ? message.to : message.sender, dateLabel(message.date)].filter(Boolean).join(' · ');
      button.append(subject, details);
      button.addEventListener('click', () => openMessage(target));
      row.append(button);
      return row;
    }));
    if (state.selected) showSelection(state.selected);
    byId('prev').disabled = state.page === 0;
    byId('next').disabled = !data.more;
    const searchSummary = data.total === 1 ? '1 Treffer' : data.total + ' Treffer';
    const notes = [query && (data.total ? searchSummary : 'Keine Treffer in den durchsuchten Ordnern.'),
      query && data.failedFolders?.length && ('Suche nicht verfügbar in ' + data.failedFolders.map(folderLabel).join(', ') + '.')];
    status.textContent = query ? notes.filter(Boolean).join(' ') : data.messages.length ? '' : 'In diesem Ordner liegen keine Nachrichten.';
  } catch (error) {
    if (ticket === state.request) status.textContent = error.message;
  }
}

async function openMessage(target) {
  const ticket = ++state.selection;
  status.textContent = 'Nachricht wird geladen …';
  try {
    const data = await request('read', target);
    if (ticket !== state.selection) return;
    state.selected = { ...data.message, ...target };
    status.textContent = '';
    showSelection(state.selected);
    for (const button of list.querySelectorAll('button[data-uid]')) button.setAttribute('aria-current', String(button.dataset.messageKey === messageKey(target)));
    if (!data.message.seen) await markSeen(true);
  } catch (error) {
    if (ticket === state.selection) status.textContent = error.message;
  }
}

async function markSeen(seen) {
  const message = state.selected;
  if (!message) return;
  try {
    await request('seen', { ...locate(message), seen: seen ? '1' : '0' }, post());
    if (message !== state.selected) return;
    message.seen = seen;
    [...list.querySelectorAll('button[data-uid]')].find((button) => button.dataset.messageKey === messageKey(message))?.toggleAttribute('data-unread', !seen);
    byId('seen').textContent = seen ? 'Als ungelesen markieren' : 'Als gelesen markieren';
  } catch (error) {
    if (message === state.selected) status.textContent = error.message;
  }
}

function compose(mode) {
  const original = mode === 'new' ? null : state.selected;
  if (mode !== 'new' && !original) return;
  form.reset();
  hideSuggestions();
  composeStatus.textContent = '';
  composer = {
    mode,
    original,
    target: original && locate(original),
    thread: mode === 'reply' ? original.messageId : '',
  };
  byId('compose-title').textContent = { new: 'Neue E-Mail', reply: 'Antworten', forward: 'Weiterleiten', edit: 'Entwurf öffnen' }[mode];
  const prefix = mode === 'reply' ? 'Re: ' : 'WG: ';
  if (original) {
    fields.to.value = mode === 'reply' ? original.reply : mode === 'edit' ? original.recipients.join(', ') : '';
    fields.cc.value = mode === 'edit' ? original.copies.join(', ') : '';
    fields.bcc.value = mode === 'edit' ? (original.blindCopies ?? []).join(', ') : '';
    fields.subject.value = mode === 'edit' || /^(re|aw|wg|fw|fwd):\s/i.test(original.subject) ? original.subject : prefix + original.subject;
    fields.body.value = mode === 'edit' ? original.body : '\n\n' + (original.sender ? original.sender + ' schrieb:\n' : '') + original.body.split('\n').map((line) => '> ' + line).join('\n');
  }
  keepFiles.hidden = !original?.attachments.length || !['forward', 'edit'].includes(mode);
  byId('preview').open = false;
  updatePreview();
  dialog.showModal();
  (mode === 'reply' ? fields.body : fields.to).focus();
}

function updatePreview() {
  byId('preview-body').textContent = [fields.body.value.trim(), state.signature].filter(Boolean).join('\n\n');
}

fields.body.addEventListener('input', updatePreview);

form.addEventListener('submit', async (event) => {
  event.preventDefault();
  if (submitting) return;
  const action = event.submitter?.value || 'send';
  if (action === 'send' && (!fields.to.value.trim() || !fields.subject.value.trim() || !fields.body.value.trim())) {
    composeStatus.textContent = 'Bitte Empfänger, Betreff und Nachricht eingeben.';
    return;
  }
  submitting = true;
  const snapshot = composer;
  const buttons = [...form.querySelectorAll('button')];
  buttons.forEach((button) => { button.disabled = true; });
  composeStatus.textContent = action === 'send' ? 'Nachricht wird versendet …' : 'Entwurf wird gespeichert …';
  try {
    const values = new FormData(form);
    const files = values.getAll('files').filter((file) => file.size > 0);
    values.delete('files');
    values.set('thread', /^<[^<>\s]+>$/.test(snapshot.thread) ? snapshot.thread : '');
    if (!keepFiles.hidden && keepFiles.querySelector('input').checked) {
      for (const attachment of snapshot.original.attachments) {
        const response = await fetch(url('attachment', { ...snapshot.target, index: attachment.index }), { cache: 'no-store' });
        if (!response.ok) throw new Error('Ein Anhang der ursprünglichen Nachricht konnte nicht übernommen werden.');
        const contents = await response.blob();
        files.push(new File([contents], attachment.name));
      }
    }
    if (files.length > 20 || files.reduce((total, file) => total + file.size, 0) > 10_000_000) {
      throw new Error('Bitte höchstens 20 Anhänge mit zusammen 10 MB auswählen.');
    }
    files.forEach((file, index) => values.set('attachment_' + index, file));
    const result = await request(action, {}, post(values));
    dialog.close();
    if (snapshot.mode === 'edit' && state.folders.includes('trash')) {
      try {
        await request('move', { ...snapshot.target, target: 'trash' }, post());
      } catch {
        result.warning = (result.warning ? result.warning + ' ' : '') + 'Der bisherige Entwurf liegt weiterhin im Ordner „Entwürfe“.';
      }
    }
    await load(snapshot.mode === 'edit');
    status.textContent = result.warning || (result.sent ? 'Nachricht versendet.' : 'Entwurf gespeichert.');
  } catch (error) {
    composeStatus.textContent = error.message;
  } finally {
    buttons.forEach((button) => { button.disabled = false; });
    submitting = false;
  }
});

dialog.addEventListener('cancel', (event) => { if (submitting) event.preventDefault(); });
byId('close').addEventListener('click', () => dialog.close());
byId('new').addEventListener('click', () => compose('new'));
byId('reply').addEventListener('click', () => compose(state.selected?.folder === 'drafts' ? 'edit' : 'reply'));
byId('forward').addEventListener('click', () => compose('forward'));
byId('seen').addEventListener('click', () => state.selected && markSeen(!state.selected.seen));
byId('refresh').addEventListener('click', () => load());
byId('folders').addEventListener('change', (event) => {
  state.folder = event.target.value;
  clearSearch();
});
byId('prev').addEventListener('click', () => { state.page--; load(true); });
byId('next').addEventListener('click', () => { state.page++; load(true); });

async function moveSelected(target, success) {
  const selected = state.selected;
  if (!target || !selected || state.moving) return;
  state.moving = true;
  byId('move').disabled = byId('delete').disabled = true;
  try {
    await request('move', { ...locate(selected), target }, post());
    await load(true);
    status.textContent = success;
  } catch (error) {
    byId('move').value = '';
    status.textContent = error.message;
  } finally {
    state.moving = false;
    byId('move').disabled = byId('delete').disabled = false;
  }
}

function clearSearch() {
  state.query = '';
  state.page = 0;
  byId('query').value = '';
  load(true);
}

byId('search').addEventListener('submit', (event) => {
  event.preventDefault();
  const query = byId('query').value.trim();
  if (query.length < 2) {
    status.textContent = 'Bitte mindestens zwei Zeichen eingeben.';
    return;
  }
  state.query = query;
  state.page = 0;
  load(true);
});
byId('clear-search').addEventListener('click', clearSearch);
byId('move').addEventListener('change', (event) => moveSelected(event.target.value, 'Nachricht verschoben.'));
byId('delete').addEventListener('click', () => moveSelected('trash', 'Nachricht in den Papierkorb verschoben.'));

const trashDialog = byId('trash-confirm');
const trashError = byId('trash-error');
let trashSnapshot = '';
let emptying = false;
byId('empty-trash').addEventListener('click', async () => {
  const button = byId('empty-trash');
  if (button.disabled) return;
  button.disabled = true;
  try {
    const { count, snapshot, canPurge } = await request('trash_preview', {}, post());
    if (!count) {
      status.textContent = 'Der Papierkorb ist bereits leer.';
      return;
    }
    if (!canPurge) {
      status.textContent = 'Der Papierkorb kann für dieses Postfach nur in IONOS Webmail endgültig geleert werden.';
      return;
    }
    if (state.folder !== 'trash' || state.query) return;
    trashSnapshot = snapshot;
    byId('trash-summary').textContent = count === 1
      ? 'Eine Nachricht wird endgültig gelöscht.'
      : count + ' Nachrichten werden endgültig gelöscht.';
    trashError.textContent = '';
    byId('confirm-trash').disabled = false;
    trashDialog.showModal();
  } catch (error) {
    status.textContent = error.message;
  } finally {
    button.disabled = false;
  }
});

byId('confirm-trash').addEventListener('click', async () => {
  if (emptying || !trashSnapshot) return;
  const snapshot = trashSnapshot;
  trashSnapshot = '';
  emptying = true;
  byId('confirm-trash').disabled = byId('cancel-trash').disabled = true;
  trashError.textContent = '';
  try {
    const result = await request('trash_empty', {}, postJson({ snapshot }));
    trashDialog.close();
    state.page = 0;
    await load(true);
    status.textContent = result.removed === 1 ? 'Eine Nachricht endgültig gelöscht.' : result.removed + ' Nachrichten endgültig gelöscht.';
  } catch (error) {
    trashError.textContent = error.message;
  } finally {
    emptying = false;
    byId('cancel-trash').disabled = false;
  }
});

trashDialog.addEventListener('cancel', (event) => { if (emptying) event.preventDefault(); });
byId('cancel-trash').addEventListener('click', () => trashDialog.close());


const suggestionBox = byId('recipient-options');
const recipientFields = [fields.to, fields.cc, fields.bcc];
let suggestionTimer;
let suggestionRequest;
let suggestionField;
let suggestions = new Map();

function hideSuggestions() {
  clearTimeout(suggestionTimer);
  suggestionRequest?.abort();
  suggestionBox.hidden = true;
  suggestionBox.replaceChildren();
  suggestionField = null;
  suggestions = new Map();
}

function showSuggestions(input, addresses) {
  const already = new Set(input.value.split(/[,;]/).slice(0,-1).map((value) => value.trim().toLowerCase()));
  for (const { address, name } of addresses) {
    if (address && !already.has(address.toLowerCase())) suggestions.set(address.toLowerCase(), { address, name });
  }
  suggestionBox.replaceChildren(...[...suggestions.values()].slice(0,12).map(({ address, name }) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = name && name !== address ? name + ' · ' + address : address;
    button.addEventListener('click', () => {
      const prefix = input.value.match(/^.*[,;]/)?.[0] ?? '';
      input.value = (prefix ? prefix + ' ' : '') + address;
      hideSuggestions();
      input.focus();
    });
    return button;
  }));
  suggestionBox.hidden = suggestionBox.childElementCount === 0;
}

for (const input of recipientFields) {
  input.addEventListener('input', () => {
    hideSuggestions();
    const query = input.value.split(/[,;]/).at(-1).trim();
    if (query.length < 2) return;
    suggestionField = input;
    input.closest('label').after(suggestionBox);
    suggestionTimer = setTimeout(() => {
      const controller = new AbortController();
      suggestionRequest = controller;
      const init = { ...postJson({ query }), signal: controller.signal };
      request('recipients', {}, init).then((result) => {
        if (!controller.signal.aborted) showSuggestions(input, result.recipients);
      }).catch(() => {});
      request('outlook_contacts', {}, init).then((result) => {
        if (!controller.signal.aborted) showSuggestions(input, result.contacts);
      }).catch(() => {});
    }, 250);
  });
  input.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowDown' && suggestionField === input && !suggestionBox.hidden) {
      event.preventDefault();
      suggestionBox.querySelector('button')?.focus();
    }
  });
  input.addEventListener('focus', () => {
    if (suggestionField !== input) hideSuggestions();
  });
}

dialog.addEventListener('keydown', (event) => {
  if (event.key === 'Escape' && !suggestionBox.hidden) {
    event.preventDefault();
    suggestionField?.focus();
    hideSuggestions();
  }
});
dialog.addEventListener('close', hideSuggestions);
load();
