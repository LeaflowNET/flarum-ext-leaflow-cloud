import app from 'flarum/admin/app';
import Extend from 'flarum/common/extenders';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import Button from 'flarum/common/components/Button';
import Icon from 'flarum/common/components/Icon';
import Select from 'flarum/common/components/Select';
import Switch from 'flarum/common/components/Switch';
import extractText from 'flarum/common/utils/extractText';

const t = (key, args) => app.translator.trans('leaflow-cloud.admin.' + key, args);
const text = (key) => extractText(t(key));
const permissions = [
  ['moderation', 'moderation:content.check'],
  ['human_labels', 'moderation:feedback.write'],
  ['feed', 'recommendation:item.write', 'recommendation:feed.serve'],
  ['choose', 'recommendation:dataset.read'],
  ['create', 'recommendation:dataset.manage'],
];

function request(path, method = 'GET', body) {
  return app.request({
    url: app.forum.attribute('apiUrl') + '/leaflow/' + path, method, body,
    // The default error dialog can expose the credential request body.
    errorHandler: () => true,
  });
}

class CloudPage extends ExtensionPage {
  oninit(vnode) {
    super.oninit(vnode);
    this.feed = this.setting('leaflow-cloud.feed', '0', t('feed'));
    this.defaultSort = this.setting('leaflow-cloud.default_sort', '1', t('default_sort'));
    this.continuous = this.setting('leaflow-cloud.continue', '1', t('continuous'));
    this.dataset = this.setting('leaflow-cloud.dataset', '', t('dataset'));
    this.moderation = this.setting('leaflow-cloud.moderation', '0', t('moderation'));
    this.policy = this.setting('leaflow-cloud.review_policy',
      '{"scope":["discussion","reply","edit"],"categories":["spam","fraud","harassment","privacy","sexual","violence"],"rules":[],"mode":"strict"}',
      t('review_rules'));
    this.account = { state: 'loading' };
    this.datasets = {};
    this.name = app.forum.attribute('title') || '';
    if (this.isEnabled()) {
      this.accountAction('load');
      this.syncStatus();
      this.progressTimer = setInterval(() => {
        if (!document.hidden && !this.busy && this.account.reviews?.pending) this.accountAction('refresh');
        if (!document.hidden && !this.syncBusy && this.sync?.state === 'running') this.syncStatus();
      }, 5000);
      this.timer = setInterval(() => {
        if (!document.hidden && !this.busy) {
          this.accountAction('refresh');
          if (!this.syncBusy) this.syncStatus();
        }
      }, 30000);
    }
  }

  onremove(vnode) {
    clearInterval(this.timer);
    clearInterval(this.progressTimer);
    super.onremove(vnode);
  }

  sections(vnode) {
    const items = super.sections(vnode);
    if (!app.registry.extensionHasPermissions(this.extension.id)) items.remove('permissions');
    return items;
  }

  async accountAction(action) {
    if (this.busy && this.busy !== 'refresh') return;
    if (action === 'remove' && !confirm(text('confirm_remove'))) return;
    const sequence = this.sequence = (this.sequence || 0) + 1;
    this.busy = action;
    if (action !== 'refresh') this.notice = this.problem = null;
    try {
      const read = action === 'load' || action === 'refresh';
      const data = await request(action === 'check' ? 'account/check' : 'account',
        read ? 'GET' : action === 'remove' ? 'DELETE' : 'POST',
        action === 'save' ? { credentials: this.json } : undefined);
      if (sequence !== this.sequence) return;
      if (!read) {
        this.notice = action + '_ok';
        this.clearFile();
      }
      if (this.account.source && (this.account.source !== data.source || this.account.project !== data.project)) {
        this.datasets = {};
        this.mode = this.dataProblem = this.created = null;
        this.dataset('');
      }
      this.account = data;
    } catch (error) {
      if (sequence !== this.sequence) return;
      this.problem = error.response?.problem || 'request_error';
      if (error.response?.status?.state) this.account = { ...error.response.status, reviews: this.account.reviews };
      if (action === 'load') this.account = { state: 'unknown' };
    } finally {
      if (sequence === this.sequence) this.busy = null;
      m.redraw();
    }
  }

  clearFile() {
    this.json = this.filename = '';
    this.paste = false;
  }

  async selectFile(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    this.notice = this.problem = null;
    this.clearFile();
    try {
      if (file.size > 16384 || !file.size) throw Error();
      this.json = await file.text();
      this.filename = file.name;
    } catch {
      this.problem = 'invalid';
    }
    m.redraw();
  }

  async loadDatasets(page = 1) {
    this.dataProblem = null;
    this.working = 'list';
    try {
      const data = await request('datasets?page=' + page);
      if (page === 1) this.datasets = {};
      for (const row of data.items) this.datasets[row.id] = row.name;
      this.more = data.more ? page + 1 : null;
      this.mode = 'list';
    } catch (error) {
      this.dataProblem = error.response?.problem || 'list_failed';
    } finally {
      this.working = null;
      m.redraw();
    }
  }

  async createDataset() {
    if (!this.name.trim() || this.working) return;
    this.dataProblem = null;
    this.working = 'create';
    try {
      const row = await request('datasets', 'POST', { name: this.name.trim() });
      this.datasets[row.id] = row.name;
      this.dataset(row.id);
      this.mode = null;
      this.created = row.id;
    } catch (error) {
      this.dataProblem = error.response?.problem || 'create_failed';
    } finally {
      this.working = null;
      m.redraw();
    }
  }

  onsaved(...args) {
    super.onsaved(...args);
    this.syncGroup = null;
    this.syncStatus();
  }

  async syncStatus(replay = false) {
    if (!Number(app.data.settings['leaflow-cloud.feed'])) {
      this.sync = null;
      return;
    }
    if (replay && !confirm(text('sync_confirm'))) return;
    this.syncBusy = true;
    this.syncProblem = null;
    try {
      this.sync = replay ? await request('sync', 'POST', { dataset: this.dataset() }) : await request('sync');
      if (this.syncGroup) await this.showGroup(this.syncGroup, this.offset);
    } catch (error) {
      this.syncProblem = error.response?.problem || 'sync_error';
    } finally {
      this.syncBusy = false;
      m.redraw();
    }
  }

  async showGroup(group, offset = 0) {
    this.offset = offset;
    this.syncGroup = group;
    this.syncRows = null;
    try {
      const data = await request('sync?group=' + group + '&offset=' + offset);
      if (group === this.syncGroup && offset === this.offset) this.syncRows = data.items;
    } catch {
      this.syncProblem = 'sync_error';
    } finally {
      m.redraw();
    }
  }

  syncSection() {
    const s = this.sync;
    if (!s || s.state === 'off' || this.dataset() !== app.data.settings['leaflow-cloud.dataset']) {
      return this.feed() === '1' && <p>{t(this.syncProblem || 'save_first')}</p>;
    }
    const group = this.syncGroup;
    const counts = { synced: s.count, pending: s.pending, withdraw: s.withdraw };
    const active = ['running', 'requested'].includes(s.state);
    const count = s.replaying ? s.processed : s.count;
    const percent = s.total ? Math.min(100, Math.floor(count * 100 / s.total)) : 0;
    const status = s.state === 'done' && (s.pending || s.withdraw) ? 'waiting' : s.state;
    return (
      <div className="Leaflow-sync Leaflow-inset">
        <div className="Leaflow-line">
          <strong>{t(s.replaying ? 'sync_replay' : 'sync_title')}</strong>
          <span className={status === 'failed' ? 'is-error' : status === 'done' ? 'is-ready' : ''}>{t('sync_' + status)}</span>
          <strong className="Leaflow-percent">{count.toLocaleString()} / {s.total.toLocaleString()} · {percent}%</strong>
        </div>
        <progress max={s.total || 1} value={count} aria-label={text('sync_title')} />
        <div className="Leaflow-actions">
          {Object.entries(counts).map(([key, n]) => (
            <Button className={'Button ' + (group === key ? 'active' : '')} key={key} aria-pressed={group === key}
              onclick={() => group === key ? this.syncGroup = null : this.showGroup(key)}>{t(key)} {n.toLocaleString()}</Button>
          ))}
        </div>
        {group && <div className="Leaflow-syncList">
          {this.syncRows ? (this.syncRows.length ? this.syncRows.map(row =>
            <div key={row.id}><span>#{row.id}</span>{row.title || t('withdraw_note')}</div>) : <p>{t('none')}</p>) : <p>{t('loading')}</p>}
          {counts[group] > 10 && <div className="Leaflow-actions">
            <Button className="Button Button--link" disabled={!this.offset} onclick={() => this.showGroup(group, this.offset - 10)}>{t('prev')}</Button>
            <Button className="Button Button--link" disabled={this.offset + 10 >= counts[group]} onclick={() => this.showGroup(group, this.offset + 10)}>{t('next')}</Button>
          </div>}
        </div>}
        {!s.worker && <p role="status">{t('sync_scheduler')}</p>}
        {s.signals > 0 && <p className={s.retries ? 'is-error' : ''}>
          {t('sync_signals', { count: s.signals, retries: s.retries })}
        </p>}
        {s.last > 0 && <p>{t('sync_last', { at: new Date(s.last * 1000).toLocaleString(), count: s.withdrawn })}</p>}
        {s.state === 'failed' && <p className="is-error">{t('sync_failed_help')} {s.error > 0 ? 'HTTP ' + s.error : ''}</p>}
        {this.syncProblem && <p role="alert" className="is-error">{t(this.syncProblem)}</p>}
        <div className="Leaflow-actions">
          <Button className="Button Button--link" icon="fas fa-sync-alt" disabled={this.syncBusy} onclick={() => this.syncStatus()}>{t('refresh')}</Button>
          <Button className="Button Button--link" disabled={this.syncBusy || active} onclick={() => this.syncStatus(true)}>{t('sync_all')}</Button>
        </div>
      </div>
    );
  }

  accountSection() {
    const a = this.account;
    const busy = !!this.busy && this.busy !== 'refresh';
    const disabled = busy || !!this.working;
    const failed = ['invalid', 'failed', 'unknown', 'stale'].includes(a.state);
    const connected = a.state === 'ready';
    const real = a.source === 'server' || a.source === 'saved';
    return (
      <section className="Leaflow-settingsSection Leaflow-account">
        <div className="Leaflow-line">
          <h3>{t('account')}</h3>
          <span role="status" className={'Leaflow-state ' + (failed ? 'is-error' : connected ? 'is-ready' : '')}>
            <Icon name={failed ? 'fas fa-exclamation-circle' : connected ? 'fas fa-check-circle' : 'fas fa-info-circle'} />
            {t('state_' + a.state)}
          </span>
        </div>
        <p>{t(a.source === 'demo' ? 'demo_help' : real ? 'connected_help' : 'account_help')}</p>
        {a.account && <dl>
          {a.project && <><dt>{t('project')}</dt><dd>{a.project}</dd></>}
          <dt>{t('account_id')}</dt><dd>{a.account}</dd>
          {a.expires && <><dt>{t('expires')}</dt><dd>{new Date(a.expires * 1000).toLocaleString()}</dd></>}
        </dl>}
        {a.source === 'server' && <p>{t('server')}</p>}
        <div className="Leaflow-actions">
          <input type="file" hidden accept=".json,application/json" oncreate={v => { this.input = v.dom; }} onchange={e => this.selectFile(e)} />
          <Button className={'Button' + (!real && !this.json ? ' Button--primary' : '')} icon="fas fa-upload"
            disabled={disabled} onclick={() => this.input.click()}>{t(real ? 'replace' : 'upload')}</Button>
          {!this.paste && !this.filename && <Button className="Button Button--link" disabled={disabled}
            onclick={() => { this.paste = true; this.notice = this.problem = null; }}>{t('paste')}</Button>}
          {a.account && <Button className="Button" icon="fas fa-sync-alt" disabled={disabled} loading={this.busy === 'check'}
            onclick={() => this.accountAction('check')}>{t('check')}</Button>}
          {a.source === 'saved' && <Button className="Button Button--link Leaflow-remove" disabled={disabled}
            onclick={() => this.accountAction('remove')}>{t('remove')}</Button>}
          {a.state === 'unknown' && <Button className="Button" onclick={() => this.accountAction('load')}>{t('retry')}</Button>}
        </div>
        {(this.paste || this.filename) && <div className="Leaflow-inset">
          {this.paste ? <textarea className="FormControl" rows="4" maxlength="16384" autocomplete="off" spellcheck="false"
            aria-label={text('paste')} placeholder={text('paste_help')} value={this.json || ''}
            oninput={e => { this.json = e.target.value; }} /> : <strong>{this.filename}</strong>}
          <p>{t('save_help')}</p>
          <div className="Leaflow-actions">
            <Button className="Button Button--primary" disabled={!this.json?.trim() || disabled} loading={this.busy === 'save'}
              onclick={() => this.accountAction('save')}>{t('verify_save')}</Button>
            <Button className="Button Button--link" disabled={busy} onclick={() => this.clearFile()}>{t('cancel')}</Button>
          </div>
        </div>}
        {(this.problem || a.error) && <p role="alert" className="is-error">{t(this.problem || a.error)}</p>}
        {this.notice && !this.problem && !a.error && <p role="status" className="is-ready">{t(this.notice)}</p>}
        <details className="Leaflow-grants">
          <summary>{t('permissions')}</summary>
          <p>{t('permissions_help')}</p>
          {permissions.map(([label, ...grants]) => <div className="Leaflow-grant" key={label}>
            <span>{t(label)}</span><div>{grants.map(grant => <code key={grant}>{grant}</code>)}</div>
          </div>)}
        </details>
      </section>
    );
  }

  datasetSection() {
    const id = this.dataset();
    const disabled = !!this.working || !['saved', 'server', 'demo'].includes(this.account.source) || this.busy === 'save';
    const open = mode => { this.mode = mode; this.dataProblem = null; };
    return (
      <div className="Leaflow-dataset">
        <div className="Leaflow-line">
          <strong>{t('dataset')}</strong>
          {id && <span className="Leaflow-id">{this.datasets[id] || id}</span>}
        </div>
        {id && this.datasets[id] && <p className="Leaflow-id">{id}</p>}
        {!id && <p>{t('dataset_help')}</p>}
        <div className="Leaflow-actions">
          <Button className="Button" icon="fas fa-list" disabled={disabled} loading={this.working === 'list'}
            onclick={() => this.loadDatasets()}>{t('choose')}</Button>
          <Button className="Button" icon="fas fa-plus" disabled={disabled} onclick={() => open('create')}>{t('create')}</Button>
          <Button className="Button Button--link" disabled={!!this.working} onclick={() => open('manual')}>{t('manual')}</Button>
        </div>
        {this.mode === 'list' && <div className="Leaflow-inset">
          {Object.keys(this.datasets).length ? <Select value={this.datasets[id] ? id : ''} aria-label={text('choose')}
            options={{ '': text('select'), ...Object.fromEntries(Object.entries(this.datasets).map(([key, name]) => [key, name + ' · ' + key.slice(0, 8)])) }}
            onchange={value => { if (value) this.dataset(value); }} /> : <p>{t('no_datasets')}</p>}
          {this.more && <Button className="Button Button--link" disabled={disabled} onclick={() => this.loadDatasets(this.more)}>{t('more')}</Button>}
        </div>}
        {this.mode === 'create' && <div className="Leaflow-inset">
          <label for="Leaflow-name">{t('name_label')}</label>
          <input id="Leaflow-name" className="FormControl" type="text" maxlength="160" value={this.name} disabled={disabled}
            oninput={e => { this.name = e.target.value; }} />
          <p>{t(this.account.source === 'demo' ? 'demo_create' : 'create_help')}</p>
          <div className="Leaflow-actions">
            <Button className="Button Button--primary" loading={this.working === 'create'} disabled={!this.name.trim() || disabled}
              onclick={() => this.createDataset()}>{t('create_select')}</Button>
            <Button className="Button Button--link" disabled={disabled} onclick={() => open(null)}>{t('cancel')}</Button>
          </div>
        </div>}
        {this.mode === 'manual' && <div className="Leaflow-inset">
          <label for="Leaflow-id">{t('dataset_id')}</label>
          <input id="Leaflow-id" className="FormControl" type="text" spellcheck="false" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx"
            value={id} oninput={e => this.dataset(e.target.value.trim())} />
        </div>}
        {this.dataProblem && <p className="is-error" role="alert">{t(this.dataProblem)}</p>}
        {id && this.created === id && app.data.settings['leaflow-cloud.dataset'] !== id && <p className="is-ready" role="status">{t('created')}</p>}
      </div>
    );
  }

  reviewStatus(reviews) {
    if (!reviews || (this.moderation() !== '1' && !reviews.pending && !reviews.failed)) return null;
    const paused = app.data.settings['leaflow-cloud.moderation'] !== '1';
    const warning = !reviews.worker || paused || reviews.retry || reviews.age > 180;
    const label = paused ? 'worker_paused' : !reviews.worker ? 'worker_missing' :
      reviews.retry ? 'worker_retry' : reviews.age > 180 ? 'worker_slow' : reviews.pending ? 'worker_busy' : 'worker_ok';
    return <div className="Leaflow-inset Leaflow-reviewStatus">
      <div className="Leaflow-line">
        <strong className={warning ? 'is-error' : ''}>{t(label)}</strong>
        {reviews.age > 0 && <span className="Leaflow-state">{t('wait_age', { seconds: reviews.age })}</span>}
        <Button className="Button Button--link" icon="fas fa-sync-alt" disabled={!!this.busy}
          onclick={() => this.accountAction('refresh')}>{t('refresh')}</Button>
      </div>
      <p>{t('queue', { queued: reviews.queued, waiting: reviews.waiting, retry: reviews.retry })}</p>
      <p>{t('review_recent', { manual: reviews.manual, failed: reviews.failed })}</p>
      {reviews.labels > 0 && <p className={reviews.labelErrors ? 'is-error' : ''}>
        {t('pending_labels', { count: reviews.labels, errors: reviews.labelErrors })}
      </p>}
      {reviews.problem && <p className="is-error">{t('problem_' + reviews.problem)}</p>}
      {!reviews.worker && <p>{t('worker_help')}</p>}
    </div>;
  }

  policySection() {
    const policy = JSON.parse(this.policy());
    const { rules } = policy;
    const update = (key, change) => {
      const latest = JSON.parse(this.policy());
      latest[key] = typeof change === 'function' ? change(latest[key]) : change;
      this.policy(JSON.stringify(latest));
    };
    const choices = (field, keys) => <fieldset className={'Leaflow-checklist Leaflow-' + field}>
      <legend>{t('review_' + field)}</legend>
      <div>{keys.map(key => <Switch key={key} state={policy[field].includes(key)}
        inputAttrs={{ role: 'switch' }} onchange={on => update(field, list => keys.filter(k => k === key ? on : list.includes(k)))}>
        <span>{t('check_' + key)}</span>
      </Switch>)}</div>
    </fieldset>;
    const duplicate = rules.some((value, index) => rules.findIndex(rule => rule.trim() === value.trim()) !== index);
    const invalid = !policy.scope.length || !(policy.categories.length || rules.length) ||
      duplicate || rules.some(rule => !rule.trim() || [...rule].length > 500);
    return <div className="Leaflow-policy">
      {choices('scope', ['discussion', 'reply', 'edit'])}
      {choices('categories', ['spam', 'fraud', 'harassment', 'privacy', 'sexual', 'violence', 'hate', 'offensive'])}
      <div className="Leaflow-ruleHeading Leaflow-line">
        <strong>{t('custom_rules')}</strong>
        <span className="Leaflow-state">{rules.length} / 16</span>
        <Button className="Button Button--link" icon="fas fa-plus" disabled={rules.length >= 16}
          onclick={() => {
            update('rules', list => [...list, '']);
            requestAnimationFrame(() => this.element.querySelector('#Leaflow-rule-' + rules.length)?.focus());
          }}>{t('add_rule')}</Button>
      </div>
      <p>{t('rules_help')}</p>
      {rules.map((rule, index) => <div className="Leaflow-rule" key={index}>
        <div className="Leaflow-line">
          <label for={'Leaflow-rule-' + index}>{t('rule_number', { number: index + 1 })}</label>
          <span className="Leaflow-state">{[...rule].length} / 500</span>
          <Button className="Button Button--link Leaflow-remove" aria-label={text('delete_rule') + ' ' + (index + 1)}
            onclick={() => update('rules', list => list.filter((_, i) => i !== index))}>{t('delete_rule')}</Button>
        </div>
        <textarea className="FormControl" id={'Leaflow-rule-' + index} value={rule} rows="2"
          placeholder={text('rule_example')} oninput={e => update('rules', list => list.map((v, i) => i === index ? e.target.value : v))} />
      </div>)}
      <div className="Leaflow-mode">
        <strong>{t('review_mode')}</strong>
        <Select value={policy.mode} aria-label={text('review_mode')} options={{ strict: text('mode_strict'), project: text('mode_project') }}
          onchange={mode => update('mode', mode)} />
        <p>{t('mode_' + policy.mode + '_help')}</p>
        <p>{t('review_safety')}</p>
      </div>
      {invalid && <p className="is-error" role="alert">{t('invalid_rules')}</p>}
    </div>;
  }

  content() {
    const reviews = this.account.reviews;
    const toggle = (key, stream) => <Switch state={stream() === '1'} onchange={on => stream(on ? '1' : '0')}>{t(key)}</Switch>;
    return (
      <div className="ExtensionPage-settings">
        <div className="container">
          <div className="Leaflow-settings">
            {!this.account.account && this.account.source === 'missing' && <p>{t('setup')}</p>}
            {this.accountSection()}
            <section className="Leaflow-settingsSection">
              {toggle('feed', this.feed)}
              <p>{t('feed_help')}</p>
              <p>{t('feed_size')}</p>
              {(this.feed() === '1' || this.dataset()) && this.datasetSection()}
              {this.feed() === '1' && <div className="Leaflow-options">
                {toggle('default_sort', this.defaultSort)}
                {toggle('continuous', this.continuous)}
                <p>{t('signals')}</p>
              </div>}
              {this.syncSection()}
            </section>
            <section className="Leaflow-settingsSection">
              {toggle('moderation', this.moderation)}
              <p>{t('moderation_help')}</p>
              {reviews && !reviews.approval && <p className="is-error">{t('need_approval')}</p>}
              {this.reviewStatus(reviews)}
              {this.moderation() === '1' && <p>{t('review_transfer')}</p>}
              {this.moderation() === '1' && this.policySection()}
            </section>
            <div className="Leaflow-actions">{this.submitButton()}{this.resetButton()}</div>
          </div>
        </div>
      </div>
    );
  }
}

export const extend = [new Extend.Admin().page(CloudPage)];
