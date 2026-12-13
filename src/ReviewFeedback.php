<?php

namespace Leaflow\Cloud;

use Flarum\Approval\Event\PostWasApproved;
use Flarum\Http\RequestUtil;
use Flarum\Post\Post;
use Flarum\Post\Event\Hidden;
use Flarum\Post\Event\Deleted;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ReviewFeedback implements RequestHandlerInterface
{
    public function __construct(private Options $options, private ConnectionInterface $db, private Cloud $cloud,
        private Credentials $credentials) {}

    private function rows()
    {
        return $this->db->table('leaflow_labels');
    }

    public function remember(Post $post, string $assessment, array $findings, array $policy): void
    {
        $rules = array_keys(ReviewPolicy::checks($policy)['rules'] ?? []);
        $checks = [];
        foreach ($findings as $label) {
            $custom = str_starts_with($label, '#');
            $key = $custom ? ($rules[(int) substr($label, 1) - 1] ?? null) : $label;
            if ($key) $checks[$label] = ['type' => $custom ? 'rules' : 'categories', 'key' => $key];
        }
        if (!$checks) return;
        $this->rows()->upsert([[
            'post_id' => $post->id, 'assessment' => $assessment, 'account' => $this->credentials->load()->id,
            'checks' => json_encode($checks, JSON_THROW_ON_ERROR), 'digest' => $this->digest($post),
            'expected' => null, 'event' => null, 'available' => null, 'attempts' => 0, 'created' => time(),
        ]], ['post_id']);
    }

    private function digest(Post $post): string
    {
        return hash('sha256', ($post->number === 1 ? $post->discussion?->title : '')."\0".($post->getAttributes()['content'] ?? ''));
    }

    public function decision(PostWasApproved|Hidden|Deleted $event): void
    {
        $post = $event->post;
        $actor = $event->actor;
        if (!$this->options->moderation() || !$actor || $actor->id === $post->user_id || !$actor->can('approve', $post)) return;
        $row = $this->rows()->where('post_id', $post->id)->first();
        if (!$row || $row->expected || $row->digest !== $this->digest($post)) return;
        $approved = $event instanceof PostWasApproved;
        $checks = json_decode($row->checks, true);
        // A rejection with multiple findings cannot tell us which one was correct.
        if (!$approved && ($post->is_approved || count($checks) !== 1)) return;
        $this->save($row, $checks, $approved ? 'no_match' : 'match');
    }

    private function save(object $row, array $checks, string $expected): void
    {
        $record = $this->rows()->where('post_id', $row->post_id)->where('assessment', $row->assessment);
        if ($expected !== 'explicit') {
            $record->whereNull('expected');
        }
        $record->update([
            'checks' => json_encode($checks, JSON_THROW_ON_ERROR), 'expected' => $expected,
            'event' => bin2hex(random_bytes(16)), 'available' => time(), 'attempts' => 0,
        ]);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->options->moderation()) return new EmptyResponse(404);
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();
        $post = Post::query()->whereVisibleTo($actor)->findOrFail((int) ($request->getQueryParams()['id'] ?? 0));
        $actor->assertCan('approve', $post);
        $data = (array) $request->getParsedBody();
        return $this->db->transaction(function () use ($post, $data) {
            $row = $this->rows()->where('post_id', $post->id)->lockForUpdate()->first();
            if (!$row || $row->digest !== $this->digest($post)) return new EmptyResponse(409);
            $checks = json_decode($row->checks, true);
            $label = $data['check'] ?? null;
            $expected = $data['expected'] ?? null;
            if (!is_string($label) || !isset($checks[$label]) || !in_array($expected, ['match','no_match','withdraw'], true)) {
                return new EmptyResponse(400);
            }
            $checks[$label]['expected'] = $expected;
            $this->save($row, $checks, 'explicit');
            return new JsonResponse(['saved' => true]);
        });
    }

    public function run(): void
    {
        $this->rows()->where('created', '<', time() - 30 * 86400)->delete();
        foreach ($this->rows()->where('available', '<=', time())->orderBy('available')->limit(20)->get() as $row) {
            $record = fn () => $this->rows()->where('post_id', $row->post_id)->where('event', $row->event);
            if (!$record()->where('available', '<=', time())->update(['available' => time() + 420])) continue;
            try {
                if ($row->account !== $this->credentials->load()->id) throw new \RuntimeException('Account changed');
                foreach (json_decode($row->checks, true) as $check) {
                    $expected = $check['expected'] ?? $row->expected;
                    if ($expected !== 'explicit') $this->cloud->label($row->assessment, $check['type'], $check['key'], $expected);
                }
                $record()->update(['available' => null, 'attempts' => 0]);
            } catch (\Throwable) {
                $record()->update(['available' => time() + 60 * (2 ** min($row->attempts, 7)), 'attempts' => $row->attempts + 1]);
            }
        }
    }
}
