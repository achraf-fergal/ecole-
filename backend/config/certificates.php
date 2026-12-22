<?php

return [
    'template_version' => env('CERTIFICATE_TEMPLATE_VERSION', 'v2'),
    'legacy_template_version' => env('CERTIFICATE_LEGACY_TEMPLATE_VERSION', 'v1'),
    'templates' => [
        'v1' => 'certificates.course-completion-v1',
        'v2' => 'certificates.course-completion',
    ],
];
