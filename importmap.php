<?php

/**
 * Import map for the AssetMapper component. All JavaScript is served locally from
 * assets/ (no CDN), which allows a strict "script-src 'self'" Content-Security-Policy.
 */
return [
    'app' => [
        'path' => './assets/app.js',
        'entrypoint' => true,
    ],
    '@hotwired/stimulus' => [
        'path' => './assets/vendor/@hotwired/stimulus/stimulus.index.js',
    ],
];