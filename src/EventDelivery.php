<?php

namespace Leaflow\Cloud;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Contracts\Cache\Repository;
use Psr\Log\LoggerInterface;

final class EventDelivery
{
    public function __construct(private Options $options, private ConnectionInterface $db, private Cloud $cloud,
        private Repository $cache, private LoggerInterface $log) {}

    private function rows()
    {
        return $this->db->table('leaflow_events')->where('dataset', $this->options->dataset());
    }

    public function add(string $viewer, string $kind, string $key, array $body, ?int $post = null): string
    {
        $dataset = $this->options->dataset();
        $id = hash('sha256', "$dataset/$viewer/$kind/$key");
        if ($kind === 'feedback') {
            if ($this->cache->has('leaflow.sent.'.$id)) return $id;
            $body += ['user_id' => $viewer, 'id' => $id];
        }
        $this->db->table('leaflow_events')->insertOrIgnore([
            'id' => $id, 'dataset' => $dataset, 'viewer' => $viewer, 'kind' => $kind,
            'item' => $body['item_id'] ?? null, 'post' => $post,
            'payload' => json_encode($body, JSON_THROW_ON_ERROR), 'available' => time(), 'created' => time(),
        ]);
        return $id;
    }

    // Only the latest native state needs delivery. A new event ID protects it from an older response.
    public function state(int $user, string $item, string $kind, bool $enabled, ?string $token): void
    {
        $dataset = $this->options->dataset();
        $viewer = 'u:'.$user;
        $id = bin2hex(random_bytes(16));
        $body = [
            'id' => $id, 'user_id' => $viewer, 'item_id' => $item, 'type' => ($enabled ? '' : 'un').$kind,
            'revision' => (int) (microtime(true) * 1000000),
        ];
        if ($token) $body['attribution_token'] = $token;
        $this->db->table('leaflow_events')->upsert([[
            'id' => $id, 'state_key' => "$dataset/$viewer/$kind/$item", 'dataset' => $dataset,
            'viewer' => $viewer, 'kind' => 'feedback', 'item' => $item, 'payload' => json_encode($body, JSON_THROW_ON_ERROR),
            'created' => time(), 'available' => time(), 'attempts' => 0,
        ]], ['state_key'], ['id', 'payload', 'created', 'available', 'attempts']);
    }

    public function merge(string $guest, string $member): void
    {
        if (!preg_match('/^g:[a-f0-9]{64}$/D', $guest)) return;
        $this->add($member, 'merge', $guest, ['source_user_id' => $guest, 'target_user_id' => $member]);
    }

    public function erased(object $event): void
    {
        $user = (int) $event->user->id;
        if (!$user) return;
        $this->db->table('leaflow_preferences')->where('user_id', $user)->delete();
        $this->db->table('leaflow_preferences')->where('dimension', 'authors')->where('target', $user)
            ->update(['enabled' => false, 'available' => time(), 'event' => bin2hex(random_bytes(16))]);
        $viewer = 'u:'.$user;
        $this->db->table('leaflow_events')->where('viewer', $viewer)->delete();
        if (ServiceAccount::isUuid($this->options->dataset())) {
            $this->add($viewer, 'erase', 'reset', []);
        }
    }

    public function run(): void
    {
        if (!$this->options->feed()) return;
        for ($i = 0; $i < 10; ++$i) {
            if ($this->flush() < 100) break;
        }
        $this->identities('merge');
        $this->erasePending();
    }

    public function erasePending(): void
    {
        if ($this->options->feed()) {
            $this->identities('erase');
        }
    }

    private function identities(string $kind): void
    {
        foreach ($this->rows()->where('kind', $kind)->where('available', '<=', time())->orderBy('available')->limit(50)->get() as $row) {
            $payload = json_decode($row->payload, true);
            if ($row->kind === 'merge' && $this->rows()->where('viewer', $payload['source_user_id'])->exists()) continue;
            if (!$this->claim($row)) continue;
            try {
                $this->cloud->recommendation($row->dataset, $row->kind === 'merge' ? 'POST' : 'DELETE',
                    $row->kind === 'merge' ? 'users:merge' : 'users/'.rawurlencode($row->viewer),
                    $row->kind === 'merge' ? $payload : null);
                $this->rows()->where('id', $row->id)->delete();
            } catch (\Throwable $e) {
                $this->retry([$row], $e);
            }
        }
    }

    private function claim(object $row): bool
    {
        return (bool) $this->rows()->where('id', $row->id)->where('available', '<=', time())->update(['available' => time() + 90]);
    }

    public function flushLike(int $user, string $item): void
    {
        $this->flush($this->options->dataset()."/u:$user/like/$item");
    }

    private function flush(?string $stateKey = null): int
    {
        $query = $this->rows()->where('kind', 'feedback')->where('available', '<=', time());
        if ($stateKey !== null) $query->where('state_key', $stateKey);
        // Shrink retry batches to isolate invalid events.
        $attempts = (clone $query)->min('attempts');
        if ($attempts === null) return 0;
        $limit = max(1, 100 >> min(7, (int) $attempts));
        $rows = $query->where('attempts', $attempts)->orderBy('created')->limit($limit)->get();
        if ($rows->isEmpty()) return 0;
        $public = Catalog::visible()->whereIn('discussions.id', $rows->pluck('item'))->pluck('discussions.id')->flip();
        $batch = [];
        foreach ($rows as $row) {
            if (!$this->claim($row)) continue;
            if (!$public->has($row->item) || ($row->post && !$this->db->table('posts')->where('id', $row->post)
                ->whereNull('hidden_at')->where('is_private', false)->where('is_approved', true)->exists())) {
                $this->rows()->where('id', $row->id)->delete();
                continue;
            }
            $batch[] = $row;
        }
        if ($batch) $this->deliver($batch);
        return count($rows);
    }

    private function deliver(array $rows): void
    {
        $body = array_map(fn ($r) => json_decode($r->payload, true), $rows);
        try {
            $this->cloud->recommendation($this->options->dataset(), 'POST', 'feedback:batchRecord', ['events' => $body]);
        } catch (\Throwable $e) {
            $this->retry($rows, $e);
            return;
        }
        foreach ($rows as $row) {
            if (!$row->state_key) $this->cache->put('leaflow.sent.'.$row->id, true, 86400);
        }
        $this->rows()->whereIn('id', array_column($rows, 'id'))->delete();
    }

    private function retry(array $rows, \Throwable $error): void
    {
        $this->log->warning('Leaflow event delivery failed', ['status' => $error->getCode(), 'count' => count($rows)]);
        foreach ($rows as $row) {
            $record = $this->rows()->where('id', $row->id);
            if ($row->kind === 'feedback' && !$row->state_key && $row->created < time() - 86400) {
                $record->delete();
                continue;
            }
            $record->update(['available' => time() + 15 * (2 ** min(8, $row->attempts)), 'attempts' => $row->attempts + 1]);
        }
    }
}
