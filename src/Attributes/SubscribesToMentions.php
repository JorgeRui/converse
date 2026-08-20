<?php

declare(strict_types=1);

namespace Laravel\Converse\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
readonly class SubscribesToMentions {}
