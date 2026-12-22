<?php
// Demo helper for the PLATFORM side (simulated official Moodle). DEVELOPMENT ONLY.
// Called by scripts/lti-demo.sh.
//
//   --action=reset                 delete the external-tool activities in PROG101, restore the
//                                  demo users' names/emails, log everyone out
//   --action=rename --firstname=X  rename the student (and log them out, because the platform
//                                  only sends the name cached in the student's session)

define('CLI_SCRIPT', true);
require('/var/www/html/moodle/config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/course/lib.php');

[$options] = cli_get_params(['action' => '', 'firstname' => '']);

global $DB;

$demousers = [
    't.tanaka' => ['firstname' => 'Taro', 'lastname' => 'Tanaka', 'email' => 't.tanaka@school.example'],
    's.suzuki' => ['firstname' => 'Hanako', 'lastname' => 'Suzuki', 'email' => 's.suzuki@school.example'],
];

if ($options['action'] === 'reset') {
    $course = $DB->get_record('course', ['shortname' => 'PROG101'], '*', MUST_EXIST);
    $removed = 0;
    foreach (get_coursemodules_in_course('lti', $course->id) as $cm) {
        course_delete_module($cm->id);
        $removed++;
    }
    foreach ($demousers as $username => $fields) {
        $user = $DB->get_record('user', ['username' => $username], '*', MUST_EXIST);
        user_update_user((object) (['id' => $user->id] + $fields), false, false);
        \core\session\manager::kill_user_sessions($user->id);
    }
    cli_writeln("platform: removed {$removed} external tool activit" . ($removed === 1 ? 'y' : 'ies')
        . ' from PROG101, restored demo users, logged them out');
    exit(0);
}

if ($options['action'] === 'rename') {
    if (trim($options['firstname']) === '') {
        cli_error('--firstname is required');
    }
    $user = $DB->get_record('user', ['username' => 's.suzuki'], '*', MUST_EXIST);
    user_update_user((object) ['id' => $user->id, 'firstname' => $options['firstname']], false, false);
    \core\session\manager::kill_user_sessions($user->id);
    cli_writeln("platform: s.suzuki is now '{$options['firstname']} {$user->lastname}' and has been logged out");
    exit(0);
}

cli_error("unknown --action={$options['action']}");
