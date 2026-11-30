// Small dashboard for the merged-client JSON. Plain JS, no dependencies.

const STAT_LABELS = {
  crm_fetched: 'CRM получено',
  erp_fetched: '1С получено',
  records_dropped: 'Отброшено',
  duplicates_merged: 'Схлопнуто дублей',
  unique_clients: 'Уникальных клиентов',
};

const el = (tag, className, text) => {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;
  return node;
};

const money = new Intl.NumberFormat('ru-RU');

function renderStats(stats) {
  const box = document.getElementById('stats');
  box.replaceChildren();
  for (const [key, label] of Object.entries(STAT_LABELS)) {
    const card = el('div', 'stat');
    card.append(el('b', '', money.format(stats[key] ?? 0)), el('span', '', label));
    box.append(card);
  }
}

function contactCell(values) {
  if (!values || values.length === 0) return el('span', 'empty', '—');
  return el('span', '', values.join(', '));
}

function renderClients(clients) {
  const rows = document.getElementById('rows');
  rows.replaceChildren();
  if (!clients.length) {
    const tr = el('tr');
    const td = el('td', 'empty', 'Нет клиентов');
    td.colSpan = 5;
    tr.append(td);
    rows.append(tr);
    return;
  }
  for (const client of clients) {
    const tr = el('tr');
    tr.append(el('td', '', client.name || '—'));
    tr.append(el('td', '', ''), );
    tr.lastChild.append(contactCell(client.phones));
    tr.append(el('td', '', ''));
    tr.lastChild.append(contactCell(client.emails));
    const sources = el('td');
    for (const source of client.sources) {
      sources.append(el('span', `tag ${source}`, source === 'erp' ? '1С' : source));
    }
    tr.append(sources);
    const amount = el('td', 'amount', money.format(client.amount ?? 0));
    tr.append(amount);
    rows.append(tr);
  }
}

async function load() {
  try {
    const response = await fetch('/', { cache: 'no-store' });
    if (!response.ok) throw new Error(`${response.status} ${response.statusText}`);
    const data = await response.json();
    renderStats(data.stats || {});
    renderClients(data.clients || []);
  } catch (error) {
    document.getElementById('rows').innerHTML =
      `<tr><td colspan="5" class="err">Не удалось загрузить данные: ${error.message}</td></tr>`;
  }
}

load();
