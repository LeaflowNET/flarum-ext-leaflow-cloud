<?php

namespace Leaflow\Cloud;

use Flarum\Http\RequestUtil;
use Illuminate\Contracts\Cache\Repository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class RequestContext implements MiddlewareInterface
{
    private ?array $delivery = null;

    public function __construct(private Options $options, private Repository $cache, private EventDelivery $events) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $prior = $this->delivery;
        $actor = RequestUtil::getActor($request);
        $session = $request->getAttribute('session');
        if (!$actor->isGuest() && $this->options->feed()) {
            $viewer = 'u:'.$actor->id;
            $marker = 'leaflow.guest.'.$this->options->dataset();
            // SessionAuthenticator rotates the session ID on login but retains the pre-login marker.
            if ($session && $session->has('access_token') && ($source = $session->get($marker))) {
                $this->events->merge($source, $viewer);
                $session->forget($marker);
            }
            $receipt = $request->getHeaderLine('X-Leaflow-Receipt');
            if (preg_match('/^[0-9a-f]{32}$/D', $receipt)) {
                $data = $this->cache->get(self::key($this->options->dataset(), $viewer, $receipt));
                $this->delivery = $data ? $data + ['viewer' => $viewer] : null;
            }
        }
        try {
            return $handler->handle($request);
        } finally {
            $this->delivery = $prior;
        }
    }

    public static function key(string $dataset, string $viewer, string $receipt): string
    {
        return 'leaflow.delivery.'.hash('sha256', $dataset.':'.$viewer.':'.$receipt);
    }

    public function token(int $user, int $discussion): ?string
    {
        return $this->delivery && $this->delivery['viewer'] === 'u:'.$user && (int) $this->delivery['item_id'] === $discussion
            ? $this->delivery['attribution_token'] : null;
    }
}
