<?php

namespace Leaflow\Cloud;

use Flarum\Discussion\Event\Renamed;
use Flarum\Discussion\Event\Saving as SavingDiscussion;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Revised;
use Flarum\Post\Event\Saving as SavingPost;

final class Moderate
{
    public function __construct(private Options $options, private Reviews $reviews) {}

    public function handle(SavingDiscussion|SavingPost $event): void
    {
        if (!$this->options->moderation()) {
            return;
        }

        $scope = $this->options->reviewPolicy()['scope'];
        $actor = $event->actor;
        if ($event instanceof SavingDiscussion) {
            $model = $event->discussion;
            if (!$model->exists || !$model->isDirty('title') || !in_array('edit', $scope, true)) {
                return;
            }
            $this->options->requireApproval();
            $proposal = $model->title;
            $this->defer($model, ['title', 'slug'], Renamed::class);
            $model->afterSave(fn ($discussion) => $this->reviews->enqueue('title', $discussion, $actor, $proposal));
            return;
        }

        $post = $event->post;
        if (!$post instanceof CommentPost || !$post->isDirty('content')) {
            return;
        }
        $kind = $post->exists ? 'edit' : ($post->discussion->first_post_id === null ? 'discussion' : 'reply');
        // A change to a pending post must supersede the pending check even if edits are excluded.
        if (!in_array($kind, $scope, true) && (!$post->exists || $post->is_approved)) {
            return;
        }
        $this->options->requireApproval();
        if (!$post->exists || !$post->is_approved) {
            // Preserve any human approval requirement already imposed by Flarum.
            $ability = $post->exists ? ($post->number === 1 ? 'startWithoutApproval' : 'replyWithoutApproval')
                : ($post->discussion->first_post_id === null ? 'startWithoutApproval' : 'replyWithoutApproval');
            $manual = !$actor->can($ability, $post->discussion);
            $post->is_approved = false;
            $post->afterSave(function (CommentPost $post) use ($actor, $manual) {
                if ($post->number === 1 && $post->discussion->is_approved) {
                    $post->discussion->is_approved = false;
                    $post->discussion->save();
                }
                $this->reviews->enqueue('post', $post, $actor, null, $manual);
            });
            return;
        }

        $proposal = (string) $post->content;
        $this->defer($post, ['content', 'edited_at', 'edited_user_id'], Revised::class);
        $post->afterSave(fn ($saved) => $this->reviews->enqueue('edit', $saved, $actor, $proposal));
    }

    private function defer($model, array $fields, string $eventClass): void
    {
        $attributes = $model->getAttributes();
        foreach ($fields as $field) {
            $attributes[$field] = $model->getRawOriginal($field);
        }
        $model->setRawAttributes($attributes);
        foreach ($model->releaseEvents() as $event) {
            if (!$event instanceof $eventClass) {
                $model->raise($event);
            }
        }
        $model->setRelation('leaflowPending', true);
    }
}
