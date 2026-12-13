import app from 'flarum/forum/app';

const pending = new Map();
const seen = new Set();
const shown = new Map();
let timer, started = 0, sending = false, storage, prefix, nextRead;
const maxAge = 24 * 3600 * 1000;
const now = () => Date.now();

export function uuid() {
  if (crypto.randomUUID) return crypto.randomUUID();
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 15) | 64;
  bytes[8] = (bytes[8] & 63) | 128;
  const hex = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
  return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}

// Retries from multiple tabs share the same event IDs.
export function startFeedback() {
  if (!app.forum.attribute('leaflowFeed')) return;
  try {
    const user = app.session.user?.id();
    storage = user ? localStorage : sessionStorage;
    prefix = 'leaflow:v2:' + app.forum.attribute('apiUrl') + ':' + (user || 'guest') + ':';
    for (const key of Object.keys(storage)) {
      if (!key.startsWith(prefix)) continue;
      let record;
      try { record = JSON.parse(storage.getItem(key)); } catch {}
      if (!Number.isFinite(record?.created) || now() - record.created > maxAge || !record.event) storage.removeItem(key);
      else {
        const id = key.slice(prefix.length);
        pending.set(id, { ...record, attempts: 0 });
        seen.add(id);
      }
    }
  } catch { storage = null; }
  schedule();
  window.addEventListener('online', () => flush());
  window.addEventListener('pagehide', () => flush(true));
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) flush(true);
    else schedule();
  });
}

export function openRecommendation(item, receipt) {
  if (!receipt) return;
  nextRead = { item: String(item), receipt, at: now() };
  report(receipt, 'click', shown.has(receipt) ? now() - shown.get(receipt) : undefined);
}

export function takeReceipt(item) {
  const source = nextRead;
  nextRead = null;
  return source?.item === String(item) && now() - source.at < 30000 ? source.receipt : null;
}

export function report(source, type, dwell) {
  if (!source) return;
  const delivery = typeof source === 'string' ? { receipt: source } : source;
  const key = (delivery.receipt || delivery.visit) + ':' + type;
  if (seen.has(key)) return;
  seen.add(key);
  if (seen.size > 3000) seen.delete(seen.values().next().value);
  const event = { ...delivery, type };
  if (Number.isFinite(dwell)) event.dwell_ms = Math.max(0, Math.min(86400000, Math.round(dwell)));
  const record = { event, created: now(), attempts: 0 };
  pending.set(key, record);
  try { storage?.setItem(prefix + key, JSON.stringify(record)); } catch {}
  schedule();
}

function schedule() {
  if (!pending.size || sending || !navigator.onLine) return;
  started ||= now();
  clearTimeout(timer);
  timer = setTimeout(() => flush(), pending.size >= 50 ? 0 : Math.min(600, Math.max(0, started + 2000 - now())));
}

export async function flush(leaving = false) {
  if (!pending.size || sending || !navigator.onLine) return;
  clearTimeout(timer);
  started = 0;
  sending = true;
  const batch = Array.from(pending.entries()).slice(0, 100);
  const events = batch.map(([, value]) => value.event);
  let retry = 0, retryAfter = 0;
  try {
    const response = await fetch(app.forum.attribute('apiUrl') + '/leaflow/feedback', {
      method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': app.session.csrfToken, Accept: 'application/json' },
      body: JSON.stringify({ events }),
    });
    if (response.status === 429) retryAfter = Math.min(60, Number(response.headers.get('Retry-After')) || 60);
    if (response.status !== 204 && response.status !== 400 && response.status !== 404) throw Error('Delivery pending');
    for (const [key] of batch) {
      pending.delete(key);
      try { storage?.removeItem(prefix + key); } catch {}
    }
  } catch {
    for (const [key, value] of batch) {
      retry = ++value.attempts;
      if (retry >= 5 || now() - value.created > maxAge) pending.delete(key);
    }
  } finally {
    sending = false;
    if (pending.size && !leaving) {
      if (retry) timer = setTimeout(() => flush(), 1000 * Math.max(retryAfter, 2 ** retry));
      else schedule();
    }
  }
}

export function watchImpression(node, receipt) {
  if (!receipt || !window.IntersectionObserver) return;
  let dwell, visible = false;
  const check = () => {
    clearTimeout(dwell);
    if (!visible || document.hidden) { shown.delete(receipt); return; }
    if (shown.size > 1000) shown.delete(shown.keys().next().value);
    if (!shown.has(receipt)) shown.set(receipt, now());
    dwell = setTimeout(() => {
      if (!document.hidden && node.isConnected) report(receipt, 'impression', now() - shown.get(receipt));
    }, 350);
  };
  const observer = new IntersectionObserver(entries => {
    const entry = entries[entries.length - 1];
    visible = entry.isIntersecting && entry.intersectionRatio >= 0.5;
    check();
  }, { threshold: 0.5 });
  observer.observe(node);
  document.addEventListener('visibilitychange', check);
  return { disconnect: () => {
    clearTimeout(dwell);
    shown.delete(receipt);
    observer.disconnect();
    document.removeEventListener('visibilitychange', check);
  }};
}
