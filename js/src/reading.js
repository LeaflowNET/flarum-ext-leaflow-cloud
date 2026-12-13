import { listed, trackReading, installShare } from './visits';
import { report, startFeedback, takeReceipt, openRecommendation, watchImpression as observe, uuid } from './feedback';
import app from 'flarum/forum/app';
import { extend, override } from 'flarum/common/extend';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import DiscussionListItem from 'flarum/forum/components/DiscussionListItem';
import DiscussionPage from 'flarum/forum/components/DiscussionPage';

const t = key => app.translator.trans('leaflow-cloud.forum.' + key);
const quiet = { errorHandler: () => true };

function send(path, body) {
  return app.request({ url: app.forum.attribute('apiUrl') + '/leaflow/' + path, method: 'POST', body, ...quiet });
}

function eligible(params) {
  return !params.q && !params.tags && !params.onFollowing && !Object.keys(params.filter || {}).length;
}

function ranked(state) {
  const params = state.getParams();
  return eligible(params) && (params.sort || Object.keys(state.sortMap())[0]) === 'leaflow';
}

function installSort() {
  const state = app.discussions;
  override(state, 'sortMap', function (original) {
    const sorts = original();
    if (!eligible(this.getParams())) return sorts;
    const recommended = { leaflow: { label: t('for_you'), sort: '-lastPostedAt' } };
    return app.forum.attribute('leaflowDefaultSort') ? { ...recommended, ...sorts } : { ...sorts, ...recommended };
  });
  extend(app.search.state, 'params', params => {
    if (!eligible(params) && params.sort === 'leaflow') delete params.sort;
  });

  let session;
  let fallback = false;
  const receipts = listed;
  const originalParams = () => state.getParams();
  extend(state, 'clear', () => {
    session = null;
    fallback = false;
    receipts.clear();
  });
  override(state, 'loadPage', async function (original, page = 1) {
    if (!ranked(this) || fallback) return original(page);
    const params = originalParams();
    const first = !session || page === 1;
    if (first) {
      session = uuid();
      receipts.clear();
    }
    const requested = session;
    // Keep the native first page available if the feed request fails.
    const preloaded = first ? app.preloadedApiDocument() : null;
    const current = () => params === originalParams() && requested === session;
    try {
      const size = Math.min(50, preloaded?.payload?.meta?.perPage || this.pageSize || this.constructor.DEFAULT_PAGE_SIZE || 20);
      const response = await send('feed', { session: requested, limit: size });
      if (!current()) throw Error('List changed');
      const fresh = response.items.filter(row => !receipts.has(String(row.id)));
      const ids = fresh.map(row => String(row.id));
      const query = this.requestParams();
      const rows = ids.length ? await app.store.find('discussions', {
        filter: { leaflowIds: ids.join(',') }, page: { limit: size },
        include: Array.isArray(query.include) ? query.include.join(',') : query.include,
      }, undefined, quiet) : [];
      if (!current()) throw Error('List changed');
      const byId = new Map(rows.map(item => [item.id(), item]));
      const results = ids.map(id => byId.get(id)).filter(Boolean);
      if (first && !results.length) throw Error('Empty feed');
      fresh.forEach(row => receipts.set(String(row.id), row.receipt));
      this.pageSize = size;
      results.payload = { links: { next: !!results.length && response.more !== false }, meta: { perPage: size } };
      return results;
    } catch (error) {
      if (!current()) throw error;
      if (!first) throw error;
      fallback = true;
      app.alerts.show({ type: 'info' }, t('fallback'));
      this.pageSize = preloaded?.payload?.meta?.perPage || 20;
      return preloaded || original(page);
    }
  });

  const attach = function (_, vnode) {
    const receipt = receipts.get(this.attrs.discussion.id());
    if (receipt === this.leaflowReceipt) return;
    this.leaflowObserver?.disconnect();
    this.leaflowReceipt = receipt;
    this.leaflowObserver = observe(vnode.dom, receipt);
  };
  extend(DiscussionListItem.prototype, ['oncreate', 'onupdate'], attach);
  extend(DiscussionListItem.prototype, 'onremove', function () { this.leaflowObserver?.disconnect(); });
  extend(DiscussionListItem.prototype, 'elementAttrs', function (attrs) {
    const receipt = receipts.get(this.attrs.discussion.id());
    if (receipt) {
      const previous = attrs.onclick;
      attrs.onclick = event => {
        previous?.(event);
        if (event.target.closest('.DiscussionListItem-main')) openRecommendation(this.attrs.discussion.id(), receipt);
      };
    }
  });
}

// Require a fresh gesture at the end so momentum cannot open multiple discussions.
let destination;
let lastWheel = 0;

class ContinueReading extends Component {
  oninit(vnode) {
    super.oninit(vnode);
    const id = this.attrs.discussion.id();
    this.journey = destination?.id === id ? destination : { session: uuid(), seen: new Set() };
    destination = null;
    this.receipt = this.journey.receipt || takeReceipt(id);
    this.journey.seen.add(id);
    this.readyAfter = performance.now() + 600;
  }

  oncreate(vnode) {
    super.oncreate(vnode);
    if (this.receipt && this.journey.clicked) report(this.receipt, 'click');
    this.stopReading = trackReading(this, this.receipt);
    if (!app.forum.attribute('leaflowContinue')) return;
    const blocked = e => e.defaultPrevented || e.ctrlKey || e.metaKey ||
      e.target.closest?.('input, textarea, select, [contenteditable], .Modal, .Composer, .Dropdown-menu, .DiscussionListPane') ||
      document.querySelector('.Modal.in, .Composer:not(.minimized) textarea:focus');
    this.listeners = {
      wheel: e => {
        const now = performance.now();
        if (now - lastWheel > 350) {
          this.distance = 0;
          this.armed = this.atBottom() && !blocked(e) && e.deltaY > 0;
        }
        lastWheel = now;
        if (e.deltaY <= 0 || blocked(e)) this.armed = false;
        if (!this.armed) return;
        this.distance += e.deltaY * (e.deltaMode === 1 ? 16 : e.deltaMode === 2 ? innerHeight : 1);
        if (this.distance >= 48 && this.atBottom()) this.next();
      },
      touchstart: e => {
        this.touchY = !blocked(e) && e.touches.length === 1 && this.atBottom() ? e.touches[0].clientY : null;
      },
      touchend: e => {
        if (this.touchY != null && this.touchY - e.changedTouches[0].clientY > 64 && this.atBottom()) this.next();
        this.touchY = null;
      },
      keydown: e => {
        if (!blocked(e) && !e.repeat && !e.shiftKey && !e.target.closest?.('button, a') &&
            ['PageDown', 'ArrowDown', ' '].includes(e.key) && this.atBottom()) this.next();
      },
    };
    for (const [name, handler] of Object.entries(this.listeners)) window.addEventListener(name, handler, { passive: true });
  }

  onremove(vnode) {
    this.closed = true;
    this.stopReading?.();
    for (const [name, handler] of Object.entries(this.listeners || {})) window.removeEventListener(name, handler);
    super.onremove(vnode);
  }

  complete() {
    const stream = this.attrs.stream;
    return stream.count() > 0 && stream.visibleEnd >= stream.count() && !!stream.posts().at(-1);
  }

  atBottom() {
    if (!this.complete() || this.busy || this.done || this.error || performance.now() < this.readyAfter) return false;
    const rect = this.element.getBoundingClientRect();
    return rect.bottom <= innerHeight + 4 && rect.top > 0 && !this.attrs.stream.paused && !this.attrs.stream.pagesLoading;
  }

  async next(clicked = false) {
    if (this.closed || this.busy || this.done || !this.complete()) return;
    this.armed = false;
    this.busy = true;
    this.error = false;
    m.redraw();
    try {
      const current = this.attrs.discussion.id();
      const page = await send('feed', { session: this.journey.session, current });
      if (this.closed || app.current.get('discussion')?.id() !== current || !this.complete()) return;
      const row = page.items.find(item => !this.journey.seen.has(String(item.id)));
      if (!row) {
        this.done = true;
        return;
      }
      if (!clicked && this.element.getBoundingClientRect().bottom > innerHeight + 32) return;
      destination = { ...this.journey, id: String(row.id), receipt: row.receipt, clicked };
      m.route.set(app.route('discussion', { id: row.slug }));
    } catch (error) {
      if (error.status === 404) this.done = true;
      else this.error = true;
    } finally {
      if (!this.closed) {
        this.busy = false;
        m.redraw();
      }
    }
  }

  view() {
    return (
      <div className="Leaflow-end" hidden={!app.forum.attribute('leaflowContinue') || !this.complete()} aria-live="polite">
        {this.busy ? <LoadingIndicator display="block" /> : this.done ? t('end') :
          <Button className="Button Button--link" icon={this.error ? 'fas fa-redo' : 'fas fa-chevron-down'}
            onclick={() => this.next(true)}>{t(this.error ? 'retry' : 'continue')}</Button>}
      </div>
    );
  }
}

export default function installReading() {
  if (!app.forum.attribute('leaflowFeed')) return;
  startFeedback();
  installShare();
  installSort();
  extend(DiscussionPage.prototype, 'view', function (vnode) {
    if (this.loading || !this.discussion || !this.stream || this.loadError || this.discussion.isHidden() || this.discussion.isApproved?.() === false) return;
    vnode.children.push(<ContinueReading discussion={this.discussion} stream={this.stream} />);
  });
}
