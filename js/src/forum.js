import installFollowing from './following';
import { sourceFor, noteEngagement } from './visits';
import installReading from './reading';
import app from 'flarum/forum/app';
import { override } from 'flarum/common/extend';
import Discussion from 'flarum/common/models/Discussion';
import Post from 'flarum/common/models/Post';
import PostComponent from 'flarum/forum/components/Post';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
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
