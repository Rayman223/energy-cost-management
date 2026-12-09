<?php

declare(strict_types=1);

/** @var string $energy */
$icon = match ($energy) {
    'electricity' => '⚡',
    'gas' => '🔥',
    'water' => '💧',
    default => '',
};
?>
<span class="energy-tab-icon" aria-hidden="true"><?= $this->e($icon) ?></span>
