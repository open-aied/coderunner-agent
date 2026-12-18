<?php
namespace local_coderunner_agent\console;

defined('MOODLE_INTERNAL') || die();

use local_coderunner_agent\agent_api;
use local_coderunner_agent\lti\course_tool_registration;
use stdClass;

/**
 * Health of the services a CodeRunner course depends on, for the status bar of the teaching console.
 * Fetched by console_status.php after the page has loaded, so a slow service does not hold the page up.
 */
class service_status {

    /** States, also the CSS modifier of the status pill. */
    public const OK = 'ok';
    public const WARNING = 'warning';
    public const ERROR = 'error';
    public const OFF = 'off';

    /**
     * @return stdClass[] {key, state, detail}
     */
    public static function all(): array {
        return [self::jobe(), self::agent(), self::lti()];
    }

    /**
     * The Jobe server that runs and grades CodeRunner answers.
     *
     * @return stdClass
     */
    public static function jobe(): stdClass {
        try {
            $sandbox = \qtype_coderunner_sandbox::get_instance('jobesandbox');
            if ($sandbox === null) {
                return self::result('jobe', self::OFF, get_string('console_jobe_disabled', 'local_coderunner_agent'));
            }
            $result = $sandbox->get_languages();
        } catch (\Throwable $e) {
            return self::result('jobe', self::ERROR, $e->getMessage());
        }
        $host = (string) get_config('qtype_coderunner', 'jobe_host');
        if ($result->error !== \qtype_coderunner_sandbox::OK || !$result->languages) {
            return self::result('jobe', self::ERROR, get_string('console_jobe_unreachable', 'local_coderunner_agent', $host));
        }
        return self::result('jobe', self::OK, get_string('console_jobe_ok', 'local_coderunner_agent',
            (object) ['host' => $host, 'languages' => implode(', ', $result->languages)]));
    }

    /**
     * The Agent API behind the student panel.
     *
     * @return stdClass
     */
    public static function agent(): stdClass {
        $status = (new agent_api())->health();
        if ($status === 200) {
            return self::result('agent', self::OK, get_string('console_agent_ok', 'local_coderunner_agent'));
        }
        if ($status === 0) {
            return self::result('agent', self::ERROR, get_string('proxy_unreachable', 'local_coderunner_agent'));
        }
        return self::result('agent', self::ERROR, get_string('console_agent_http', 'local_coderunner_agent', $status));
    }

    /**
     * Whether students can arrive from the university Moodle (LTI 1.3).
     *
     * @return stdClass
     */
    public static function lti(): stdClass {
        if (!enrol_is_enabled('lti') || !is_enabled_auth('lti')) {
            return self::result('lti', self::OFF, get_string('lti_error_disabled', 'local_coderunner_agent'));
        }
        $origins = course_tool_registration::allowed_platform_origins();
        if (!$origins) {
            return self::result('lti', self::WARNING, get_string('lti_noallowlist_notice', 'local_coderunner_agent'));
        }
        return self::result('lti', self::OK, get_string('lti_allowed', 'local_coderunner_agent', implode(', ', $origins)));
    }

    private static function result(string $key, string $state, string $detail): stdClass {
        return (object) [
            'key' => $key,
            'label' => get_string('console_service_' . $key, 'local_coderunner_agent'),
            'state' => $state,
            'statelabel' => get_string('console_state_' . $state, 'local_coderunner_agent'),
            'detail' => $detail,
        ];
    }
}
