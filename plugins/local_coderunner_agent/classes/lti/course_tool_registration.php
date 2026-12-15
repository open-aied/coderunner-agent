<?php
namespace local_coderunner_agent\lti;

defined('MOODLE_INTERNAL') || die();

use context;
use context_course;
use context_module;
use enrol_lti\local\ltiadvantage\entity\application_registration;
use enrol_lti\local\ltiadvantage\repository\application_registration_repository;
use enrol_lti\local\ltiadvantage\repository\context_repository;
use enrol_lti\local\ltiadvantage\repository\deployment_repository;
use enrol_lti\local\ltiadvantage\repository\resource_link_repository;
use enrol_lti\local\ltiadvantage\repository\user_repository;
use enrol_lti\local\ltiadvantage\service\application_registration_service;
use enrol_lti\local\ltiadvantage\service\tool_deployment_service;
use moodle_exception;
use moodle_url;
use stdClass;

/**
 * Course-level LTI 1.3 tools of the official Moodle: register, check, choose where launches go,
 * publish targets and delete. Used by cli/lti_course_tool.php, lti.php (teachers) and
 * lti_admin.php (admins).
 *
 * A course tool gets its client ID only after the teacher saves it on the official Moodle, so
 * registering takes two steps: a draft (prepare) and completing it with the client ID and the
 * tool's typeid (= deployment ID). docs/lti-1.3-integration.md §6.6, §8.2.
 */
class course_tool_registration {

    /** Which course of this site a registration was made for, and the chosen launch target. */
    public const LINK_TABLE = 'local_cra_lti_link';

    /** Launch target: the whole course. */
    public const TARGET_COURSE = 'course';

    /** Launch target: chosen per activity with Deep Linking (the tool's custom parameter stays empty). */
    public const TARGET_DEEPLINKING = 'deeplinking';

    /** Drafts made from the course page are deleted after this long. */
    public const DRAFT_TTL = 30 * DAYSECS;

    private const COMPONENT = 'local_coderunner_agent';

    private application_registration_repository $regrepo;
    private deployment_repository $deprepo;

    public function __construct() {
        $this->regrepo = new application_registration_repository();
        $this->deprepo = new deployment_repository();
    }

    // ── Registrations and links ─────────────────────────────────────────────────

    /**
     * Create a draft registration (the "prepare" step) and its link row.
     *
     * @param string $name label, only used on this site
     * @param int|null $courseid course of this site the connection is for; null from the CLI
     * @param int $userid creator
     * @return application_registration
     */
    public function create_draft(string $name, ?int $courseid, int $userid): application_registration {
        global $DB;
        $name = \core_text::substr(trim($name), 0, 255);
        if ($name === '') {
            throw new moodle_exception('lti_error_name', self::COMPONENT);
        }
        self::require_lti_enabled();
        $registration = $this->registration_service()->create_draft_application_registration((object) ['name' => $name]);
        $now = time();
        $DB->insert_record(self::LINK_TABLE, (object) [
            'registrationid' => $registration->get_id(),
            'courseid' => $courseid ?: null,
            'target' => self::TARGET_COURSE,
            'createdby' => $userid,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        return $registration;
    }

    /**
     * @param int $regid enrol_lti_app_registration.id
     * @return application_registration
     */
    public function get_registration(int $regid): application_registration {
        $registration = $regid > 0 ? $this->regrepo->find($regid) : null;
        if (!$registration) {
            throw new moodle_exception('lti_error_noregistration', self::COMPONENT, '', $regid);
        }
        return $registration;
    }

    /**
     * @param int $regid
     * @return stdClass|null the link row, if the registration was made through this plugin
     */
    public function get_link(int $regid): ?stdClass {
        global $DB;
        return $DB->get_record(self::LINK_TABLE, ['registrationid' => $regid]) ?: null;
    }

    /**
     * Registrations made for a course of this site, newest first.
     *
     * @param int $courseid
     * @return stdClass[] rows of {@see self::summary()}
     */
    public function connections_for_course(int $courseid): array {
        global $DB;
        $regids = $DB->get_fieldset_sql(
            "SELECT l.registrationid
               FROM {" . self::LINK_TABLE . "} l
               JOIN {enrol_lti_app_registration} r ON r.id = l.registrationid
              WHERE l.courseid = ?
           ORDER BY l.timecreated DESC, l.id DESC",
            [$courseid]
        );
        return array_map(fn($id) => $this->summary($this->get_registration((int) $id)), $regids);
    }

    /**
     * Every registration on this site, with or without a link row, newest first.
     *
     * @return stdClass[] rows of {@see self::summary()}
     */
    public function all_connections(): array {
        $registrations = $this->regrepo->find_all();
        usort($registrations, fn($a, $b) => $b->get_id() <=> $a->get_id());
        return array_map(fn($r) => $this->summary($r), $registrations);
    }

    /**
     * What the pages and the CLI show about one registration.
     *
     * @param application_registration $registration
     * @return stdClass
     */
    public function summary(application_registration $registration): stdClass {
        $link = $this->get_link($registration->get_id());
        $deployments = $this->deprepo->find_all_by_registration($registration->get_id());
        return (object) [
            'id' => $registration->get_id(),
            'name' => $registration->get_name(),
            'complete' => $registration->is_complete(),
            'platform' => $registration->is_complete() ? $registration->get_platformid()->out(false) : null,
            'clientid' => $registration->get_clientid(),
            'deploymentids' => array_values(array_map(fn($d) => $d->get_deploymentid(), $deployments)),
            'link' => $link,
            'courseid' => $link->courseid ?? null,
            'target' => $link->target ?? null,
            'createdby' => $link->createdby ?? null,
            'timecreated' => $link->timecreated ?? null,
            'check' => $link && $link->lastcheck
                ? (object) ['ok' => (bool) $link->lastcheckok, 'message' => $link->lastcheckmessage, 'time' => (int) $link->lastcheck]
                : null,
            'usage' => $this->usage($registration->get_id()),
        ];
    }

    // ── Teacher sheet ───────────────────────────────────────────────────────────

    /**
     * The values the teacher enters in the official Moodle (course > More > LTI External tools > Add tool),
     * labelled as in its Japanese interface.
     *
     * @param application_registration $registration
     * @param string $customparameters what goes into カスタムパラメータ ('' = leave empty)
     * @return array[] each ['label' => string, 'value' => string, 'change' => bool]; 'change' marks a value
     *                 that differs from the form's default
     */
    public function teacher_sheet(application_registration $registration, string $customparameters): array {
        global $CFG;
        $launch = $CFG->wwwroot . '/enrol/lti/launch.php';
        $deeplink = $CFG->wwwroot . '/enrol/lti/launch_deeplink.php';
        $login = $CFG->wwwroot . '/enrol/lti/login.php?id=' . $registration->get_uniqueid();
        return [
            ['label' => 'ツール名 (Tool name)', 'value' => $registration->get_name(), 'change' => false],
            ['label' => 'ツールURL (Tool URL)', 'value' => $launch, 'change' => false],
            ['label' => 'LTIバージョン (LTI version)', 'value' => 'LTI 1.3', 'change' => true],
            ['label' => '公開鍵タイプ (Public key type)', 'value' => 'RSAキー (RSA key)', 'change' => true],
            ['label' => '公開鍵 (Public key)', 'value' => trim(self::public_key()), 'change' => false],
            ['label' => 'ログイン開始URL (Initiate login URL)', 'value' => $login, 'change' => false],
            ['label' => 'リダイレクトURI (Redirection URI(s))', 'value' => $launch . "\n" . $deeplink, 'change' => false],
            ['label' => 'カスタムパラメータ (Custom parameters)', 'value' => $customparameters, 'change' => $customparameters !== ''],
            ['label' => 'デフォルト起動コンテナ (Default launch container)', 'value' => '新しいウィンドウ (New window)',
                'change' => true],
            ['label' => 'ディープリンクをサポートする (Supports Deep Linking)', 'value' => '✓', 'change' => true],
            ['label' => 'コンテンツ選択URL (Content Selection URL)', 'value' => $deeplink, 'change' => false],
            ['label' => 'IMS LTI課題および評定サービス (AGS)', 'value' => '評定同期にのみ使用する (grade sync only)',
                'change' => true],
            ['label' => 'ランチャ名をツールと共有する (Share launcher\'s name)', 'value' => '常に (Always)', 'change' => true],
            ['label' => 'ランチャのメールをツールと共有する (Share launcher\'s email)', 'value' => '常に (Always)',
                'change' => true],
        ];
    }

    /**
     * This site's LTI 1.3 public key in PEM form (the course tool's 公開鍵).
     *
     * @return string
     */
    public static function public_key(): string {
        $private = get_config('enrol_lti', 'lti_13_privatekey');
        $key = $private ? openssl_pkey_get_private($private) : false;
        if (!$key) {
            throw new moodle_exception('lti_error_nokey', self::COMPONENT);
        }
        return openssl_pkey_get_details($key)['key'];
    }

    // ── Completing ──────────────────────────────────────────────────────────────

    /**
     * Read the official Moodle's wwwroot and the tool's typeid from the course tool edit page URL,
     * e.g. https://lms.example/mod/lti/coursetooledit.php?course=12&typeid=34.
     *
     * @param string $url
     * @return array [platform wwwroot, typeid]
     */
    public static function parse_tool_edit_url(string $url): array {
        $parts = parse_url(trim($url));
        $scheme = strtolower($parts['scheme'] ?? '');
        $path = $parts['path'] ?? '';
        $pos = strpos($path, '/mod/lti/');
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host']) || $pos === false) {
            throw new moodle_exception('lti_error_editurl', self::COMPONENT);
        }
        parse_str($parts['query'] ?? '', $query);
        $typeid = (string) ($query['typeid'] ?? '');
        if (!preg_match('/^[1-9][0-9]*$/', $typeid)) {
            throw new moodle_exception('lti_error_editurl_typeid', self::COMPONENT);
        }
        $platform = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . rtrim(substr($path, 0, $pos), '/');
        return [$platform, $typeid];
    }

    /**
     * Origins of the official Moodle(s), written into the plugin config at container start from
     * LTI_PLATFORM_HOSTS (moodle/entrypoint.sh).
     *
     * @return string[]
     */
    public static function allowed_platform_origins(): array {
        $value = (string) get_config(self::COMPONENT, 'lti_platform_origins');
        return array_values(array_filter(preg_split('/\s+/', strtolower(trim($value)))));
    }

    /**
     * @param string $platform wwwroot of a platform
     * @return bool whether its origin is one of {@see self::allowed_platform_origins()}
     */
    public static function is_allowed_platform(string $platform): bool {
        $parts = parse_url($platform);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $origin = strtolower($parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
        return in_array($origin, self::allowed_platform_origins(), true);
    }

    /**
     * Finish a registration (the "complete" step): record the platform's endpoints, client ID and
     * deployment, then check that the platform's public keys can be fetched.
     *
     * @param int $regid
     * @param string $platform official Moodle wwwroot (= issuer)
     * @param string $clientid クライアントID of the saved course tool
     * @param string $deploymentid typeid of the saved course tool
     * @param bool $requireallowed only accept a platform listed in LTI_PLATFORM_HOSTS (the teacher page)
     * @return stdClass {deploymentcreated: bool, check: stdClass from {@see self::check()}}
     */
    public function complete(int $regid, string $platform, string $clientid, string $deploymentid,
            bool $requireallowed): stdClass {
        self::require_lti_enabled();
        $registration = $this->get_registration($regid);
        $platform = rtrim(trim($platform), '/');
        if (!preg_match('#^https?://[^/\s]+(/[^\s]*)?$#', $platform)) {
            throw new moodle_exception('lti_error_platform', self::COMPONENT);
        }
        if ($requireallowed) {
            if (!self::allowed_platform_origins()) {
                throw new moodle_exception('lti_error_noallowlist', self::COMPONENT);
            }
            if (!self::is_allowed_platform($platform)) {
                throw new moodle_exception('lti_error_platformnotallowed', self::COMPONENT, '', s($platform));
            }
        }
        $clientid = trim($clientid);
        $deploymentid = trim($deploymentid);
        if (!preg_match('/^[A-Za-z0-9._-]{1,1333}$/', $clientid)) {
            throw new moodle_exception('lti_error_clientid', self::COMPONENT);
        }
        if (!preg_match('/^[1-9][0-9]*$/', $deploymentid)) {
            throw new moodle_exception('lti_error_deploymentid', self::COMPONENT);
        }
        $other = $this->regrepo->find_by_platform($platform, $clientid);
        if ($other && $other->get_id() != $registration->get_id()) {
            throw new moodle_exception('lti_error_clientidused', self::COMPONENT, '',
                (object) ['id' => $other->get_id(), 'name' => s($other->get_name())]);
        }

        $this->registration_service()->update_application_registration((object) [
            'id' => $registration->get_id(),
            'name' => $registration->get_name(),
            'platformid' => $platform,
            'clientid' => $clientid,
            'authenticationrequesturl' => $platform . '/mod/lti/auth.php',
            'accesstokenurl' => $platform . '/mod/lti/token.php',
            'jwksurl' => $platform . '/mod/lti/certs.php',
        ]);

        $created = false;
        if (!$this->deprepo->find_by_registration($registration->get_id(), $deploymentid)) {
            $this->deployment_service()->add_tool_deployment((object) [
                'registration_id' => $registration->get_id(),
                'deployment_id' => $deploymentid,
                'deployment_name' => $registration->get_name(),
            ]);
            $created = true;
        }
        // A course tool has exactly one typeid. Deployments left from a corrected typeid are removed
        // unless someone already launched through them.
        foreach ($this->deprepo->find_all_by_registration($registration->get_id()) as $deployment) {
            if ($deployment->get_deploymentid() !== $deploymentid && !$this->deployment_has_launches($deployment->get_id())) {
                $this->deployment_service()->delete_tool_deployment($deployment->get_id());
            }
        }
        $this->touch_link($registration->get_id());
        return (object) ['deploymentcreated' => $created, 'check' => $this->check($registration->get_id())];
    }

    /**
     * Fetch the platform's public keys the way enrol_lti does, so a blocked or unreachable host shows up
     * before a student launches. The result is kept on the link row.
     *
     * @param int $regid
     * @return stdClass {ok: bool, message: string}
     */
    public function check(int $regid): stdClass {
        global $CFG, $DB;
        require_once($CFG->libdir . '/filelib.php');
        $registration = $this->get_registration($regid);
        if (!$registration->is_complete()) {
            return (object) ['ok' => false, 'message' => get_string('lti_check_draft', self::COMPONENT)];
        }
        $url = $registration->get_jwksurl()->out(false);
        $curl = new \curl();
        $body = (string) $curl->get($url, [], ['CURLOPT_TIMEOUT' => 15]);
        $info = $curl->get_info();
        $keys = json_decode($body, true);
        if (!empty($keys['keys'])) {
            $result = (object) ['ok' => true, 'message' => get_string('lti_check_ok', self::COMPONENT, $url)];
        } else {
            $error = $curl->get_errno() ? $curl->error : \core_text::substr(trim(strip_tags($body)), 0, 200);
            $message = get_string('lti_check_failed', self::COMPONENT,
                (object) ['url' => $url, 'code' => (int) ($info['http_code'] ?? 0), 'error' => $error]);
            // Moodle's curl returns the "URL is blocked" message as the body, without an error number.
            if (stripos($body, 'blocked') !== false) {
                $host = parse_url($url, PHP_URL_HOST);
                $ips = $host ? (gethostbynamel($host) ?: []) : [];
                $message .= ' ' . get_string('lti_check_blocked', self::COMPONENT, $ips ? implode(', ', $ips) : $host);
            }
            $result = (object) ['ok' => false, 'message' => $message];
        }
        if ($link = $this->get_link($regid)) {
            $DB->update_record(self::LINK_TABLE, (object) [
                'id' => $link->id,
                'lastcheck' => time(),
                'lastcheckok' => (int) $result->ok,
                'lastcheckmessage' => \core_text::substr($result->message, 0, 1333),
            ]);
        }
        return $result;
    }

    // ── Usage ───────────────────────────────────────────────────────────────────

    /**
     * How a registration has been used: users who launched, the latest launch and where it went.
     *
     * @param int $regid
     * @return stdClass {users: int, lastlaunch: int|null, lastcontextid: int|null}
     */
    public function usage(int $regid): stdClass {
        global $DB;
        $users = (int) $DB->count_records_sql(
            "SELECT COUNT(DISTINCT lu.userid)
               FROM {enrol_lti_user_resource_link} url
               JOIN {enrol_lti_users} lu ON lu.id = url.ltiuserid
               JOIN {enrol_lti_resource_link} rl ON rl.id = url.resourcelinkid
               JOIN {enrol_lti_deployment} d ON d.id = rl.ltideploymentid
              WHERE d.platformid = ?",
            [$regid]
        );
        $latest = $DB->get_record_sql(
            "SELECT rl.timemodified, t.contextid
               FROM {enrol_lti_resource_link} rl
               JOIN {enrol_lti_deployment} d ON d.id = rl.ltideploymentid
          LEFT JOIN {enrol_lti_tools} t ON t.id = rl.resourceid
              WHERE d.platformid = ?
           ORDER BY rl.timemodified DESC, rl.id DESC",
            [$regid],
            IGNORE_MULTIPLE
        );
        return (object) [
            'users' => $users,
            'lastlaunch' => $latest ? (int) $latest->timemodified : null,
            'lastcontextid' => $latest && $latest->contextid ? (int) $latest->contextid : null,
        ];
    }

    // ── Launch target ───────────────────────────────────────────────────────────

    /**
     * Where launches through a course's tool can go: the course, each quiz, or Deep Linking.
     *
     * @param stdClass $course
     * @return stdClass[] keyed by target ('course', 'cm:<id>', 'deeplinking'); each
     *                    {target, kind, name, context, url, tool} where tool is the published
     *                    LTI 1.3 resource (or null when not published yet)
     */
    public function target_options(stdClass $course): array {
        $context = context_course::instance($course->id);
        $options = [self::TARGET_COURSE => (object) [
            'target' => self::TARGET_COURSE,
            'kind' => 'course',
            'name' => format_string($course->fullname, true, ['context' => $context]),
            'context' => $context,
            'url' => new moodle_url('/course/view.php', ['id' => $course->id]),
            'tool' => $this->published_tool($context),
        ]];
        foreach (get_fast_modinfo($course)->get_instances_of('quiz') as $cm) {
            $cmcontext = context_module::instance($cm->id);
            $options['cm:' . $cm->id] = (object) [
                'target' => 'cm:' . $cm->id,
                'kind' => 'quiz',
                'name' => format_string($cm->name, true, ['context' => $cmcontext]),
                'context' => $cmcontext,
                'url' => new moodle_url('/mod/quiz/view.php', ['id' => $cm->id]),
                'tool' => $this->published_tool($cmcontext),
            ];
        }
        $options[self::TARGET_DEEPLINKING] = (object) [
            'target' => self::TARGET_DEEPLINKING,
            'kind' => 'deeplinking',
            'name' => '',
            'context' => null,
            'url' => null,
            'tool' => null,
        ];
        return $options;
    }

    /**
     * The custom parameter line for a target: "id=<uuid>", '' for Deep Linking, or null when the
     * target is not published yet.
     *
     * @param stdClass $option one of {@see self::target_options()}
     * @return string|null
     */
    public static function custom_parameters(stdClass $option): ?string {
        if ($option->kind === 'deeplinking') {
            return '';
        }
        return $option->tool ? 'id=' . $option->tool->uuid : null;
    }

    /**
     * Save the launch target chosen for a registration of a course.
     *
     * @param int $regid
     * @param stdClass $course
     * @param string $target a key of {@see self::target_options()}
     */
    public function set_target(int $regid, stdClass $course, string $target): void {
        global $DB;
        $link = $this->require_course_link($regid, (int) $course->id);
        if (!array_key_exists($target, $this->target_options($course))) {
            throw new moodle_exception('lti_error_target', self::COMPONENT);
        }
        $DB->update_record(self::LINK_TABLE, (object) ['id' => $link->id, 'target' => $target, 'timemodified' => time()]);
    }

    /**
     * Publish a course or quiz as an LTI Advantage resource with the recommended settings (spec §8.3):
     * students created automatically, teachers asked to create or link an account, the course language,
     * grade sync for quizzes.
     *
     * @param stdClass $course
     * @param string $target 'course' or 'cm:<id>'
     * @return stdClass the published resource (enrol_lti_tools row)
     */
    public function publish(stdClass $course, string $target): stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/auth/lti/auth.php');
        self::require_lti_enabled();
        $options = $this->target_options($course);
        $option = $options[$target] ?? null;
        if (!$option || $option->kind === 'deeplinking') {
            throw new moodle_exception('lti_error_target', self::COMPONENT);
        }
        if ($option->tool) {
            return $option->tool;
        }
        $roleinstructor = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $rolelearner = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $name = \core_text::substr('LTI: ' . $option->name, 0, 255);
        // The same fields as the "Add" form of enrol/lti (Published as LTI tools).
        enrol_get_plugin('lti')->add_instance($course, [
            'name' => $name,
            'status' => ENROL_INSTANCE_ENABLED,
            'contextid' => $option->context->id,
            'ltiversion' => 'LTI-1p3',
            'roleinstructor' => $roleinstructor,
            'rolelearner' => $rolelearner,
            'provisioningmodelearner' => \auth_plugin_lti::PROVISIONING_MODE_AUTO_ONLY,
            'provisioningmodeinstructor' => \auth_plugin_lti::PROVISIONING_MODE_PROMPT_NEW_EXISTING,
            'gradesync' => $option->kind === 'quiz' ? 1 : 0,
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
            'lang' => !empty($course->lang) ? $course->lang : $CFG->lang,
        ]);
        $tool = $this->published_tool($option->context);
        if (!$tool) {
            throw new moodle_exception('lti_error_publish', self::COMPONENT);
        }
        return $tool;
    }

    // ── Deleting ────────────────────────────────────────────────────────────────

    /**
     * What deleting a registration would do to LTI users (see {@see self::delete()}).
     *
     * @param int $regid
     * @return stdClass {users: int, movetodeploymentid: int|null}
     */
    public function deletion_impact(int $regid): stdClass {
        global $DB;
        $registration = $this->get_registration($regid);
        $deploymentids = $this->deployment_ids($regid);
        $users = 0;
        if ($deploymentids) {
            [$insql, $params] = $DB->get_in_or_equal($deploymentids);
            $users = (int) $DB->count_records_select('enrol_lti_users', "ltideploymentid $insql", $params);
        }
        $moveto = null;
        if ($registration->is_complete()) {
            $moveto = $DB->get_field_sql(
                "SELECT d.id
                   FROM {enrol_lti_deployment} d
                   JOIN {enrol_lti_app_registration} r ON r.id = d.platformid
                  WHERE r.id <> ? AND r.status = ? AND " . $DB->sql_compare_text('r.platformid', 1333) . " = ?
               ORDER BY d.timemodified DESC, d.id DESC",
                [$regid, application_registration::REGISTRATION_STATUS_COMPLETE, $registration->get_platformid()->out(false)],
                IGNORE_MULTIPLE
            );
        }
        return (object) ['users' => $users, 'movetodeploymentid' => $moveto ? (int) $moveto : null];
    }

    /**
     * Delete a registration without unenrolling anyone.
     *
     * enrol_lti unenrols the LTI users whose latest launch came through a deployment when it deletes
     * the deployment, even if they also launch through another connection. So their records are first
     * moved to a deployment of another connection with the same official Moodle, or removed when there
     * is none (the next launch creates them again). Enrolments are kept either way.
     *
     * @param int $regid
     * @return stdClass the impact, as {@see self::deletion_impact()}
     */
    public function delete(int $regid): stdClass {
        global $DB;
        $impact = $this->deletion_impact($regid);
        $transaction = $DB->start_delegated_transaction();
        $deploymentids = $this->deployment_ids($regid);
        if ($deploymentids) {
            [$insql, $params] = $DB->get_in_or_equal($deploymentids);
            if ($impact->movetodeploymentid) {
                $DB->set_field_select('enrol_lti_users', 'ltideploymentid', $impact->movetodeploymentid,
                    "ltideploymentid $insql", $params);
            } else {
                $ltiuserids = $DB->get_fieldset_select('enrol_lti_users', 'id', "ltideploymentid $insql", $params);
                if ($ltiuserids) {
                    [$usql, $uparams] = $DB->get_in_or_equal($ltiuserids);
                    $DB->delete_records_select('enrol_lti_user_resource_link', "ltiuserid $usql", $uparams);
                    $DB->delete_records_select('enrol_lti_users', "id $usql", $uparams);
                }
            }
        }
        $this->registration_service()->delete_application_registration($regid);
        $DB->delete_records(self::LINK_TABLE, ['registrationid' => $regid]);
        $transaction->allow_commit();
        return $impact;
    }

    /**
     * Delete drafts made through this plugin that were never completed, and link rows whose
     * registration is gone (deleted elsewhere).
     *
     * @param int|null $now timestamp, for tests
     * @return int number of drafts deleted
     */
    public function delete_stale_drafts(?int $now = null): int {
        global $DB;
        $now = $now ?? time();
        $DB->delete_records_select(self::LINK_TABLE,
            'registrationid NOT IN (SELECT id FROM {enrol_lti_app_registration})');
        $stale = $DB->get_fieldset_sql(
            "SELECT r.id
               FROM {enrol_lti_app_registration} r
               JOIN {" . self::LINK_TABLE . "} l ON l.registrationid = r.id
              WHERE r.status = ? AND l.courseid IS NOT NULL AND l.timecreated < ?",
            [application_registration::REGISTRATION_STATUS_INCOMPLETE, $now - self::DRAFT_TTL]
        );
        foreach ($stale as $regid) {
            $this->delete((int) $regid);
        }
        return count($stale);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────

    /**
     * The link row of a registration, checked to belong to the given course.
     *
     * @param int $regid
     * @param int $courseid
     * @return stdClass
     */
    public function require_course_link(int $regid, int $courseid): stdClass {
        $link = $this->get_link($regid);
        if (!$link || (int) $link->courseid !== $courseid) {
            throw new moodle_exception('lti_error_noregistration', self::COMPONENT, '', $regid);
        }
        return $link;
    }

    /**
     * Stop unless LTI is enabled on this site (LTI_ENABLED=true sets this up at container start).
     */
    public static function require_lti_enabled(): void {
        if (!enrol_is_enabled('lti') || !is_enabled_auth('lti')) {
            throw new moodle_exception('lti_error_disabled', self::COMPONENT);
        }
    }

    /**
     * The enabled LTI 1.3 resource published on a context, if any.
     *
     * @param context $context
     * @return stdClass|null enrol_lti_tools row
     */
    private function published_tool(context $context): ?stdClass {
        global $DB;
        return $DB->get_record_sql(
            "SELECT t.*
               FROM {enrol_lti_tools} t
               JOIN {enrol} e ON e.id = t.enrolid
              WHERE t.contextid = ? AND t.ltiversion = ? AND e.status = ?
           ORDER BY t.id",
            [$context->id, 'LTI-1p3', ENROL_INSTANCE_ENABLED],
            IGNORE_MULTIPLE
        ) ?: null;
    }

    /**
     * @param int $regid
     * @return int[] enrol_lti_deployment.id of a registration
     */
    private function deployment_ids(int $regid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select('enrol_lti_deployment', 'id', 'platformid = ?', [$regid]));
    }

    /**
     * @param int $deploymentid enrol_lti_deployment.id
     * @return bool whether anyone launched through it
     */
    private function deployment_has_launches(int $deploymentid): bool {
        global $DB;
        return $DB->record_exists('enrol_lti_resource_link', ['ltideploymentid' => $deploymentid])
            || $DB->record_exists('enrol_lti_users', ['ltideploymentid' => $deploymentid]);
    }

    /**
     * Update the link row's timemodified (registrations made elsewhere have no link row).
     *
     * @param int $regid
     */
    private function touch_link(int $regid): void {
        global $DB;
        if ($link = $this->get_link($regid)) {
            $DB->set_field(self::LINK_TABLE, 'timemodified', time(), ['id' => $link->id]);
        }
    }

    private function registration_service(): application_registration_service {
        return new application_registration_service($this->regrepo, $this->deprepo, new resource_link_repository(),
            new context_repository(), new user_repository());
    }

    private function deployment_service(): tool_deployment_service {
        return new tool_deployment_service($this->regrepo, $this->deprepo, new resource_link_repository(),
            new context_repository(), new user_repository());
    }
}
