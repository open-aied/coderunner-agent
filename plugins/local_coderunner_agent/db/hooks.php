<?php
defined('MOODLE_INTERNAL') || die();

$callbacks = [
    // "CodeRunner console" in the top navigation for teachers and admins.
    [
        'hook' => \core\hook\navigation\primary_extend::class,
        'callback' => [\local_coderunner_agent\hook_callbacks::class, 'primary_extend'],
    ],
    // The console as a choice for Site administration > Appearance > Navigation > Start page for users.
    [
        'hook' => \core_user\hook\extend_default_homepage::class,
        'callback' => [\local_coderunner_agent\hook_callbacks::class, 'extend_default_homepage'],
    ],
];
