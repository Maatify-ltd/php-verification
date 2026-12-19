<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

// Coding style baseline: non-risky PHP-FIG PER Coding Style preset supported
// by PHP-CS-Fixer (std-php-coding-style 1.1.0). Both `composer format` and
// `composer format:check` use this exact configuration.
$finder = Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/scripts', __DIR__ . '/examples'])
    ->append([__FILE__])
    ->name('*.php');

return (new Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@PER-CS3x0' => true,
    ])
    ->setFinder($finder);
