<?php

namespace Leaflow\Cloud;

use Flarum\Console\AbstractCommand;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Symfony\Component\Console\Input\InputOption;

final class SyncCommand extends AbstractCommand
{
    private string $dataset;
    private int $sent = 0;
    private int $removed = 0;

    public function __construct(private Options $options, private Cloud $cloud, private ConnectionInterface $db, private Reactions $reactions, private Taxonomy $taxonomy, private Interests $interests, private EventDelivery $delivery)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('leaflow:sync')->setDescription('Reconcile public discussions with Leaflow')
            ->addOption('full', null, InputOption::VALUE_NONE, 'Replay the entire visible catalog');
    }

    private function records(): Builder
    {
        return $this->db->table('leaflow_items')->where('dataset', $this->dataset);
    }

    private function progress(): Builder
    {
        return $this->db->table('leaflow_sync_state')->where('dataset', $this->dataset);
    }

    private function active(): bool
    {
        $settings = $this->db->table('settings')->whereIn('key', [Options::DATASET, Options::FEED])->pluck('value', 'key');
        return ($settings[Options::DATASET] ?? '') === $this->dataset && filter_var($settings[Options::FEED] ?? 0, FILTER_VALIDATE_BOOLEAN);
    }

    protected function fire(): int
    {
        if (!$this->options->feed()) {
            $this->info('Recommendations disabled. Nothing sent.');
            return 0;
        }
        $this->dataset = $this->options->dataset();
        $this->db->table('leaflow_sync_state')->insertOrIgnore(['dataset' => $this->dataset]);
        if (!$this->progress()->where(fn ($query) => $query->where('state', '<>', 'running')
            ->orWhere('heartbeat', '<', time() - 180))->update(['state' => 'running', 'heartbeat' => time()])) {
            $this->info('A synchronization is already running.');
            return 0;
        }
        $this->sent = $this->removed = 0;
        $status = $this->progress()->first();
        $full = $this->input->getOption('full') || $status->replay;
        $cursor = $status->replay ? (int) $status->cursor : 0;
        $processed = $status->replay ? (int) $status->processed : 0;
        try {
            if ($this->active()) {
                $this->delivery->erasePending();
            }
            // Tag permissions can change without a discussion event.
            $withdrawn = $this->records()->whereNotIn('discussion_id', Catalog::visible()->select('discussions.id'));
            foreach ($withdrawn->lazyById(100, 'discussion_id') as $row) {
                if (!$this->active()) {
                    $this->progress()->update(['state' => 'waiting']);
                    return 0;
                }
                $this->cloud->recommendation($this->dataset, 'DELETE', 'items/'.$row->discussion_id);
                $this->records()->where('discussion_id', $row->discussion_id)->delete();
                $this->removed++;
                $this->progress()->update(['heartbeat' => time(), 'withdrawn' => $status->withdrawn + $this->removed]);
            }

            $query = Catalog::visible()->select(['discussions.id', 'discussions.title', 'discussions.created_at', 'discussions.user_id']);
            $this->progress()->update(['total' => (clone $query)->count(), 'replay' => (bool) $full,
                'heartbeat' => time(), 'cursor' => $cursor, 'processed' => $processed]);
            $audit = $status->audited < time() - 21600;
            if ($full && $cursor) {
                $query->where('discussions.id', '>', $cursor);
            }
            if (!$full && !$audit) {
                $query->whereNotIn('discussions.id', $this->records()->where('synced', true)->select('discussion_id'));
            }
            $complete = $query->chunkById(100, function ($discussions) use ($full, $processed) {
                if (!$this->active()) {
                    return false;
                }
                $this->progress()->update(['heartbeat' => time()]);
                $rows = $this->records()->whereIn('discussion_id', $discussions->modelKeys())->get()->keyBy('discussion_id');
                $metadata = $this->taxonomy->forDiscussions($discussions->modelKeys());
                $batch = $updates = [];
                foreach ($discussions as $discussion) {
                    $id = $discussion->id;
                    $record = $rows->get($id);
                    $item = [
                        'title' => mb_substr(trim(str_replace(["\0", "\r", "\n"], ' ', $discussion->title)), 0, 200),
                        'published_at' => $discussion->created_at->toAtomString(),
                        'public' => true,
                    ];
                    $item += $metadata[$id] ?? [];
                    if ($discussion->user_id) {
                        $item['author_id'] = 'u:'.$discussion->user_id;
                    }
                    $digest = hash('sha256', json_encode($item, JSON_THROW_ON_ERROR));
                    $unchanged = $record && $record->digest === $digest;
                    if (!$full && $unchanged && $record->synced) {
                        continue;
                    }
                    $revision = $unchanged ? (int) $record->revision
                        : max((int) (microtime(true) * 1000), ($record->revision ?? 0) + 1);
                    $updates[] = ['dataset' => $this->dataset, 'discussion_id' => $id,
                        'revision' => $revision, 'digest' => $digest, 'synced' => false];
                    $batch[] = $item + ['item_id' => (string) $id, 'revision' => $revision];
                }
                if (!$batch) {
                    return;
                }
                // Save exact revisions first. A lost response can be retried idempotently.
                $this->db->table('leaflow_items')->upsert($updates, ['dataset', 'discussion_id']);
                $this->cloud->recommendation($this->dataset, 'POST', 'items:batchSync', ['items' => $batch]);
                $this->records()->whereIn('discussion_id', array_column($updates, 'discussion_id'))
                    ->where('digest', '<>', '')->update(['synced' => true]);
                $this->sent += count($batch);
                $this->progress()->update(['cursor' => $discussions->last()->id,
                    'processed' => $processed + $this->sent, 'heartbeat' => time()]);
                if ($this->sent % 1000 === 0) {
                    $this->info("Synced {$this->sent} so far.");
                }
            }, 'discussions.id', 'id');

            if ($complete) {
                $this->reactions->send();
                if ($this->active()) {
                    $this->delivery->run();
                    $this->interests->send($this->dataset);
                }
                $this->progress()->update(['state' => 'done', 'completed' => time(), 'replay' => false,
                    'audited' => $audit || $full ? time() : $status->audited, 'error' => 0]);
            } else {
                $this->progress()->update(['state' => 'waiting']);
            }
        } catch (\Throwable $e) {
            $this->progress()->update(['state' => 'failed', 'error' => (int) $e->getCode()]);
            $this->error('Leaflow sync stopped ('.get_class($e).' '.(int) $e->getCode().'). Check credentials, dataset, permissions and connectivity.');
            return 1;
        }

        $this->info("Synced {$this->sent}, withdrawn {$this->removed}.");
        return 0;
    }
}
