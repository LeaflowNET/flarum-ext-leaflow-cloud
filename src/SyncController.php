<?php

namespace Leaflow\Cloud;

use Flarum\Http\RequestUtil;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SyncController implements RequestHandlerInterface
{
    public function __construct(private Options $options, private ConnectionInterface $db) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();
        $dataset = $this->options->dataset();
        $headers = ['Cache-Control' => 'no-store'];
        if (!$this->options->feed() || !ServiceAccount::isUuid($dataset)) {
            return new JsonResponse(['state' => 'off'], 200, $headers);
        }
        $progress = fn () => $this->db->table('leaflow_sync_state')->where('dataset', $dataset);
        if ($request->getMethod() === 'POST') {
            if (($request->getParsedBody()['dataset'] ?? '') !== $dataset) {
                return new JsonResponse(['problem' => 'save_first'], 422);
            }
            $this->db->table('leaflow_sync_state')->insertOrIgnore(['dataset' => $dataset]);
            $progress()->where(fn ($q) => $q->where('state', '<>', 'running')->orWhere('heartbeat', '<', time() - 180))
                ->update(['state' => 'requested', 'replay' => true, 'cursor' => 0, 'processed' => 0]);
        }
        $row = $progress()->first();
        $entries = $this->db->table('leaflow_items')->where('dataset', $dataset);
        $approved = Catalog::visible();
        $withdrawals = (clone $entries)->whereNotIn('discussion_id', (clone $approved)->select('discussions.id'));
        $synced = $entries->where('synced', true)->select('discussion_id');
        $params = $request->getQueryParams();
        $group = $params['group'] ?? null;
        if (in_array($group, ['synced', 'pending', 'withdraw'], true)) {
            $offset = max(0, (int) ($params['offset'] ?? 0));
            $items = $group === 'withdraw'
                ? $withdrawals->orderBy('discussion_id')->offset($offset)->limit(10)->get(['discussion_id as id'])
                : $approved->whereIn('discussions.id', $synced, 'and', $group === 'pending')
                    ->orderByDesc('discussions.id')->offset($offset)->limit(10)->get(['discussions.id', 'discussions.title']);
            return new JsonResponse(['items' => $items->all()], 200, $headers);
        }

        $signals = $retries = 0;
        foreach (['leaflow_interests', 'leaflow_follows', 'leaflow_reactions', 'leaflow_mutes', 'leaflow_events'] as $table) {
            $jobs = $this->db->table($table)->where('dataset', $dataset)->whereNotNull('available');
            $signals += (clone $jobs)->count();
            $retries += $jobs->where('attempts', '>', 0)->count();
        }
        $total = (clone $approved)->count();
        $count = $approved->whereIn('discussions.id', $synced)->count();
        $state = $row->state ?? 'waiting';
        if ($state === 'running' && $row->heartbeat < time() - 180) {
            $state = 'failed';
        }

        return new JsonResponse([
            'signals' => $signals, 'retries' => $retries,
            'worker' => ($row->heartbeat ?? 0) > time() - 180,
            'state' => $state, 'count' => $count, 'total' => $total, 'pending' => max(0, $total - $count),
            'withdraw' => $withdrawals->count(), 'withdrawn' => $row->withdrawn ?? 0,
            'last' => $row->completed ?? 0, 'error' => $row->error ?? 0,
            'replaying' => (bool) ($row->replay ?? false), 'processed' => $row->processed ?? 0,
        ], 200, $headers);
    }
}
