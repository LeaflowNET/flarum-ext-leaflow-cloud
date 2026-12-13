import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import TagHero from 'ext:flarum/tags/forum/components/TagHero';
import UserCard from 'flarum/forum/components/UserCard';

const t = key => app.translator.trans('leaflow-cloud.forum.' + key);
const states = new WeakMap();

class FollowButton extends Component {
  oninit(vnode) {
    super.oninit(vnode);
    const { target } = this.attrs;
    if (!states.has(target)) states.set(target, {});
    this.follow = states.get(target);
    if (this.follow.enabled === undefined) this.request();
  }

  async request(value, field = 'following') {
    if (this.follow.busy) return;
    this.follow.busy = true;
    try {
      const result = await app.request({
        method: value === undefined ? 'GET' : 'POST',
        url: app.forum.attribute('apiUrl') + '/leaflow/' + this.attrs.path + '/' + this.attrs.target.id(),
        body: value === undefined ? undefined : { [field]: value },
        errorHandler: () => true,
      });
      this.follow.enabled = result.following;
      this.follow.muted = !!result.muted;
      this.follow.dimension = result.dimension;
    } catch (error) {
      if (value !== undefined) app.alerts.show({ type: 'error' }, t(error.response?.problem === 'limit' ? 'interest_limit' : field === 'muted' ? 'mute_failed' : 'follow_failed'));
    } finally {
      this.follow.busy = false;
      m.redraw();
    }
  }

  view() {
    const { enabled, busy } = this.follow;
    if (enabled === undefined) return null;
    const { muted, dimension } = this.follow;
    const key = (enabled ? 'unfollow_' : 'follow_') + (dimension || 'author');
    return <span className="Leaflow-followControls">
      <Button className={'Button ' + (dimension ? 'Leaflow-interest' : 'Leaflow-follow')}
        icon={enabled ? 'fas fa-check' : dimension ? 'fas fa-plus' : 'fas fa-user-plus'}
        disabled={busy} aria-pressed={enabled} title={t(dimension ? 'interest_help' : 'author_help')}
        onclick={() => this.request(!enabled)}>{t(key)}</Button>
      <Button className="Button Leaflow-mute" icon={muted ? 'fas fa-rotate-left' : 'fas fa-eye-slash'}
        disabled={busy} aria-pressed={muted} title={t('mute_help')}
        onclick={() => this.request(!muted, 'muted')}>{t(muted ? 'unmute' : 'mute')}</Button>
    </span>;
  }
}

export default function installFollowing() {
  if (!app.session.user || !app.forum.attribute('leaflowFeed')) return;
  extend(UserCard.prototype, 'controlsItems', function (items) {
    const { user } = this.attrs;
    if (user?.id() && user.id() !== app.session.user.id()) {
      items.add('leaflow-follow', <FollowButton path="authors" target={user} />, 110);
    }
  });
  extend(TagHero.prototype, 'contentItems', function (items) {
    const tag = this.attrs.model;
    if (!tag || tag.isHidden() || tag.attribute('isRestricted')) return;
    items.add('leaflow-interest', <div className="Leaflow-topic">
      <FollowButton key={tag.id()} path="interests" target={tag} />
    </div>, 70);
  });
}
