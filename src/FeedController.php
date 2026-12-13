<?php

namespace Leaflow\Cloud;

use Flarum\Discussion\Discussion;
use Flarum\Http\RequestUtil;
use Flarum\Http\SlugManager;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

final class FeedController implements RequestHandlerInterface
{
    public function __construct(
        private Options $options,
        private Cloud $cloud,
        private Repository $cache,
        private SlugManager $slugs,
        private LoggerInterface $log,
        private Reactions $reactions,
        private Mutes $mutes,
        private EventDelivery $delivery,
        private \Illuminate\Contracts\Events\Dispatcher $events,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->options->feed()) {
            return new EmptyResponse(404);
        }
        $actor = RequestUtil::getActor($request);
        $actor->assertCan('viewForum');
        $user = $actor->isGuest() ? 'g:'.hash('sha256', $request->getAttribute('session')->getId()) : 'u:'.$actor->id;
        $data = (array) $request->getParsedBody();

        try {
            $route = $request->getAttribute('routeName');
            $feedback = $route === 'leaflow.feedback';
            $cost = $feedback && is_array($data['events'] ?? null) ? max(1, min(100, count($data['events']))) : 1;
            $bucket = 'leaflow.rate.'.hash('sha256', $route.':'.$user.':'.intdiv(time(), 60));
            $this->cache->add($bucket, 0, 65);
            if ($this->cache->increment($bucket, $cost) > ($feedback ? 600 : 60)) {
                return new EmptyResponse(429, ['Retry-After' => (string) (60 - time() % 60)]);
            }
            if ($feedback) {
                return $this->feedback($request, $actor, $user, $data);
            }
            $current = $data['current'] ?? null;
            if ($current !== null && (!is_string($current) || !preg_match('/^[1-9][0-9]{0,17}$/D', $current))) {
                return new EmptyResponse(400);
            }
            if ($request->getAttribute('routeName') === 'leaflow.reaction') {
                if (!$current || $actor->isGuest()) {
                    return new EmptyResponse(403);
                }
                $this->reactions->send((int) $actor->id, $current);
                return new EmptyResponse(204);
            }
            if ($current !== null && (!$this->options->continuous() || !Catalog::visible($actor)->whereKey($current)->exists())) {
                return new EmptyResponse(404);
            }
            if (!ServiceAccount::isUuid($data['session'] ?? null)) {
                return new EmptyResponse(400);
            }

            return $this->page($actor, $user, $data['session'], $current, (int) ($data['limit'] ?? 20));
        } catch (\Throwable $e) {
            $this->log->warning('Leaflow recommendations unavailable', ['exception_type' => get_class($e)]);
            return new JsonResponse(['unavailable' => true, 'items' => []], 503);
        }
    }

    private function page(User $actor, string $user, string $session, ?string $current, int $size): ResponseInterface
    {
        $dataset = $this->options->dataset();
        $sessionKey = hash('sha256', $user.':'.($current ? 'next' : 'home').':'.$session);
        $cacheKey = "leaflow.page.$dataset.$sessionKey";
        $page = $this->cache->get($cacheKey, []);
        $seen = $page['seen'] ?? [];
        $pending = $current ? [] : ($page['pending'] ?? []);
        $size = $current ? 1 : max(1, min(50, $size));
        if ($current) {
            $seen[] = $current;
        }
        $items = [];
        $more = true;
        // Visibility may have changed since the previous page cached these candidates.
        for ($attempt = 0; $attempt < 4 && count($items) < $size; $attempt++) {
            if (!$pending) {
                $body = ['scene' => $current ? 'next' : 'home', 'order' => 'recommended', 'user_id' => $user,
                    'session_id' => $sessionKey, 'limit' => $current ? 12 : 50];
                if ($current) {
                    $body['current_item_id'] = $current;
                    $body['exclude_item_ids'] = array_values(array_unique(array_slice($seen, -200)));
                }
                try {
                    $response = $this->cloud->recommendation($dataset, 'POST', 'feed', $body);
                } catch (\Throwable $e) {
                    if (!$items) throw $e;
                    break;
                }
                foreach ($response['items'] ?? [] as $item) {
                    $id = $item['item_id'] ?? null;
                    $token = $item['attribution_token'] ?? null;
                    if (is_string($id) && preg_match('/^[1-9][0-9]{0,17}$/D', $id) && is_string($token)
                        && $token !== '' && !in_array($id, $seen, true)) {
                        $pending[$id] = $token;
                    }
                }
                if (!$pending) {
                    $more = false;
                    break;
                }
            }
            $query = Catalog::visible($actor)->whereIn('discussions.id', array_keys($pending));
            if (!$actor->isGuest()) {
                $this->mutes->filter($query, $actor->id);
                $query->whereNotIn('discussions.id', fn ($sub) => $sub->select('discussion_id')->from('discussion_user')
                    ->where('user_id', $actor->id)->where('subscription', 'ignore'));
            }
            $this->events->dispatch(new SelectingDiscussions($query));
            $discussions = $query->get()->keyBy('id');
            foreach ($pending as $id => $token) {
                if (count($items) >= $size) break;
                unset($pending[$id]);
                $seen[] = (string) $id;
                if (!$discussion = $discussions->get($id)) continue;
                $receipt = bin2hex(random_bytes(16));
                $this->cache->put($this->receiptKey($user, $receipt), ['item_id' => (string) $id, 'attribution_token' => $token], 1800);
                $items[] = [
                    'id' => $id, 'title' => $discussion->title, 'receipt' => $receipt,
                    'slug' => $this->slugs->forResource(Discussion::class)->toSlug($discussion),
                    'replies' => max(0, $discussion->comment_count - 1),
                ];
            }
        }
        $this->cache->put($cacheKey, ['seen' => array_slice($seen, -1000), 'pending' => $current ? [] : $pending], 1800);
        return new JsonResponse(['items' => $items, 'more' => $more && count($items) > 0], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function receiptKey(string $user, string $receipt): string
    {
        return RequestContext::key($this->options->dataset(), $user, $receipt);
    }

    private function feedback(ServerRequestInterface $request, User $actor, string $user, array $data): ResponseInterface
    {
        $batch = array_key_exists('events', $data);
        $events = $batch ? $data['events'] : [$data];
        if (!is_array($events) || !array_is_list($events) || !$events || count($events) > 100) return new EmptyResponse(400);
        $valid = [];
        foreach ($events as $event) {
            $type = $event['type'] ?? null;
            if (!in_array($type, ['impression', 'click', 'share', 'complete', 'skip'], true)) return new EmptyResponse(400);
            $receipt = $event['receipt'] ?? null;
            if ($receipt !== null) {
                if (!is_string($receipt) || !preg_match('/^[0-9a-f]{32}$/D', $receipt)) return new EmptyResponse(400);
                $delivery = $this->cache->get($this->receiptKey($user, $receipt));
                if (!$delivery) {
                    if (!$batch) return new EmptyResponse(404);
                    continue;
                }
                $key = $receipt;
            } else {
                if ($type === 'click') return new EmptyResponse(400);
                $item = $event['item'] ?? null;
                $visit = $event['visit'] ?? null;
                if (!is_string($item) || !preg_match('/^[1-9][0-9]{0,17}$/D', $item) || !ServiceAccount::isUuid($visit)) {
                    return new EmptyResponse(400);
                }
                $delivery = ['item_id' => $item];
                $key = "$item:$visit";
            }
            if (isset($event['dwell_ms'])) {
                $ms = $event['dwell_ms'];
                if (!is_int($ms) || $ms < 0 || $ms > 86400000 || !in_array($type, ['impression','click','complete'], true)) {
                    return new EmptyResponse(400);
                }
                $delivery['dwell_ms'] = $ms;
            }
            $valid[$key.':'.$type] = $delivery + ['type' => $type];
        }
        if ($valid) {
            $public = Catalog::visible($actor)->whereIn('discussions.id', array_column($valid, 'item_id'))->pluck('discussions.id')->flip();
            foreach ($valid as $id => $body) {
                if (!$public->has($body['item_id'])) continue;
                $this->delivery->add($user, 'feedback', $id, $body);
                if ($actor->isGuest()) {
                    $request->getAttribute('session')->put('leaflow.guest.'.$this->options->dataset(), $user);
                }
            }
        }
        return new EmptyResponse(204);
    }
}
