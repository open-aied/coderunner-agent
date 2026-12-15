<?php
// Shared helpers for the LTI dev seed scripts. DEVELOPMENT ONLY.
// Included by seed_tool.php and seed_platform.php after Moodle's config.php.

defined('MOODLE_INTERNAL') || die();

// Updating a seeded user's password makes Moodle send a "password changed" mail, which fails
// on these localhost sites (no valid noreply address) and prints a misleading "Error:" line.
// Seeding never needs mail, so switch it off for this CLI run only.
$CFG->noemailever = true;

/**
 * Let Moodle's curl reach the other Moodle on localhost.
 *
 * By default Moodle blocks localhost / 127.0.0.0/8 / ::1 and only allows ports 80 and 443.
 * In the dev test bed both Moodles live on localhost, so the tool's server-side LTI calls to the
 * platform (JWKS, token) would be rejected with "The URL is blocked".
 * Production must NOT do this; see docs/lti-1.3-integration.md §7.2.
 *
 * @param int[] $ports extra ports to allow
 */
function ltidev_allow_localhost_curl(array $ports): void {
    $remove = ['localhost', '127.0.0.0/8', '0000::1', '::1'];
    $blocked = array_map('trim', preg_split('/\R/', (string) get_config('core', 'curlsecurityblockedhosts')));
    $kept = array_values(array_filter($blocked, fn($h) => $h !== '' && !in_array($h, $remove, true)));
    set_config('curlsecurityblockedhosts', implode("\n", $kept));

    // An empty allowed-port list means "all ports"; only extend a non-empty list.
    $allowed = array_values(array_filter(
        array_map('trim', preg_split('/\R/', (string) get_config('core', 'curlsecurityallowedport'))),
        'strlen'
    ));
    if ($allowed) {
        foreach ($ports as $port) {
            if (!in_array((string) $port, $allowed, true)) {
                $allowed[] = (string) $port;
            }
        }
        set_config('curlsecurityallowedport', implode("\n", $allowed));
    }
    cli_writeln('curl security: unblocked localhost; allowed ports = ' . ($allowed ? implode(',', $allowed) : 'all'));
}

/**
 * Create a manual-auth user, or update the existing one (including its password).
 *
 * @param array $fields username, password, firstname, lastname, email, idnumber
 * @return stdClass the user record
 */
function ltidev_upsert_user(array $fields): stdClass {
    global $CFG, $DB;
    require_once($CFG->dirroot . '/user/lib.php');

    if (empty($fields['password'])) {
        throw new coding_exception("Missing password for {$fields['username']}; run scripts/lti-dev.sh seed");
    }
    $existing = $DB->get_record('user', ['username' => $fields['username'], 'mnethostid' => $CFG->mnet_localhost_id]);
    if ($existing) {
        $fields['id'] = $existing->id;
        user_update_user((object) $fields, true, false);
        $userid = $existing->id;
    } else {
        $fields += ['auth' => 'manual', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id];
        $userid = user_create_user((object) $fields, true, false);
    }
    return core_user::get_user($userid, '*', MUST_EXIST);
}

/**
 * Enrol a user in a course through the manual enrolment instance with the given role.
 */
function ltidev_enrol(int $courseid, int $userid, string $roleshortname): void {
    global $DB;
    $roleid = $DB->get_field('role', 'id', ['shortname' => $roleshortname], MUST_EXIST);
    if (!enrol_try_internal_enrol($courseid, $userid, $roleid)) {
        throw new moodle_exception("Could not enrol user {$userid} in course {$courseid} (manual enrolment disabled?)");
    }
}
