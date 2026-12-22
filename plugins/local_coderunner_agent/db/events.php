<?php
defined('MOODLE_INTERNAL') || die();

$observers = [
    // Keep the LTI claims auth_lti drops (student number, platform username). §6.2.
    [
        'eventname' => '\core\event\user_loggedin',
        'callback' => '\local_coderunner_agent\lti\identity_observer::user_loggedin',
    ],
    [
        'eventname' => '\core\event\user_deleted',
        'callback' => '\local_coderunner_agent\lti\identity_observer::user_deleted',
    ],
    // Forget the course's console switches (Agent panel on/off).
    [
        'eventname' => '\core\event\course_deleted',
        'callback' => '\local_coderunner_agent\course_settings::course_deleted',
    ],
];
