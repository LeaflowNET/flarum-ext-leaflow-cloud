<?php

namespace Leaflow\Cloud;

use Flarum\Console\AbstractCommand;
use Flarum\Extension\ExtensionManager;
use Illuminate\Database\ConnectionInterface;

final class DoctorCommand extends AbstractCommand
{
    public function __construct(
        private ExtensionManager $extensions,
        private ConnectionInterface $db,
        private Options $options,
        private Credentials $credentials,
        private Tokens $tokens,
        private Reviews $reviews,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('leaflow:doctor')->setDescription('Check local Leaflow configuration and worker status without calling the cloud');
    }

    protected function fire(): int
    {
        $this->info('Leaflow Cloud · local checks only. Cloud permissions are not tested.');
        $errors = 0;
        $check = function (bool $success, string $label) use (&$errors): void {
            if ($success) {
                $this->info('[OK] '.$label);
            } else {
                $this->error('[FAIL] '.$label);
                ++$errors;
            }
        };
        foreach (['approval', 'flags', 'likes', 'subscriptions', 'tags'] as $extension) {
            $check($this->extensions->isEnabled('flarum-'.$extension), 'flarum-'.$extension.' enabled');
        }
        $schema = $this->db->getSchemaBuilder();
        foreach (['items', 'sync_state', 'reviews', 'labels', 'events', 'follows', 'reactions', 'interests', 'mutes'] as $table) {
            if (!$schema->hasTable('leaflow_'.$table)) {
                $this->error('Missing Leaflow tables. Run php flarum migrate.');
                return 1;
            }
        }
        if (!$schema->hasColumn('leaflow_reviews', 'project') || !$schema->hasColumn('leaflow_follows', 'attribution')) {
            $this->error('Outdated Leaflow schema. Run php flarum migrate.');
            return 1;
        }
        $check(is_readable(__DIR__.'/../js/dist/admin.js') && is_readable(__DIR__.'/../js/dist/forum.js'), 'Compiled assets');
        $feed = $this->options->feed();
        $moderation = $this->options->moderation();
        $this->info('Recommendations '.($feed ? 'on' : 'off').', moderation '.($moderation ? 'on' : 'off'));
        if ($this->credentials->source() !== 'missing' || $feed || $moderation) {
            try {
                $status = $this->tokens->status($this->credentials->load());
                $check(!in_array($status['state'], ['failed', 'stale'], true), 'Credentials readable. Token cache state: '.$status['state']);
            } catch (\Throwable) {
                $check(false, 'Verify private credential storage and CLI cache access');
            }
        }
        if ($feed) {
            $dataset = $this->options->dataset();
            $check(ServiceAccount::isUuid($dataset), 'Dataset ID format');
            $sync = $this->db->table('leaflow_sync_state')->where('dataset', $dataset)->first();
            $check(($sync->heartbeat ?? 0) > time() - 180, 'Sync heartbeat in last 3 minutes');
            $check(($sync->state ?? '') !== 'failed', 'Last sync without failure');
            $pending = $this->db->table('leaflow_events')->where('dataset', $dataset)->where('kind', 'erase')->count();
            $this->info("Queued profile deletions: $pending");
        }
        $reviews = $this->reviews->summary();
        if ($moderation) {
            $check($reviews['worker'], 'Review heartbeat in last 3 minutes');
            $check(!$reviews['retry'] && !$reviews['labelErrors'], 'Reviews and moderator feedback without retries');
            $check($reviews['age'] <= 180, 'Oldest active review within 3 minutes');
        }
        $this->info("Pending reviews: {$reviews['pending']}, moderator feedback: {$reviews['labels']}");
        if ($errors) {
            $this->error('Check the admin page and the once-per-minute php flarum schedule:run job.');
            return 1;
        }
        return 0;
    }
}
