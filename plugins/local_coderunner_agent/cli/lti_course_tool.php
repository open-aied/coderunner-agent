<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Register a course-level LTI 1.3 tool of the official Moodle with this site (enrol_lti), in two steps.
 * The logic lives in \local_coderunner_agent\lti\course_tool_registration, shared with lti.php.
 *
 * A course tool gets its client ID only after the teacher saves it, so registration takes two steps:
 *   1. prepare  → draft registration + the values the teacher types into the course tool form
 *   2. complete → client ID and deployment ID from the saved course tool finish the registration
 *
 * See docs/lti-1.3-integration.md §8.
 *
 * @package    local_coderunner_agent
 * @copyright  2026 CodeRunner Agent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/filelib.php');

use local_coderunner_agent\lti\course_tool_registration;

$usage = <<<EOT
Register a course-level LTI 1.3 tool of the official Moodle (two steps).
Teachers do the same in the course: More > Connect to the university Moodle (lti.php).

Usage:
  lti_course_tool.php --prepare --name="PROG101 2027"
      Create a draft registration and print what the teacher enters in the official Moodle:
      course > More > LTI External tools > Add tool.
  lti_course_tool.php --complete --regid=N --platform=https://lms.example --clientid=X --deploymentid=Y
      Finish the registration with the values shown after the teacher saved the course tool:
      client ID on its edit page, deployment ID = typeid in that page's URL.
  lti_course_tool.php --show --regid=N
      Print the teacher sheet of a registration again.
  lti_course_tool.php --list
      List registrations and the published LTI 1.3 resources (the id=<uuid> custom parameter).
  lti_course_tool.php --publickey
      Print this site's LTI public key (PEM), for the course tool's "Public key" field.

Options:
  --name          Label for the registration (course name), only used on this site
  --platform      Official Moodle wwwroot, e.g. https://lms.example (= issuer)
  --clientid      Client ID shown on the saved course tool's edit page
  --deploymentid  typeid in the course tool edit page URL (coursetooledit.php?course=…&typeid=…)
  -h, --help      Show this help
EOT;

[$options, $unrecognised] = cli_get_params([
    'prepare' => false, 'complete' => false, 'show' => false, 'list' => false, 'publickey' => false,
    'name' => '', 'regid' => 0, 'platform' => '', 'clientid' => '', 'deploymentid' => '', 'help' => false,
], ['h' => 'help']);

if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'admin', implode(PHP_EOL . '  ', $unrecognised)));
}
$actions = array_keys(array_filter(array_intersect_key($options,
    array_flip(['prepare', 'complete', 'show', 'list', 'publickey']))));
if ($options['help'] || count($actions) !== 1) {
    echo $usage . PHP_EOL;
    exit($options['help'] ? 0 : 2);
}

$service = new course_tool_registration();

try {
    switch ($actions[0]) {
        case 'publickey':
            echo course_tool_registration::public_key();
            break;

        case 'prepare':
            if (trim($options['name']) === '') {
                cli_error('--name is required, e.g. --name="PROG101 2027"');
            }
            $draft = $service->create_draft($options['name'], null, (int) get_admin()->id);
            cli_writeln("Draft registration {$draft->get_id()} created: {$draft->get_name()}");
            cli_writeln('');
            local_cra_cli_teacher_sheet($service, $draft->get_id());
            break;

        case 'show':
            local_cra_cli_teacher_sheet($service, (int) $options['regid']);
            break;

        case 'complete':
            $regid = (int) $options['regid'];
            $result = $service->complete($regid, $options['platform'], $options['clientid'], $options['deploymentid'],
                false);
            $summary = $service->summary($service->get_registration($regid));
            if (!$result->deploymentcreated) {
                cli_writeln("Deployment {$options['deploymentid']} already exists.");
            }
            cli_writeln("Registration {$regid} complete: issuer {$summary->platform}, client ID {$summary->clientid}, "
                . 'deployment ' . implode(', ', $summary->deploymentids) . '.');
            if ($result->check->ok) {
                cli_writeln('OK: ' . $result->check->message);
                exit(0);
            }
            cli_writeln('WARNING: ' . $result->check->message);
            cli_writeln('  Launches will fail until this works. Rerun --complete to check again.');
            exit(1);

        case 'list':
            local_cra_cli_list($service);
            break;
    }
} catch (moodle_exception $e) {
    cli_error($e->getMessage());
}
exit(0);

/**
 * Print the values the teacher enters in the official Moodle's course tool form.
 *
 * @param course_tool_registration $service
 * @param int $regid
 */
function local_cra_cli_teacher_sheet(course_tool_registration $service, int $regid): void {
    $registration = $service->get_registration($regid);
    $sheet = $service->teacher_sheet($registration, '');
    cli_writeln('── For the teacher: official Moodle > course > More > LTI External tools > Add tool ──');
    // Label and value on separate lines: Japanese labels do not line up in a padded column.
    foreach ($sheet as $row) {
        cli_writeln($row['label']);
        if (strpos($row['label'], 'カスタムパラメータ') === 0) {
            cli_writeln('    id=<uuid> from --list to fix where launches go, or empty to choose per activity (Deep Linking)');
            continue;
        }
        foreach (explode("\n", $row['value']) as $line) {
            cli_writeln('    ' . $line);
        }
    }
    cli_writeln('');
    cli_writeln('── After saving: open the tool\'s edit page again and send back ──');
    cli_writeln('  client ID      = クライアントID field on that page');
    cli_writeln('  deployment ID  = typeid=… in that page\'s URL');
    cli_writeln('Then run: scripts/lti-course-tool.sh complete ' . $registration->get_id()
        . ' <official Moodle URL> <client ID> <typeid>');
    cli_writeln('');
    cli_writeln('Each quiz must also be published on this site: course > Published as LTI tools > Add (LTI 1.3).');
}

/**
 * List registrations with their deployments, and the published LTI 1.3 resources.
 *
 * @param course_tool_registration $service
 */
function local_cra_cli_list(course_tool_registration $service): void {
    global $DB;
    cli_writeln('── Registrations ──');
    foreach ($service->all_connections() as $c) {
        cli_writeln(sprintf('  #%d  %-24s %s  client %s  deployments [%s]', $c->id, $c->name,
            $c->complete ? $c->platform : '(draft: run --complete)', $c->clientid ?? '-',
            implode(', ', $c->deploymentids)));
    }
    cli_writeln('');
    cli_writeln('── Published LTI 1.3 resources (custom parameter id=<uuid>) ──');
    $sql = "SELECT t.id, t.uuid, e.status, c.shortname, ctx.contextlevel, ctx.instanceid
              FROM {enrol_lti_tools} t
              JOIN {enrol} e ON e.id = t.enrolid
              JOIN {course} c ON c.id = e.courseid
              JOIN {context} ctx ON ctx.id = t.contextid
             WHERE t.ltiversion = :v
          ORDER BY c.shortname, t.id";
    foreach ($DB->get_records_sql($sql, ['v' => 'LTI-1p3']) as $t) {
        $what = 'whole course';
        if ($t->contextlevel == CONTEXT_MODULE) {
            $cm = get_coursemodule_from_id('', $t->instanceid);
            $what = $cm ? "{$cm->modname} \"{$cm->name}\"" : 'module ' . $t->instanceid;
        }
        cli_writeln(sprintf('  id=%s  %s / %s%s', $t->uuid, $t->shortname, $what,
            $t->status == ENROL_INSTANCE_ENABLED ? '' : '  (disabled)'));
    }
}
