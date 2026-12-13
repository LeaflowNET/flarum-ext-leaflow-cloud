<?php

namespace Leaflow\Cloud;

use Flarum\Foundation\ValidationException;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\Event\Saving;
use Flarum\Settings\SettingsRepositoryInterface;

final class Options
{
    public const DEFAULT_SORT = 'leaflow-cloud.default_sort';
    public const CONTINUE = 'leaflow-cloud.continue';
    public const FEED = 'leaflow-cloud.feed';
    public const MODERATION = 'leaflow-cloud.moderation';
    public const DATASET = 'leaflow-cloud.dataset';

    public function __construct(
        private SettingsRepositoryInterface $settings,
        private TranslatorInterface $translator,
        private Credentials $credentials,
        private \Flarum\Extension\ExtensionManager $extensions,
    ) {}

    public function approvalAvailable(): bool
    {
        return $this->extensions->isEnabled('flarum-approval');
    }

    public function requireApproval(): void
    {
        if (!$this->approvalAvailable()) {
            throw new ValidationException([self::MODERATION => $this->translator->trans('leaflow-cloud.admin.need_approval')]);
        }
    }

    public function reviewPolicy(): array
    {
        return ReviewPolicy::parse($this->settings->get(ReviewPolicy::KEY, ReviewPolicy::DEFAULTS));
    }

    public function moderation(): bool
    {
        return filter_var($this->settings->get(self::MODERATION), FILTER_VALIDATE_BOOLEAN);
    }

    public function feed(): bool
    {
        return filter_var($this->settings->get(self::FEED), FILTER_VALIDATE_BOOLEAN);
    }

    public function continuous(): bool
    {
        return $this->feed() && filter_var($this->settings->get(self::CONTINUE, '1'), FILTER_VALIDATE_BOOLEAN);
    }

    public function dataset(): string
    {
        return trim((string) $this->settings->get(self::DATASET));
    }

    public function handle(Saving $event): void
    {
        $settings = $event->settings;
        if (array_key_exists(ReviewPolicy::KEY, $settings) && $settings[ReviewPolicy::KEY] !== null) {
            try {
                ReviewPolicy::parse($settings[ReviewPolicy::KEY]);
            } catch (\InvalidArgumentException) {
                throw new ValidationException([ReviewPolicy::KEY => $this->translator->trans('leaflow-cloud.admin.invalid_rules')]);
            }
        }
        if (filter_var($settings[self::MODERATION] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->requireApproval();
        }
        if (array_key_exists(self::DATASET, $settings)) {
            $event->settings[self::DATASET] = trim((string) $settings[self::DATASET]);
        }
        $feed = filter_var($settings[self::FEED] ?? $this->feed(), FILTER_VALIDATE_BOOLEAN);
        if ($feed && (isset($settings[self::FEED]) || array_key_exists(self::DATASET, $settings))
            && !ServiceAccount::isUuid($event->settings[self::DATASET] ?? $this->dataset())) {
            throw new ValidationException([self::DATASET => $this->translator->trans('leaflow-cloud.admin.invalid_dataset')]);
        }
        foreach ([self::FEED, self::MODERATION] as $key) {
            if (filter_var($settings[$key] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                try {
                    $this->credentials->load();
                } catch (\Throwable) {
                    throw new ValidationException([$key => $this->translator->trans('leaflow-cloud.admin.credentials')]);
                }
            }
        }
    }
}
