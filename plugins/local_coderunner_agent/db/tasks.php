<?php
defined('MOODLE_INTERNAL') || die();

$tasks = [
    // Delete course LTI connections that were started but never completed (docs/lti-1.3-integration.md §6.6).
    [
        'classname' => '\\local_coderunner_agent\\task\\delete_stale_lti_drafts',
        'blocking' => 0,
        'minute' => 'R',
        'hour' => '3',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
];
