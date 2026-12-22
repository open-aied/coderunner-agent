<?php
defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_coderunner_agent';
$plugin->version   = 2026122201;  // LTI launches use the university Moodle's language.
$plugin->requires  = 2024100700;  // Moodle 4.5 (hooks of the CodeRunner Agent page)
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '0.4.0';
