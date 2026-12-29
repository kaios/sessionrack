// SessionRack. Copyright (C) 2026 kaios. SPDX-License-Identifier: GPL-3.0-or-later
'use strict';
const $ = (id) => document.getElementById(id);
let sessions = [];
let current;   // session open in the edit or delete dialog

function el(tag, props = {}, ...children) {
  const node = Object.assign(document.createElement(tag), props);
  node.append(...children);
  return node;
}

async function api(method, query, body) {
  let res;
  try {
    res = await fetch('api.php' + (query ? '?' + query : ''), {
      method,
      headers: body ? { 'Content-Type': 'application/json' } : {},
      body: body && JSON.stringify(body),
    });
  } catch {
    throw new Error("Can't reach the server. Check your connection and try again.");
  }
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || `The server returned error ${res.status}.`);
  return data;
}

// Dates are searchable in many spellings: 2026-12-29, 12-29, December, Tue, 21:31, 9:31 PM.
function describe(s) {
  const d = new Date(s.created_at * 1000);
  const en = (options) => d.toLocaleString('en-US', options);
  const pad = (n) => String(n).padStart(2, '0');
  const md = `${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  s.month = en({ month: 'long', year: 'numeric' });
  s.date = `${en({ weekday: 'short' })} ${d.getDate()} ${en({ month: 'short' })} ${d.getFullYear()}`;
  s.time = `${pad(d.getHours())}:${pad(d.getMinutes())}`;
  s.day = d.getDate();
  s.when = ` ${d.getFullYear()}-${md} ${md} ${s.time} ${en({ weekday: 'long' })} ${s.month} ${en({ hour: 'numeric', minute: '2-digit' }).replace(/\s/g, ' ')}`.toLowerCase();
  s.text = `${s.title}\n${s.folder}\n${s.notes}\n${s.owner}`.toLowerCase();
  return s;
}

// Every word must match something.
function matches(s, word) {
  if (s.text.includes(word)) return true;
  // A lone small number is a day of the month, not a slice of a time.
  if (/^\d{1,2}$/.test(word)) return s.day === Number(word);
  // Dates match from the start of a word, so "nes" doesn't find Wednesday.
  if (s.when.includes(' ' + word)) return true;
  // Session IDs are hex, so short words like "dec" would match them by accident.
  return word.length > 3 && s.session_id.includes(word);
}

function highlighted(text, words) {
  if (!words.length) return [text];
  const re = new RegExp(`(${words.map((w) => w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|')})`, 'gi');
  return text.split(re).map((part, i) => (i % 2 ? el('mark', {}, part) : part));
}

function button(label, about, onclick, className = '') {
  const node = el('button', { type: 'button', className, onclick }, label);
  node.setAttribute('aria-label', `${label} ${about}`);
  return node;
}

function notes(s, words) {
  const when = new Date(s.notes_at * 1000).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
  const lower = s.notes.toLowerCase();
  return el('details', { open: words.some((w) => lower.includes(w)) },
    el('summary', {}, 'Handoff notes', el('span', {}, `${s.notes_by}, ${when}`)),
    el('p', {}, ...highlighted(s.notes, words)));
}

function sharing(s) {
  if (!s.shared) return [];
  return [el('p', { className: 'shared' }, s.mine ? 'Shared by you'
    : `Shared by ${s.owner}. The command only works on the computer the session ran on.`)];
}

function row(s, words, newId) {
  return el('li', { className: s.id === newId ? 'new' : '' },
    el('div', {},
      el('h3', {}, ...highlighted(s.title, words)),
      el('code', {}, ...highlighted(s.command, words.filter((w) => w.length > 3))),
      ...sharing(s),
      ...(s.notes ? [notes(s, words)] : [])),
    el('time', {}, s.date, el('span', {}, s.time)),
    el('div', { className: 'buttons' },
      button('Copy', `resume command for ${s.title}`, (e) => copy(e.currentTarget, s.command), 'copy'),
      ...(s.mine
        ? [button('Edit', s.title, () => openEdit(s)), button('Delete', s.title, () => openDelete(s))]
        : [button('Edit notes', `for ${s.title}`, () => openEdit(s))])));
}

function show(newId) {
  const q = $('q').value.trim().toLowerCase();
  const words = q.split(/[\s,]+/).filter(Boolean);
  const whose = document.querySelector('[name=whose]:checked').value;
  const found = sessions.filter((s) => (whose === 'all' || s[whose]) && words.every((w) => matches(s, w)));
  const months = new Map();
  for (const s of found) months.set(s.month, [...(months.get(s.month) || []), s]);
  $('log').className = found.length ? '' : 'empty';
  $('log').replaceChildren(...[...months].map(([month, rows]) =>
    el('section', { className: 'month' },
      el('h2', {}, month, el('span', {}, String(rows.length))),
      el('ul', {}, ...rows.map((s) => row(s, words, newId))))));
  if (!found.length) {
    $('log').append(el('p', { className: 'none' }, q
      ? `Nothing matches "${q}". Try part of a name, a session ID, or a date like 2026-12-29.`
      : whose === 'all' ? 'No sessions yet. Add your first one above.' : 'No sessions here yet.'));
  }
  const count = `${sessions.length} ${sessions.length === 1 ? 'session' : 'sessions'}`;
  $('status').textContent = found.length < sessions.length ? `${found.length} of ${count}` : count;
}

async function load(newId) {
  sessions = (await api('GET')).sessions.map(describe);
  $('whose').hidden = !sessions.some((s) => s.shared);
  if ($('whose').hidden) document.querySelector('[name=whose]').checked = true;
  show(newId);
}

async function copy(btn, text) {
  let ok = false;
  if (navigator.clipboard) {
    ok = await navigator.clipboard.writeText(text).then(() => true, () => false);
  } else {
    // Browsers hide navigator.clipboard on plain http.
    const area = el('textarea', { value: text, className: 'offscreen' });
    document.body.append(area);
    area.select();
    ok = document.execCommand('copy');
    area.remove();
    btn.focus();
  }
  btn.textContent = ok ? 'Copied' : 'Failed';
  btn.classList.toggle('done', ok);
  setTimeout(() => { btn.textContent = 'Copy'; btn.classList.remove('done'); }, 1500);
}

function openEdit(s) {
  current = s;
  $('edit-title').value = s.title;
  $('edit-session').value = s.session_id;
  $('edit-folder').value = s.folder;
  $('edit-notes').value = s.notes;
  $('edit-shared').checked = Boolean(s.shared);
  $('edit-heading').textContent = s.mine ? 'Edit session' : `Notes for ${s.title}`;
  $('owner-only').hidden = $('share-row').hidden = !s.mine;
  $('edit-error').textContent = '';
  $('edit').showModal();
}

function openDelete(s) {
  current = s;
  $('confirm-title').textContent = `Delete ${s.title}?`;
  $('delete-error').textContent = '';
  $('confirm').showModal();
}

/** Runs an action with its button disabled, showing any error in `errorId`. */
async function attempt(btn, errorId, action) {
  btn.disabled = true;
  $(errorId).textContent = '';
  try {
    await action();
  } catch (err) {
    $(errorId).textContent = err.message;
  } finally {
    btn.disabled = false;
  }
}

const fields = (prefix) => ({
  title: $(prefix + 'title').value,
  session: $(prefix + 'session').value,
  folder: $(prefix + 'folder').value,
});

$('q').addEventListener('input', () => show());
$('whose').addEventListener('change', () => show());
$('search').addEventListener('submit', (e) => e.preventDefault());

$('add').addEventListener('submit', (e) => {
  e.preventDefault();
  attempt(e.target.querySelector('button'), 'add-error', async () => {
    const { id } = await api('POST', null, fields(''));
    e.target.reset();
    $('q').value = '';   // otherwise an active search or filter could hide the new entry
    document.querySelector('[name=whose]').checked = true;
    await load(id);
    $('title').focus();
  });
});

$('edit-cancel').addEventListener('click', () => $('edit').close());
$('edit-form').addEventListener('submit', (e) => {
  e.preventDefault();
  attempt($('edit-save'), 'edit-error', async () => {
    await api('PUT', 'id=' + current.id, {
      ...fields('edit-'),
      shared: $('edit-shared').checked,
      notes: $('edit-notes').value,
      old_notes: current.notes,
    });
    $('edit').close();
    await load(current.id);
  });
});

$('delete').addEventListener('click', () => attempt($('delete'), 'delete-error', async () => {
  await api('DELETE', 'id=' + current.id);
  $('confirm').close();
  await load();
}));

$('open-account').addEventListener('click', () => $('account').showModal());
$('account-close').addEventListener('click', () => $('account').close());
$('account').addEventListener('close', () => { $('token').hidden = true; $('token').textContent = ''; });
$('password-form').addEventListener('submit', (e) => {
  e.preventDefault();
  attempt(e.target.querySelector('button'), 'password-error', async () => {
    await api('POST', 'action=password', { old: $('old-password')?.value || '', new: $('new-password').value });
    location.reload();
  });
});
$('make-token').addEventListener('click', () => attempt($('make-token'), 'token-error', async () => {
  const { token } = await api('POST', 'action=token', {});
  $('token').textContent = `url = "${new URL('hook.php', location.href)}"
header = "X-SessionRack-Token: ${token}"
header = "Content-Type: application/json"`;
  $('token').hidden = false;
}));

load().catch((err) => { $('status').textContent = err.message; });
