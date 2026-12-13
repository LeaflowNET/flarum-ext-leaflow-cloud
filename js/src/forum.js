import installFollowing from './following';
import { sourceFor, noteEngagement } from './visits';
import { openRecommendation, watchImpression, uuid } from './feedback';
import installReading from './reading';
import app from 'flarum/forum/app';
import Extend from 'flarum/common/extenders';
import { extend as decorate, override } from 'flarum/common/extend';
import Discussion from 'flarum/common/models/Discussion';
import Post from 'flarum/common/models/Post';
import PostComponent from 'flarum/forum/components/Post';
import Component from 'flarum/common/Component';
import Page from 'flarum/common/components/Page';
import PageStructure from 'flarum/forum/components/PageStructure';
import IndexSidebar from 'flarum/forum/components/IndexSidebar';
import Link from 'flarum/common/components/Link';
import LinkButton from 'flarum/common/components/LinkButton';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import extractText from 'flarum/common/utils/extractText';

const t = (key, args) => app.translator.trans('leaflow-cloud.forum.' + key, args);
function send(path, body) {
  return app.request({
    method: 'POST',
    url: app.forum.attribute('apiUrl') + '/leaflow/' + path,
    body,
    errorHandler: () => true,
  });
}

class FeedPage extends Page {
  oninit(vnode) {
    super.oninit(vnode);
    this.bodyClass = 'App--index';
    app.setTitle(extractText(t('recommended')));
    this.items = [];
    if (!app.forum.attribute('leaflowFeed')) {
      this.failed = true;
      return;
    }
    this.session = uuid();
    this.load();
  }

  async load() {
    if (this.loading) return;
    this.loading = true;
    this.failed = false;
    try {
      const page = await send('feed', { session: this.session });
      const fresh = page.items.filter((row) => !this.items.some((old) => old.id === row.id));
      this.items.push(...fresh);
      this.more = fresh.length > 0 && page.more !== false;
    } catch {
      this.failed = true;
    } finally {
      this.loading = false;
      m.redraw();
    }
  }

  view() {
    return (
      <PageStructure className="IndexPage" sidebar={() => <IndexSidebar />}>
        <section className="LeaflowFeed">
          <h2>{t('recommended')}</h2>
          <ul>
            {this.items.map((row) => (
              <li key={row.id} data-receipt={row.receipt} oncreate={v => { v.state.observer = watchImpression(v.dom, row.receipt); }} onremove={v => v.state.observer?.disconnect()}>
                <Link href={app.route('discussion', { id: row.slug })} onclick={() => openRecommendation(row.id, row.receipt)}>
                  <strong>{row.title}</strong>
                  <span>{t('replies', { count: row.replies })}</span>
                </Link>
              </li>
            ))}
          </ul>
          {this.loading ? <LoadingIndicator display="block" /> :
            this.failed || !this.items.length ? (
              <div className="Placeholder">
                <p>{t(this.failed ? 'unavailable' : 'empty')}</p>
                <LinkButton className="Button" href={app.route('index')}>{t('all')}</LinkButton>
              </div>
            ) : this.more && <Button className="Button" onclick={() => this.load()}>{t('more')}</Button>}
        </section>
      </PageStructure>
    );
  }
}

export const extend = [new Extend.Routes().add('leaflow.recommended', '/recommended', FeedPage)];

app.initializers.add('leaflow-cloud', () => {
  app.beforeMount(installReading);
  app.beforeMount(installFollowing);
  for (const model of [Discussion, Post]) {
    override(model.prototype, 'save', function (original, attributes, ...args) {
      const edit = this.exists && (attributes.title !== undefined || attributes.content !== undefined);
      let target;
      if (app.forum.attribute('leaflowFeed')) {
        target = model === Discussion ? this.id() : (attributes.relationships?.discussion?.id?.() || this.discussion()?.id?.());
        const source = sourceFor(target);
        if (typeof source === 'string') {
          const options = args[0] || {};
          args[0] = { ...options, headers: { ...options.headers, 'X-Leaflow-Receipt': source } };
        }
      }
      const engaged = attributes.isLiked || attributes.subscription === 'follow' || (!this.exists && model === Post);
      const saved = original(attributes, ...args);
      if (engaged && target) saved.then(() => noteEngagement(target)).catch(() => {});
      if (app.forum.attribute('leaflowFeed') && model === Post && typeof attributes.isLiked === 'boolean') {
        saved.then(post => send('reaction', { current: post.discussion().id() })).catch(() => {});
      }
      if (!edit) return saved;
      return saved.then(result => {
        if (result.attribute('leaflowPendingEdit')) app.alerts.show({ type: 'info' }, t('pending_edit'));
        return result;
      });
    });
  }
  decorate(IndexSidebar.prototype, 'navItems', function (items) {
    if (app.forum.attribute('leaflowFeed')) {
      items.add('leaflow', <LinkButton href={app.route('leaflow.recommended')} icon="fas fa-leaf">{t('recommended')}</LinkButton>, 90);
    }
  });
});

class CheckFeedback extends Component {
  async submit(expected) {
    if (this.busy) return;
    this.busy = expected;
    try {
      await send('reviews/' + this.attrs.post.id(), { check: this.attrs.check, expected });
      this.result = expected;
    } catch {
      app.alerts.show({ type: 'error' }, t('feedback_failed'));
    } finally {
      this.busy = null;
      m.redraw();
    }
  }

  view() {
    return <div className="Leaflow-checkFeedback">
      <span>{this.attrs.label}</span>
      {['match', 'no_match', 'withdraw'].map(choice =>
        <Button className={'Button Button--small' + (this.result === choice ? ' active' : '')}
          aria-pressed={this.result === choice} disabled={!!this.busy} loading={this.busy === choice}
          onclick={() => this.submit(choice)}>{t('label_' + choice)}</Button>
      )}
    </div>;
  }
}

// Approval overrides the Flags rendering at priority -10.
app.initializers.add('leaflow-review-details', () => {
  override(PostComponent.prototype, 'flagReason', function (original, flag) {
    if (flag.type() !== 'approval' || !['leaflow', 'leaflow-review'].includes(flag.reason())) return original(flag);
    const [state, ...keys] = (flag.reasonDetail() || '').split(',');
    const labels = keys.map(key => extractText(key.startsWith('#') ? t('custom_rule', { number: key.slice(1) }) : t('check_' + key)));
    const post = this.attrs.post;
    return [t('review_' + state), labels.length ? ' · ' + labels.join(' / ') : '',
      flag.reason() === 'leaflow-review' && post.canApprove() && <details className="Leaflow-labels">
        <summary>{t('check_feedback')}</summary>
        <p>{t('check_feedback_help')}</p>
        {keys.map((check, i) => <CheckFeedback key={check} post={post} check={check} label={labels[i]} />)}
      </details>];
  });
}, -20);
