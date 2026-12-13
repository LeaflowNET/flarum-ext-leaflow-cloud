<?php

namespace Leaflow\Cloud;

use Flarum\Approval\Event\PostWasApproved;
use Flarum\Discussion\Discussion;
use Flarum\Flags\Flag;
use Flarum\Foundation\DispatchEventsTrait;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

final class Reviews
{
    use DispatchEventsTrait;

    private const ACTIVE = ['pending', 'waiting', 'retry'];
    private const HEARTBEAT = 'leaflow.review.worker';

    public function __construct(
        private ConnectionInterface $db,
        private Options $options,
        private Cloud $cloud,
        private Credentials $credentials,
        private Dispatcher $events,
        private Repository $cache,
        private ReviewFeedback $feedback,
        private \Psr\Log\LoggerInterface $log,
    ) {}

    private function rows(): Builder
    {
        return $this->db->table('leaflow_reviews');
    }

    public function summary(): array
    {
        $active = $this->rows()->whereIn('state', self::ACTIVE);
        $recent = $this->rows()->where('created', '>=', time() - 86400);
        $stats = (clone $active)->selectRaw('state, count(*) as n')->groupBy('state')->pluck('n', 'state');
        $first = $active->min('created');

        return [
            'worker' => $this->cache->has(self::HEARTBEAT),
            'approval' => $this->options->approvalAvailable(),
            'pending' => $stats->sum(),
            'labels' => $this->db->table('leaflow_labels')->whereNotNull('available')->count(),
            'labelErrors' => $this->db->table('leaflow_labels')->where('attempts', '>', 0)->count(),
            'queued' => (int) ($stats['pending'] ?? 0),
            'waiting' => (int) ($stats['waiting'] ?? 0),
            'retry' => (int) ($stats['retry'] ?? 0),
            'age' => $first ? max(0, time() - $first) : 0,
            'manual' => (clone $recent)->where('kind', 'post')->whereIn('state', ['match', 'manual', 'uncertain'])->count(),
            'failed' => (clone $recent)->where('state', 'error')->count(),
            'problem' => $this->rows()->where('state', 'retry')->latest('created')->value('problem')
                ?? $recent->where('state', 'error')->whereNotNull('problem')->latest('created')->value('problem'),
        ];
    }

    public function enqueue(string $kind, Discussion|CommentPost $model, User $actor, ?string $proposal, bool $manual = false): void
    {
        $target = ['kind' => $kind, 'target_id' => $model->id];
        if ($kind === 'post' && !$model->wasRecentlyCreated) {
            $manual = $manual || (bool) ($this->rows()->where($target)->value('manual') ?? true);
        }
        $this->rows()->upsert([$target + [
            'project' => $this->credentials->projectKey(),
            'revision' => bin2hex(random_bytes(16)), 'actor_id' => $actor->id,
            'manual' => $manual, 'proposal' => $proposal, 'digest' => $this->digest($model),
            'policy' => json_encode($this->options->reviewPolicy(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'problem' => null, 'state' => 'pending', 'job' => null, 'attempts' => 0, 'available' => time(), 'created' => time(),
        ]], ['kind', 'target_id']);
    }

    private function digest(Discussion|CommentPost $model): string
    {
        return hash('sha256', $model instanceof Discussion ? $model->title : (string) $model->getAttributes()['content']);
    }

    public function run(): int
    {
        $this->cache->put(self::HEARTBEAT, true, 180);
        if (!$this->options->moderation() || !$this->options->approvalAvailable()) {
            return 0;
        }

        $this->rows()->whereNotIn('state', self::ACTIVE)->where('created', '<', time() - 86400)->delete();
        $due = $this->rows()->whereIn('state', self::ACTIVE)->where('available', '<=', time())
            ->orderBy('available')->limit(50)->get();
        $processed = 0;
        foreach ($due as $row) {
            // Lease the job without holding a database lock during HTTP.
            if (!$this->rows()->where('revision', $row->revision)->where('available', '<=', time())
                ->update(['available' => time() + 90])) {
                continue;
            }
            try {
                $this->process($row);
            } catch (\Throwable $exception) {
                // A local listener can roll back publication after the cloud check succeeded.
                $this->log->error('Leaflow failed to apply moderation result', [
                    'kind' => $row->kind, 'target' => $row->target_id, 'exception_type' => get_class($exception),
                ]);
                $this->retry($row, 'publish');
            }
            $processed++;
        }

        $this->feedback->run();
        return $processed;
    }

    private function retry(object $row, string $problem): void
    {
        $this->rows()->where('revision', $row->revision)->update([
            'problem' => $problem, 'state' => 'retry', 'attempts' => $row->attempts + 1,
            'available' => time() + 15 * (2 ** min($row->attempts, 6)),
        ]);
    }

    private function target(object $row, bool $lock = false): Discussion|CommentPost|null
    {
        $query = $row->kind === 'title' ? Discussion::query() : Post::query()->where('type', 'comment');
        $model = ($lock ? $query->lockForUpdate() : $query)->find($row->target_id);
        if (!$model || $model->hidden_at || $row->digest !== $this->digest($model)) {
            return null;
        }
        if ($model instanceof CommentPost && (!$model->discussion || $model->discussion->hidden_at
            || ($row->kind === 'post') === (bool) $model->is_approved)) {
            return null;
        }

        return $model;
    }

    private function process(object $row): void
    {
        $record = fn () => $this->rows()->where('revision', $row->revision);
        $model = $this->target($row);
        if (!$model) {
            $record()->delete();
            return;
        }
        $policy = ReviewPolicy::parse($row->policy ?? ReviewPolicy::DEFAULTS);
        $findings = [];
        $assessment = null;
        $problem = null;
        try {
            $project = $this->credentials->projectKey();
            if (!$row->project || ($project && $row->project !== $project)) {
                $problem = 'project';
                $state = 'error';
            } elseif ($row->created < time() - 86400 || $row->attempts >= 4) {
                $problem = $row->problem ?? 'timeout';
                $state = 'error';
            } elseif (!$row->job) {
                $text = $row->proposal ?? $model->content;
                if ($model instanceof CommentPost && $model->number === 1) {
                    $text = $model->discussion->title."\n\n".$text;
                }
                [$job, $delay] = $this->cloud->submit($text, $row->revision, $policy);
                $record()->update(['job' => $job, 'problem' => null, 'state' => 'waiting', 'attempts' => 0, 'available' => time() + $delay]);
                return;
            } else {
                [$state, $delay, $findings, $assessment] = $this->cloud->poll($row->job, $policy);
                if ($state === 'waiting') {
                    $record()->update(['state' => 'waiting', 'problem' => null, 'attempts' => 0, 'available' => time() + $delay]);
                    return;
                }
            }
        } catch (\Throwable $exception) {
            $problem = $exception instanceof AuthenticationFailed ? 'access' : match ((int) $exception->getCode()) {
                401, 403 => 'access',
                400, 422 => 'request',
                429 => 'rate',
                default => 'cloud',
            };
            if ($row->attempts < 3) {
                $this->retry($row, $problem);
                return;
            }
            $state = 'error';
        }

        $this->db->transaction(function () use ($row, $record, $state, $problem, $findings, $assessment, $policy) {
            $model = $this->target($row, true);
            if (!$record()->lockForUpdate()->first()) {
                return;
            }
            if (!$model) {
                $record()->delete();
                return;
            }
            $actor = User::find($row->actor_id);
            if ($state === 'no_match' && !$row->manual && $actor) {
                if ($row->kind === 'post') {
                    $model->is_approved = true;
                    $model->save();
                    // Realtime reloads the actor from the database, so it needs a persisted user.
                    $this->events->dispatch(new PostWasApproved($model, $actor));
                } elseif ($row->kind === 'title' && $actor->can('rename', $model)) {
                    $model->rename($row->proposal)->save();
                    $this->dispatchEventsFor($model, $actor);
                } elseif ($row->kind === 'edit' && $actor->can('edit', $model)) {
                    $model->revise($row->proposal, $actor)->save();
                    $this->dispatchEventsFor($model, $actor);
                }
                $record()->delete();
                return;
            }
            $state = $state === 'no_match' ? 'manual' : $state;
            if ($row->kind === 'post') {
                $flag = Flag::where('post_id', $model->id)->where('type', 'approval')->first() ?? new Flag();
                $flag->post_id = $model->id;
                $flag->type = 'approval';
                $flag->created_at ??= \Carbon\Carbon::now();
                $flag->reason = 'leaflow';
                if ($assessment && $findings) {
                    $this->feedback->remember($model, $assessment, $findings, $policy);
                    $flag->reason = 'leaflow-review';
                }
                $flag->reason_detail = implode(',', [$state, ...$findings]);
                $flag->save();
            }
            $record()->update(['state' => $state, 'proposal' => null, 'policy' => null,
                'problem' => $state === 'error' ? ($problem ?? 'cloud') : null]);
        });
    }
}
