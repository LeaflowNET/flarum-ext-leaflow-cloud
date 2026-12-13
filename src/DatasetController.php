<?php

namespace Leaflow\Cloud;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class DatasetController implements RequestHandlerInterface
{
    public function __construct(private Cloud $cloud) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();
        $create = $request->getMethod() === 'POST';
        try {
            if ($create) {
                $name = $request->getParsedBody()['name'] ?? null;
                if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 160) {
                    return new JsonResponse(['problem' => 'name'], 422);
                }

                return new JsonResponse($this->item($this->cloud->createDataset(trim($name))), 201);
            }

            $page = max(1, min(2147483647, (int) ($request->getQueryParams()['page'] ?? 1)));
            $data = $this->cloud->datasets($page);
            $items = array_map($this->item(...), $data['items']);
            $total = $data['pagination']['total_count'] ?? null;
            $more = $total === null ? count($items) === 50 : $page * 50 < $total;

            return new JsonResponse(compact('items', 'more'), 200, ['Cache-Control' => 'no-store']);
        } catch (\Throwable $e) {
            $problem = $e instanceof AuthenticationFailed ? $e->reason : match ($e->getCode()) {
                403 => $create ? 'create_denied' : 'list_denied',
                429 => 'limited',
                default => $create ? 'create_failed' : 'list_failed',
            };

            return new JsonResponse(compact('problem'), 422);
        }
    }

    private function item(array $row): array
    {
        if (!ServiceAccount::isUuid($row['id'] ?? null) || !is_string($row['name'] ?? null)) {
            throw new \RuntimeException('Malformed dataset.');
        }

        return ['id' => $row['id'], 'name' => $row['name']];
    }
}
