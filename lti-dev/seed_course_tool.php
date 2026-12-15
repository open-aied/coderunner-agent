<?php
// Add the CodeRunner Agent as a course-level LTI 1.3 tool on the PLATFORM side. DEVELOPMENT ONLY.
//
// Does what the course teacher does in the official Moodle (spec §8.2 step 2:
// course > More > LTI External tools > Add tool), with the values from the teacher sheet of
// scripts/lti-course-tool.sh prepare. Idempotent: a tool with the same name in the course is updated
// and keeps its client ID.
//
// Run through scripts/lti-dev.sh seed, which passes the tool's public key in LTI_DEV_TOOL_PUBLIC_KEY.
// Prints "LTIDEV_COURSE_TOOL <client ID> <typeid> <course id>" for that script.

define('CLI_SCRIPT', true);
require('/var/www/html/moodle/config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/mod/lti/locallib.php');

[$options] = cli_get_params([
    'course' => 'PROG101',
    'teacher' => 't.tanaka',
    'name' => '',
    'tool' => 'http://localhost',
    'loginurl' => '',
]);

global $DB;

$publickey = trim((string) getenv('LTI_DEV_TOOL_PUBLIC_KEY'));
if ($options['name'] === '' || $options['loginurl'] === '' || strpos($publickey, 'BEGIN PUBLIC KEY') === false) {
    cli_error('--name, --loginurl and LTI_DEV_TOOL_PUBLIC_KEY are required; run scripts/lti-dev.sh seed');
}

$course = $DB->get_record('course', ['shortname' => $options['course']], '*', MUST_EXIST);
$teacher = $DB->get_record('user', ['username' => $options['teacher']], '*', MUST_EXIST);

$tool = rtrim($options['tool'], '/');
$launch = $tool . '/enrol/lti/launch.php';
$deeplink = $tool . '/enrol/lti/launch_deeplink.php';

// The same fields as the teacher sheet (local_cra_cli_teacher_sheet in cli/lti_course_tool.php).
$config = (object) [
    'lti_typename' => $options['name'],
    'lti_toolurl' => $launch,
    'lti_description' => '',
    'lti_ltiversion' => LTI_VERSION_1P3,
    'lti_keytype' => LTI_RSA_KEY,
    'lti_publickey' => $publickey,
    'lti_publickeyset' => '',
    'lti_initiatelogin' => $options['loginurl'],
    'lti_redirectionuris' => $launch . "\n" . $deeplink,
    'lti_launchcontainer' => LTI_LAUNCH_CONTAINER_WINDOW,
    'lti_contentitem' => 1,
    'lti_toolurl_ContentItemSelectionRequest' => $deeplink,
    'lti_coursevisible' => LTI_COURSEVISIBLE_ACTIVITYCHOOSER,   // hidden field on the course tool form
    'lti_sendname' => LTI_SETTING_ALWAYS,
    'lti_sendemailaddr' => LTI_SETTING_ALWAYS,
    'lti_acceptgrades' => LTI_SETTING_DELEGATE,
    'lti_forcessl' => 0,
    'lti_customparameters' => '',
    'ltiservice_gradesynchronization' => 1,                      // "Use this service for grade sync only"
];

$existing = $DB->get_record('lti_types', ['course' => $course->id, 'name' => $options['name']], '*', IGNORE_MULTIPLE);
if ($existing) {
    $config->lti_clientid = $existing->clientid;
    lti_update_type((object) ['id' => $existing->id], $config);
    $typeid = (int) $existing->id;
    cli_writeln("course tool '{$options['name']}' updated in {$course->shortname} (typeid {$typeid})");
} else {
    $type = (object) ['state' => LTI_TOOL_STATE_CONFIGURED, 'course' => $course->id, 'createdby' => $teacher->id];
    $typeid = (int) lti_add_type($type, $config);
    cli_writeln("course tool '{$options['name']}' added to {$course->shortname} by {$teacher->username} (typeid {$typeid})");
}

$clientid = $DB->get_field('lti_types', 'clientid', ['id' => $typeid], MUST_EXIST);
cli_writeln("LTIDEV_COURSE_TOOL {$clientid} {$typeid} {$course->id}");
