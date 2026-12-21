<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

// Coding style baseline: non-risky PHP-FIG PER Coding Style preset supported
// by PHP-CS-Fixer (std-php-coding-style 1.1.0). Both `composer format` and
// `composer format:check` use this exact configuration.
//
// Every PHP file of the repository is covered, including the historical experiment scripts under
// docs/verification-package-evidence (absent from a distributed archive, hence the existence filter). The one file left
// out is .agents/helpers/maatify-governance-context.php: it is an operational asset pinned by a recorded SHA-256 in the
// Standards Manifest and must stay byte-for-byte as pinned. FormatterCoverageTest keeps this list honest.
$directories = array_filter(
    [
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/scripts',
        __DIR__ . '/examples',
        __DIR__ . '/docs/verification-package-evidence',
    ],
    is_dir(...),
);
$finder = Finder::create()
    ->in($directories)
    ->append([__FILE__])
    ->name('*.php');

return (new Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@PER-CS3x0' => true,
    ])
    ->setFinder($finder);
