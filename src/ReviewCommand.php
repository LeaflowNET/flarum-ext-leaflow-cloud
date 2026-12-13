<?php

namespace Leaflow\Cloud;

use Flarum\Console\AbstractCommand;

final class ReviewCommand extends AbstractCommand
{
    public function __construct(private Reviews $reviews)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('leaflow:moderate')->setDescription('Submit and collect pending Leaflow moderation jobs');
    }

    protected function fire(): int
    {
        $this->info('Processed '.$this->reviews->run().' moderation tasks.');

        return 0;
    }
}
