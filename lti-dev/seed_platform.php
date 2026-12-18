<?php
// Seed the PLATFORM side (the simulated official Moodle) for the LTI dev test bed. DEVELOPMENT ONLY.
// Idempotent: safe to run again.
//
// Creates one course with a teacher and a student. The student has an idnumber so the
// lis.person_sourcedid claim (student number) can be observed on the tool side.

define('CLI_SCRIPT', true);
require('/var/www/html/moodle/config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/enrollib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once(__DIR__ . '/lib.php');

[$options] = cli_get_params(['tool-port' => 80]);

global $DB;

ltidev_allow_localhost_curl([(int) $options['tool-port']]);

$course = $DB->get_record('course', ['shortname' => 'PROG101']);
if (!$course) {
    $course = create_course((object) [
        'fullname' => 'Programming I (simulated official course)',
        'shortname' => 'PROG101',
        'category' => $DB->get_field_sql('SELECT MIN(id) FROM {course_categories}'),
    ]);
    cli_writeln("created course PROG101 (id {$course->id})");
}

$teacher = ltidev_upsert_user([
    'username' => 't.tanaka',
    'password' => getenv('LTI_DEV_PLATFORM_TEACHER_PASSWORD') ?: '',
    'firstname' => 'Taro',
    'lastname' => 'Tanaka',
    'email' => 't.tanaka@school.example',
    'idnumber' => 'T0001',
]);
ltidev_enrol($course->id, $teacher->id, 'editingteacher');

$student = ltidev_upsert_user([
    'username' => 's.suzuki',
    'password' => getenv('LTI_DEV_PLATFORM_STUDENT_PASSWORD') ?: '',
    'firstname' => 'Hanako',
    'lastname' => 'Suzuki',
    'email' => 's.suzuki@school.example',
    'idnumber' => 'S2026001',
]);
ltidev_enrol($course->id, $student->id, 'student');

cli_writeln("course PROG101 (id {$course->id}): teacher t.tanaka (id {$teacher->id}), student s.suzuki (id {$student->id})");
