<?php

use Flarum\Database\Migration;

return Migration::addColumns('leaflow_reviews', [
    'policy' => ['mediumText', 'nullable' => true],
    'problem' => ['string', 'length' => 32, 'nullable' => true],
]);
