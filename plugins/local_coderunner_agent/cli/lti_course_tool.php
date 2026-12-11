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
 *
 * Course tools cannot use dynamic registration and get their client ID only after the teacher saves them:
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

use enrol_lti\local\ltiadvantage\repository\application_registration_repository;
use enrol_lti\local\ltiadvantage\repository\context_repository;
use enrol_lti\local\ltiadvantage\repository\deployment_repository;
use enrol_lti\local\ltiadvantage\repository\resource_link_repository;
use enrol_lti\local\ltiadvantage\repository\user_repository;
use enrol_lti\local\ltiadvantage\service\application_registration_service;
use enrol_lti\local\ltiadvantage\service\tool_deployment_service;

$usage = <<<EOT
Register a course-level LTI 1.3 tool of the official Moodle (two steps).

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

$regrepo = new application_registration_repository();
$deprepo = new deployment_repository();
$regservice = new application_registration_service($regrepo, $deprepo, new resource_link_repository(),
    new context_repository(), new user_repository());

switch ($actions[0]) {
    case 'publickey':
        echo local_cra_cli_public_key();
        break;

    case 'prepare':
        local_cra_cli_require_lti();
        $name = trim($options['name']);
        if ($name === '') {
            cli_error('--name is required, e.g. --name="PROG101 2027"');
        }
        $draft = $regservice->create_draft_application_registration((object) ['name' => $name]);
        cli_writeln("Draft registration {$draft->get_id()} created: {$name}");
        cli_writeln('');
        local_cra_cli_teacher_sheet($draft);
        break;

    case 'show':
        $registration = $regrepo->find((int) $options['regid']);
        if (!$registration) {
            cli_error('No registration with --regid=' . (int) $options['regid']);
        }
        local_cra_cli_teacher_sheet($registration);
        break;

    case 'complete':
        local_cra_cli_require_lti();
        $registration = $regrepo->find((int) $options['regid']);
        if (!$registration) {
            cli_error('No registration with --regid=' . (int) $options['regid'] . '. Run --list.');
        }
        $platform = rtrim(trim($options['platform']), '/');
        if (!preg_match('#^https?://[^/\s]+(/[^\s]*)?$#', $platform)) {
            cli_error('--platform must be the official Moodle wwwroot, e.g. https://lms.example');
        }
        $clientid = trim($options['clientid']);
        $deploymentid = trim($options['deploymentid']);
        if ($clientid === '' || !preg_match('/^[A-Za-z0-9._-]{1,1333}$/', $clientid)) {
            cli_error('--clientid is required (shown on the saved course tool edit page)');
        }
        if (!preg_match('/^[1-9][0-9]*$/', $deploymentid)) {
            cli_error('--deploymentid must be the typeid number from the course tool edit page URL');
        }
        $other = $regrepo->find_by_platform($platform, $clientid);
        if ($other && $other->get_id() != $registration->get_id()) {
            cli_error("Client ID {$clientid} is already registered as registration {$other->get_id()} "
                . "({$other->get_name()}).");
        }

        $regservice->update_application_registration((object) [
            'id' => $registration->get_id(),
            'name' => $registration->get_name(),
            'platformid' => $platform,
            'clientid' => $clientid,
            'authenticationrequesturl' => $platform . '/mod/lti/auth.php',
            'accesstokenurl' => $platform . '/mod/lti/token.php',
            'jwksurl' => $platform . '/mod/lti/certs.php',
        ]);
        if ($deprepo->find_by_registration($registration->get_id(), $deploymentid)) {
            cli_writeln("Deployment {$deploymentid} already exists.");
        } else {
            (new tool_deployment_service($regrepo, $deprepo, new resource_link_repository(),
                new context_repository(), new user_repository()))->add_tool_deployment((object) [
                    'registration_id' => $registration->get_id(),
                    'deployment_id' => $deploymentid,
                    'deployment_name' => $registration->get_name(),
                ]);
        }
        cli_writeln("Registration {$registration->get_id()} complete: issuer {$platform}, client ID {$clientid}, "
            . "deployment {$deploymentid}.");
        exit(local_cra_cli_check_platform($platform) ? 0 : 1);

    case 'list':
        local_cra_cli_list($regrepo, $deprepo);
        break;
}
exit(0);

/**
 * Stop unless LTI is enabled on this site (LTI_ENABLED=true sets this up at container start).
 */
function local_cra_cli_require_lti(): void {
    if (!enrol_is_enabled('lti') || !is_enabled_auth('lti')) {
        cli_error('enrol_lti or auth_lti is disabled. Set LTI_ENABLED=true in .env and restart the moodle container.');
    }
}

/**
 * This site's LTI 1.3 public key in PEM form.
 */
function local_cra_cli_public_key(): string {
    $private = get_config('enrol_lti', 'lti_13_privatekey');
    $key = $private ? openssl_pkey_get_private($private) : false;
    if (!$key) {
        cli_error('enrol_lti has no LTI 1.3 key yet. Open Site administration > Plugins > Enrolments > '
            . 'Publish as LTI tool > Tool registration once, or run cron.');
    }
    return openssl_pkey_get_details($key)['key'];
}

/**
 * Print the values the teacher enters in the official Moodle's course tool form.
 *
 * @param \enrol_lti\local\ltiadvantage\entity\application_registration $registration
 */
function local_cra_cli_teacher_sheet($registration): void {
    global $CFG;
    $launch = $CFG->wwwroot . '/enrol/lti/launch.php';
    $deeplink = $CFG->wwwroot . '/enrol/lti/launch_deeplink.php';
    $rows = [
        ['ツール名 (Tool name)', $registration->get_name()],
        ['ツールURL (Tool URL)', $launch],
        ['LTIバージョン (LTI version)', 'LTI 1.3'],
        ['公開鍵タイプ (Public key type)', 'RSAキー (RSA key)'],
        ['公開鍵 (Public key)', '(the PEM block below)'],
        ['ログイン開始URL (Initiate login URL)', $CFG->wwwroot . '/enrol/lti/login.php?id=' . $registration->get_uniqueid()],
        ['リダイレクトURI (Redirection URI(s)), one per line', $launch . "\n    " . $deeplink],
        ['デフォルト起動コンテナ (Default launch container)', '新しいウィンドウ (New window)'],
        ['ディープリンクをサポートする (Supports Deep Linking)', 'checked'],
        ['コンテンツ選択URL (Content Selection URL)', $deeplink],
        ['IMS LTI課題および評定サービス (AGS)', '評定同期にのみ使用する (grade sync only), if grades are wanted'],
        ['ランチャ名をツールと共有する (Share name)', '常に (Always)'],
        ['ランチャのメールをツールと共有する (Share email)', '常に (Always)'],
    ];
    cli_writeln('── For the teacher: official Moodle > course > More > LTI External tools > Add tool ──');
    // Label and value on separate lines: Japanese labels do not line up in a padded column.
    foreach ($rows as [$label, $value]) {
        cli_writeln($label);
        cli_writeln('    ' . $value);
    }
    cli_writeln('');
    echo local_cra_cli_public_key();
    cli_writeln('');
    cli_writeln('── After saving: open the tool\'s edit page again and send back ──');
    cli_writeln('  client ID      = クライアントID field on that page');
    cli_writeln('  deployment ID  = typeid=… in that page\'s URL');
    cli_writeln('Then run: scripts/lti-course-tool.sh complete ' . $registration->get_id()
        . ' <official Moodle URL> <client ID> <typeid>');
    cli_writeln('');
    cli_writeln('Each quiz must also be published on this site: course > Published as LTI tools > Add (LTI 1.3).');
    cli_writeln('Teachers then pick it with "Select content" (Deep Linking) when adding the activity, or add');
    cli_writeln('the custom parameter id=<uuid> (see --list) to the activity.');
}

/**
 * Fetch the platform's public keys the way enrol_lti does, so a blocked or unreachable host shows up now.
 *
 * @param string $platform official Moodle wwwroot
 * @return bool true when the keys were fetched
 */
function local_cra_cli_check_platform(string $platform): bool {
    $url = $platform . '/mod/lti/certs.php';
    $curl = new curl();
    $body = $curl->get($url, [], ['CURLOPT_TIMEOUT' => 15]);
    $info = $curl->get_info();
    $keys = json_decode((string) $body, true);
    if (!empty($keys['keys'])) {
        cli_writeln("OK: fetched the platform's public keys from {$url}.");
        return true;
    }
    $host = parse_url($platform, PHP_URL_HOST);
    $ips = $host ? (gethostbynamel($host) ?: []) : [];
    cli_writeln("WARNING: could not fetch {$url} (HTTP " . ($info['http_code'] ?? 0) . ', '
        . ($curl->get_errno() ? $curl->error : trim(strip_tags((string) $body))) . ').');
    // Moodle's curl returns the "URL is blocked" message as the body, without an error number.
    if (stripos((string) $body, 'blocked') !== false) {
        cli_writeln('  Moodle blocks this address. Remove only ' . ($ips ? implode(', ', $ips) : $host)
            . ' from Site administration > Security > HTTP security > cURL blocked hosts (§7.2).');
    }
    cli_writeln('  Launches will fail until this works. Rerun --complete to check again.');
    return false;
}

/**
 * List registrations with their deployments, and the published LTI 1.3 resources.
 *
 * @param application_registration_repository $regrepo
 * @param deployment_repository $deprepo
 */
function local_cra_cli_list(application_registration_repository $regrepo, deployment_repository $deprepo): void {
    global $DB;
    cli_writeln('── Registrations ──');
    foreach ($regrepo->find_all() as $reg) {
        $deps = array_map(fn($d) => $d->get_deploymentid(), $deprepo->find_all_by_registration($reg->get_id()));
        cli_writeln(sprintf('  #%d  %-24s %s  client %s  deployments [%s]', $reg->get_id(), $reg->get_name(),
            $reg->is_complete() ? (string) $reg->get_platformid() : '(draft: run --complete)',
            $reg->get_clientid() ?? '-', implode(', ', $deps)));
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
