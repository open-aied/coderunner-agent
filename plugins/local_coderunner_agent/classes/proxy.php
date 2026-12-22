<?php
namespace local_coderunner_agent;

defined('MOODLE_INTERNAL') || die();

/**
 * Rules for api.php, the only path from the browser to the Agent API.
 *
 * docs/lti-1.3-integration.md §6.4:
 *  H2  only whitelisted endpoints and methods pass; writes need the sesskey (checked in api.php).
 *  H3  feedback requests are rebuilt on the server: who, which course and which question come
 *      from the session and the question attempt, never from the browser.
 *  H4  ratings carry the logged-in user's id so the Agent API only updates their own rows.
 *  H7  per-user rate limit on feedback requests.
 */
class proxy {

    /** Route names returned by {@see route()}. */
    public const ROUTE_ANALYTICS = 'analytics';
    public const ROUTE_EXPORT = 'export';
    public const ROUTE_FEEDBACK = 'feedback';
    public const ROUTE_RATING = 'rating';

    /** Fields the panel may send; everything else is derived on the server. */
    private const FEEDBACK_CLIENT_FIELDS = ['student_code', 'test_results', 'srl_phase', 'strategy', 'preferred_language'];

    /** Upper bounds so one request cannot push huge prompts to the LLM. */
    private const MAX_CODE_LENGTH = 20000;
    private const MAX_TEST_RESULTS_LENGTH = 2000;

    /**
     * Match a method and Agent API path against the whitelist.
     *
     * @return string|null one of the ROUTE_* constants, or null when not allowed
     */
    public static function route(string $method, string $endpoint): ?string {
        $method = strtoupper($method);
        if ($method === 'GET' && preg_match(
                '#^/api/v1/analytics/(overview|phase-distribution|timeline|exercise-heatmap|strategy-usage|students|student/[^/?\#]+)$#',
                $endpoint)) {
            return self::ROUTE_ANALYTICS;
        }
        if ($method === 'GET' && preg_match('#^/api/v1/export/(raw|summary)$#', $endpoint)) {
            return self::ROUTE_EXPORT;
        }
        if ($method === 'POST' && $endpoint === '/api/v1/feedback') {
            return self::ROUTE_FEEDBACK;
        }
        if ($method === 'PATCH' && preg_match('#^/api/v1/interactions/[1-9][0-9]*/rating$#', $endpoint)) {
            return self::ROUTE_RATING;
        }
        return null;
    }

    /**
     * Build the Agent API feedback request for the current user.
     *
     * The panel sends the question usage id and slot of the question it sits on; the
     * question, course and user are looked up here and checked against the session.
     *
     * @param array $client decoded JSON body from the panel
     * @param int $userid the logged-in user
     * @return array JSON-ready body for POST /api/v1/feedback
     * @throws \moodle_exception when the attempt is not the user's, or the input is invalid
     */
    public static function build_feedback_request(array $client, int $userid): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/questionlib.php');
        require_once($CFG->dirroot . '/question/engine/lib.php');

        $qubaid = clean_param($client['qubaid'] ?? 0, PARAM_INT);
        $slot = clean_param($client['slot'] ?? 0, PARAM_INT);
        if ($qubaid <= 0 || $slot <= 0) {
            throw new \moodle_exception('proxy_badrequest', 'local_coderunner_agent');
        }

        try {
            $quba = \question_engine::load_questions_usage_by_activity($qubaid);
        } catch (\dml_missing_record_exception $e) {
            throw new \moodle_exception('proxy_notyourattempt', 'local_coderunner_agent');
        }
        if (!in_array($slot, $quba->get_slots(), true)) {
            throw new \moodle_exception('proxy_badrequest', 'local_coderunner_agent');
        }
        $question = $quba->get_question($slot, false);
        if ($question->get_type_name() !== 'coderunner') {
            throw new \moodle_exception('proxy_badrequest', 'local_coderunner_agent');
        }

        $context = $quba->get_owning_context();
        switch ($quba->get_owning_component()) {
            case 'mod_quiz':
                $attempt = $DB->get_record('quiz_attempts', ['uniqueid' => $qubaid], 'id, userid, state');
                if (!$attempt || (int) $attempt->userid !== $userid || $attempt->state !== 'inprogress') {
                    throw new \moodle_exception('proxy_notyourattempt', 'local_coderunner_agent');
                }
                // Still allowed into the quiz (enrolment active, activity visible, ...).
                $cm = get_coursemodule_from_id('quiz', $context->instanceid, 0, false, MUST_EXIST);
                require_login($cm->course, false, $cm, false, true);
                break;
            case 'core_question_preview':
                // Teachers trying the question in the question bank.
                if (!question_has_capability_on($question, 'use')) {
                    throw new \moodle_exception('proxy_notyourattempt', 'local_coderunner_agent');
                }
                break;
            default:
                throw new \moodle_exception('proxy_notyourattempt', 'local_coderunner_agent');
        }

        $coursecontext = $context->get_course_context(false);
        $request = [
            'user_id' => (string) $userid,
            'course_id' => $coursecontext ? (string) $coursecontext->instanceid : '',
            'exercise_id' => (string) $question->id,
            'exercise_label' => (string) $question->name,
            'session_key' => 'student-question:' . $userid . ':' . $question->id,
            'question_text' => strip_tags((string) $question->questiontext),
            'custom_question' => '',
        ];
        foreach (self::FEEDBACK_CLIENT_FIELDS as $field) {
            $request[$field] = is_string($client[$field] ?? null) ? $client[$field] : '';
        }
        $request['student_code'] = \core_text::substr($request['student_code'], 0, self::MAX_CODE_LENGTH);
        $request['test_results'] = \core_text::substr($request['test_results'], 0, self::MAX_TEST_RESULTS_LENGTH);
        if ($request['srl_phase'] === '') {
            unset($request['srl_phase']);  // Agent API default.
        }
        if ($request['strategy'] === '') {
            unset($request['strategy']);
        }
        return $request;
    }

    /**
     * Body for PATCH /api/v1/interactions/{id}/rating, bound to the logged-in user.
     *
     * @throws \moodle_exception on an invalid rating value
     */
    public static function build_rating_request(array $client, int $userid): array {
        $rating = $client['rating'] ?? null;
        if (!in_array($rating, ['up', 'down', null], true)) {
            throw new \moodle_exception('proxy_badrequest', 'local_coderunner_agent');
        }
        return ['rating' => $rating, 'user_id' => (string) $userid];
    }

    /**
     * Count one feedback request for the user; false when over the per-minute limit.
     *
     * The limit is the plugin setting feedback_rate_limit (0 disables it).
     */
    public static function consume_feedback_quota(int $userid, ?int $now = null): bool {
        $limit = (int) get_config('local_coderunner_agent', 'feedback_rate_limit');
        if ($limit <= 0) {
            return true;
        }
        $now = $now ?? time();
        $cache = \cache::make('local_coderunner_agent', 'feedbackrate');
        $key = $userid . '_' . intdiv($now, 60);
        $count = (int) $cache->get($key);
        if ($count >= $limit) {
            return false;
        }
        $cache->set($key, $count + 1);
        return true;
    }
}
