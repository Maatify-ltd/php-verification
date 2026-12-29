<?php

declare(strict_types=1);

// Loads the release verification classes without Composer: the tools must run from a clean checkout.

foreach (['ReleaseTarget', 'Workspace', 'ReleasePresentation', 'ReleaseArtifactVerifier', 'RetainedEvidence', 'PublicationFault', 'PublishedArtifactVerifier'] as $class) {
    require_once __DIR__ . '/' . $class . '.php';
}
