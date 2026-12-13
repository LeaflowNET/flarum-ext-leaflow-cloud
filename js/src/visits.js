import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import DiscussionControls from 'flarum/forum/utils/DiscussionControls';
import Button from 'flarum/common/components/Button';
import { report, flush, uuid } from './feedback';

const t = key => app.translator.trans('leaflow-cloud.forum.' + key);
let active;
export const listed = new Map();
export const sourceFor = id => active?.item === String(id) ? active.source : listed.get(String(id));

export function trackReading(component, receipt) {
  const item = component.attrs.discussion.id();
  const source = receipt || { visit: uuid(), item };
  const visit = active = { item, source };
  let elapsed = 0, last = performance.now(), activeUntil = last + 30000;
  let shown = false, completed = false, startedAtTop = false, stopped = false;
  let visible = !document.hidden;
  const sample = () => {
    if (stopped) return;
    const now = performance.now();
    if (visible) elapsed += Math.max(0, Math.min(now, activeUntil) - last);
    last = now;
    if (!visible) return;
    const stream = component.attrs.stream;
    if (stream.visibleStart === 0 && scrollY < innerHeight && stream.posts()[0]) startedAtTop = true;
    if (!shown && elapsed >= 350) {
      shown = true;
      report(source, 'impression', elapsed);
    }
    if (!completed && startedAtTop && elapsed >= 5000 && component.complete() && !stream.paused) {
      const lastPost = component.element.parentElement?.querySelector(`.PostStream-item[data-index="${stream.count() - 1}"][data-number]`);
      const end = lastPost?.getBoundingClientRect().bottom ?? component.element.getBoundingClientRect().top;
      if (end <= innerHeight + 12 && end > 0) {
        completed = true;
        report(source, 'complete', elapsed);
      }
    }
  };
  const interact = () => { sample(); activeUntil = performance.now() + 30000; };
  const visibility = () => { sample(); visible = !document.hidden; last = performance.now(); if (visible) activeUntil = last + 30000; };
  const leave = (pageHide) => {
    sample();
    if (!pageHide && shown && !completed && elapsed < 2500 && !visit.engaged) report(source, 'skip');
    if (pageHide) flush(true);
  };
  const interval = setInterval(sample, 500);
  const inputs = ['scroll', 'touchstart', 'keydown', 'pointerdown'];
  inputs.forEach(name => window.addEventListener(name, interact, { passive: true }));
  document.addEventListener('visibilitychange', visibility);
  window.addEventListener('pagehide', leave);
  sample();
  return () => {
    leave();
    stopped = true;
    clearInterval(interval);
    inputs.forEach(name => window.removeEventListener(name, interact));
    document.removeEventListener('visibilitychange', visibility);
    window.removeEventListener('pagehide', leave);
    if (active === visit) active = null;
  };
}

export function noteEngagement(id) {
  if (active?.item === String(id)) active.engaged = true;
}

export function installShare() {
  extend(DiscussionControls, 'userControls', (items, discussion) => {
    if (discussion.isHidden() || discussion.isApproved?.() === false) return;
    const share = !!navigator.share;
    if (!share && !navigator.clipboard?.writeText) return;
    items.add('leaflow-share', <Button icon="fas fa-share-alt" onclick={async () => {
      const id = discussion.id();
      const url = new URL(app.route.discussion(discussion), location.href).href;
      const source = sourceFor(id) || { item: id, visit: uuid() };
      try {
        if (share) await navigator.share({ title: discussion.title(), url });
        else {
          await navigator.clipboard.writeText(url);
          app.alerts.show({ type: 'success' }, t('copied'));
        }
        noteEngagement(id);
        report(source, 'share');
      } catch (error) {
        if (error.name !== 'AbortError') app.alerts.show({ type: 'error' }, t('share_failed'));
      }
    }}>{t(share ? 'share' : 'copy_share')}</Button>, 5);
  });
}
