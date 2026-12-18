<?php
// Seed the TOOL side (the CodeRunner Agent Moodle) for the LTI dev test bed. DEVELOPMENT ONLY.
// Idempotent: safe to run again.
//
// Run through scripts/lti-dev.sh seed, which passes the generated passwords as env vars.
//
// What it does (runbook docs/lti-1.3-integration.md §8.1 / §8.3, automated):
//   1. Enable auth_lti and enrol_lti.
//   2. Let curl reach the platform on localhost:<platform port>.
//   3. Create a tool-side teacher account (for trying the teacher self-service page lti.php).
//   4. Publish the course as an LTI Advantage resource (launches always go to the course page).
//   5. Create the draft course-level registration (the "prepare" step of spec §8.2) and print a
//      machine-readable line with its id, login URL and the course resource's uuid. scripts/lti-dev.sh
//      then adds the course tool on the platform with custom parameter id=<uuid> and runs the
//      "complete" step.

define('CLI_SCRIPT', true);
require('/var/www/html/moodle/config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/enrollib.php');
require_once($CFG->dirroot . '/auth/lti/auth.php');
require_once(__DIR__ . '/lib.php');

use enrol_lti\local\ltiadvantage\entity\application_registration;
use enrol_lti\local\ltiadvantage\repository\application_registration_repository;

[$options] = cli_get_params([
    'course' => 'test',
    'platform-port' => 8080,
    'registration-name' => 'CodeRunner Agent (PROG101)',
]);

global $DB;

// ── 1. Plugins ───────────────────────────────────────────────────────────────
\core\plugininfo\auth::enable_plugin('lti', 1);
\core\plugininfo\enrol::enable_plugin('lti', 1);
cli_writeln('enabled: auth_lti, enrol_lti');

// ── 2. curl ──────────────────────────────────────────────────────────────────
ltidev_allow_localhost_curl([(int) $options['platform-port']]);

// ── 3. Course + tool-side teacher ────────────────────────────────────────────
$course = $DB->get_record('course', ['shortname' => $options['course']], '*', MUST_EXIST);
$teacher = ltidev_upsert_user([
    'username' => 'ltidev_toolteacher',
    'password' => getenv('LTI_DEV_TOOL_TEACHER_PASSWORD') ?: '',
    'firstname' => 'Tool',
    'lastname' => 'Teacher',
    'email' => 'ltidev_toolteacher@example.com',
]);
ltidev_enrol($course->id, $teacher->id, 'editingteacher');
cli_writeln("tool teacher: {$teacher->username} (editingteacher in course '{$course->shortname}')");

// ── 4. Published resource ────────────────────────────────────────────────────
$name = "LTI dev: course {$course->shortname}";
$context = context_course::instance($course->id);
$plugin = enrol_get_plugin('lti');
$roleinstructor = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
$rolelearner = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
$resource = $DB->get_record_sql(
    "SELECT t.* FROM {enrol_lti_tools} t JOIN {enrol} e ON e.id = t.enrolid
      WHERE e.courseid = ? AND t.contextid = ? AND t.ltiversion = 'LTI-1p3'",
    [$course->id, $context->id],
    IGNORE_MULTIPLE
);
if (!$resource) {
    // Same defaults as the "Add" form in enrol/lti/lib.php (spec §5.3 / §8.3).
    $plugin->add_instance($course, [
        'name' => $name,
        'status' => ENROL_INSTANCE_ENABLED,
        'contextid' => $context->id,
        'ltiversion' => 'LTI-1p3',
        'roleinstructor' => $roleinstructor,
        'rolelearner' => $rolelearner,
        'provisioningmodelearner' => auth_plugin_lti::PROVISIONING_MODE_AUTO_ONLY,
        'provisioningmodeinstructor' => auth_plugin_lti::PROVISIONING_MODE_PROMPT_NEW_EXISTING,
        'gradesync' => 0,
        'gradesynccompletion' => 0,
        'membersync' => 0,
        'membersyncmode' => \enrol_lti\helper::MEMBER_SYNC_ENROL_AND_UNENROL,
        'maxenrolled' => 0,
        'enrolperiod' => 0,
        'enrolstartdate' => 0,
        'enrolenddate' => 0,
        'maildisplay' => 2,
        'institution' => '',
        'city' => '',
        'country' => '',
        'timezone' => '99',
        'lang' => $CFG->lang,
    ]);
    $resource = $DB->get_record('enrol_lti_tools', ['contextid' => $context->id, 'ltiversion' => 'LTI-1p3'],
        '*', IGNORE_MULTIPLE);
    cli_writeln("published: {$name}");
}
cli_writeln("  resource '{$name}': custom parameter  id={$resource->uuid}");

// ── 5. Course-level registration draft ───────────────────────────────────────
$repo = new application_registration_repository();
$registration = null;
foreach ($repo->find_all() as $candidate) {
    if ($candidate->get_name() === $options['registration-name']) {
        $registration = $candidate;
        break;
    }
}
if (!$registration) {
    $uniqueid = bin2hex(random_bytes(30));
    $registration = $repo->save(application_registration::create_draft($options['registration-name'], $uniqueid));
    cli_writeln("created draft registration '{$options['registration-name']}'");
}
cli_writeln("registration '{$registration->get_name()}' (#{$registration->get_id()}) is "
    . ($registration->is_complete() ? 'COMPLETE' : 'a DRAFT'));

// For scripts/lti-dev.sh: registration id, the login URL and the launch target the course tool needs.
$loginurl = new moodle_url('/enrol/lti/login.php', ['id' => $registration->get_uniqueid()]);
cli_writeln("LTIDEV_REGISTRATION {$registration->get_id()} " . $loginurl->out(false) . " {$resource->uuid}");
