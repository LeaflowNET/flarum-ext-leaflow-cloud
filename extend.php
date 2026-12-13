<?php

use Flarum\Extend;
use Leaflow\Cloud\AccountController;
use Leaflow\Cloud\DatasetController;
use Leaflow\Cloud\ReviewCommand;
use Leaflow\Cloud\FeedController;
use Leaflow\Cloud\Moderate;
use Leaflow\Cloud\Options;
use Leaflow\Cloud\SyncCommand;

$pendingEdit = fn () => [
    Flarum\Api\Schema\Boolean::make('leaflowPendingEdit')
        ->get(fn ($model) => $model->relationLoaded('leaflowPending')),
];

return [
    (new Extend\ServiceProvider())->register(Leaflow\Cloud\CloudProvider::class),
    (new Extend\Middleware('forum'))->add(Leaflow\Cloud\RequestContext::class),
    (new Extend\Middleware('api'))->add(Leaflow\Cloud\RequestContext::class),
    new Extend\Locales(__DIR__.'/locale'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/dist/admin.js')->css(__DIR__.'/admin.less'),
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/forum.less')
        ->route('/recommended', 'leaflow.recommended'),
    (new Extend\ApiResource(Flarum\Api\Resource\PostResource::class))->fields($pendingEdit),
    (new Extend\ApiResource(Flarum\Api\Resource\DiscussionResource::class))->fields($pendingEdit),
    (new Extend\Settings())
        ->default(Leaflow\Cloud\ReviewPolicy::KEY, Leaflow\Cloud\ReviewPolicy::DEFAULTS)
        ->default(Options::DEFAULT_SORT, '1')
        ->default(Options::CONTINUE, '1')
        ->serializeToForum('leaflowDefaultSort', Options::DEFAULT_SORT, fn ($value) => filter_var($value, FILTER_VALIDATE_BOOLEAN))
        ->serializeToForum('leaflowContinue', Options::CONTINUE, fn ($value) => filter_var($value, FILTER_VALIDATE_BOOLEAN))
        ->default(Options::FEED, '0')
        ->default(Options::MODERATION, '0')
        ->default(Options::DATASET, '')
        ->serializeToForum('leaflowFeed', Options::FEED, fn ($value) => filter_var($value, FILTER_VALIDATE_BOOLEAN)),
    (new Extend\SearchDriver(Flarum\Search\Database\DatabaseSearchDriver::class))
        ->addFilter(Flarum\Discussion\Search\DiscussionSearcher::class, Leaflow\Cloud\DiscussionIds::class),
    (new Extend\Routes('api'))
        ->post('/leaflow/reviews/{id}', 'leaflow.review.feedback', Leaflow\Cloud\ReviewFeedback::class)
        ->get('/leaflow/sync', 'leaflow.sync.status', Leaflow\Cloud\SyncController::class)
        ->post('/leaflow/sync', 'leaflow.sync.request', Leaflow\Cloud\SyncController::class)
        ->get('/leaflow/datasets', 'leaflow.datasets.list', DatasetController::class)
        ->post('/leaflow/datasets', 'leaflow.datasets.create', DatasetController::class)
        ->get('/leaflow/account', 'leaflow.account.status', AccountController::class)
        ->post('/leaflow/account', 'leaflow.account.save', AccountController::class)
        ->post('/leaflow/account/check', 'leaflow.account.check', AccountController::class)
        ->delete('/leaflow/account', 'leaflow.account.remove', AccountController::class)
        ->get('/leaflow/interests/{id}', 'leaflow.interests', Leaflow\Cloud\Interests::class)
        ->post('/leaflow/interests/{id}', 'leaflow.interests.change', Leaflow\Cloud\Interests::class)
        ->get('/leaflow/authors/{id}', 'leaflow.author', Leaflow\Cloud\AuthorController::class)
        ->post('/leaflow/authors/{id}', 'leaflow.author.change', Leaflow\Cloud\AuthorController::class)
        ->post('/leaflow/reaction', 'leaflow.reaction', FeedController::class)
        ->post('/leaflow/feed', 'leaflow.feed', FeedController::class)
        ->post('/leaflow/feedback', 'leaflow.feedback', FeedController::class),
    (new Extend\Event())
        ->listen(Flarum\Approval\Event\PostWasApproved::class, [Leaflow\Cloud\ReviewFeedback::class, 'decision'])
        ->listen(Flarum\Post\Event\Hidden::class, [Leaflow\Cloud\ReviewFeedback::class, 'decision'])
        ->listen(Flarum\Post\Event\Deleted::class, [Leaflow\Cloud\ReviewFeedback::class, 'decision'])
        ->listen(Flarum\Post\Event\Posted::class, Leaflow\Cloud\Comments::class)
        ->listen(Flarum\Approval\Event\PostWasApproved::class, Leaflow\Cloud\Comments::class)
        ->listen(Flarum\User\Event\Deleted::class, [Leaflow\Cloud\EventDelivery::class, 'erased'])
        ->listen(Flarum\Gdpr\Events\Erased::class, [Leaflow\Cloud\EventDelivery::class, 'erased'])
        ->listen('eloquent.saved: '.Flarum\Discussion\UserState::class, [Leaflow\Cloud\Reactions::class, 'subscription'])
        ->listen(Flarum\Likes\Event\PostWasLiked::class, Leaflow\Cloud\Reactions::class)
        ->listen(Flarum\Likes\Event\PostWasUnliked::class, Leaflow\Cloud\Reactions::class)
        ->listen(Flarum\Tags\Event\DiscussionWasTagged::class, Leaflow\Cloud\CatalogChanged::class)
        ->listen('eloquent.saved: '.Flarum\Tags\Tag::class, [Leaflow\Cloud\CatalogChanged::class, 'tagSaved'])
        ->listen('eloquent.deleting: '.Flarum\Tags\Tag::class, [Leaflow\Cloud\CatalogChanged::class, 'invalidateTag'])
        ->listen(Flarum\Discussion\Event\Renamed::class, Leaflow\Cloud\CatalogChanged::class)
        ->listen(Flarum\Settings\Event\Saving::class, Options::class)
        ->listen(Flarum\Discussion\Event\Saving::class, Moderate::class)
        ->listen(Flarum\Post\Event\Saving::class, Moderate::class),
    (new Extend\Console())
        ->command(Leaflow\Cloud\DoctorCommand::class)
        ->command(ReviewCommand::class)
        ->schedule(ReviewCommand::class, fn ($event) => $event->everyMinute()->withoutOverlapping(5))
        ->command(SyncCommand::class)
        ->schedule(SyncCommand::class, fn ($event) => $event->everyMinute()->withoutOverlapping(60)),
];
