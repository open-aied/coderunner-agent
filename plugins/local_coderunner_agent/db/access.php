<?php
defined('MOODLE_INTERNAL') || die();

$capabilities = [
    'local/coderunner_agent:viewdashboard' => [
        'riskbitmask'  => RISK_PERSONAL,
        'captype'      => 'read',
        'contextlevel' => CONTEXT_COURSE,
        'archetypes'   => [
            'editingteacher' => CAP_ALLOW,
            'manager'        => CAP_ALLOW,
        ],
    ],
    // Connect the course to the official Moodle over LTI (lti.php, docs/lti-1.3-integration.md §6.6).
    'local/coderunner_agent:managelti' => [
        'riskbitmask'  => RISK_CONFIG,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_COURSE,
        'archetypes'   => [
            'editingteacher' => CAP_ALLOW,
            'manager'        => CAP_ALLOW,
        ],
    ],
];
