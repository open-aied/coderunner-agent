<?php
defined('MOODLE_INTERNAL') || die();

$definitions = [
    // Per-user, per-minute counter for feedback requests (proxy::consume_feedback_quota()).
    'feedbackrate' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'ttl' => 180,
    ],
];
