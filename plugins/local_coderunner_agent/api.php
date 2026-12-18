<?php
/**
 * Browser → Agent API proxy. The only way the panel and the dashboard reach the Agent API.
 *
 * docs/lti-1.3-integration.md §6.3 and §6.4: whitelisted endpoints only; writes need the
 * sesskey; feedback and ratings are bound to the logged-in user; dashboard reads need
 * local/coderunner_agent:viewdashboard and get names and student numbers added here.
 */
require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use local_coderunner_agent\agent_api;
use local_coderunner_agent\course_settings;
use local_coderunner_agent\identity_enricher;
use local_coderunner_agent\proxy;

require_login(null, false);

$endpoint = required_param('endpoint', PARAM_RAW);
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$route = proxy::route($method, $endpoint);
if ($route === null) {
    local_coderunner_agent_json_response(404, ['detail' => 'Unknown endpoint']);
}

$api = new agent_api();

// ── Panel: feedback and rating (write requests) ──────────────────────────────
if ($route === proxy::ROUTE_FEEDBACK || $route === proxy::ROUTE_RATING) {
    // confirm_sesskey() without an argument throws (HTML error page) when the parameter is missing.
    $sesskey = optional_param('sesskey', '', PARAM_RAW);
    if ($sesskey === '' || !confirm_sesskey($sesskey)) {
        local_coderunner_agent_json_response(403, ['detail' => get_string('proxy_sesskey', 'local_coderunner_agent')]);
    }
    $client = json_decode(file_get_contents('php://input'), true);
    if (!is_array($client)) {
        local_coderunner_agent_json_response(400, ['detail' => get_string('proxy_badrequest', 'local_coderunner_agent')]);
    }
    try {
        if ($route === proxy::ROUTE_FEEDBACK) {
            $request = proxy::build_feedback_request($client, (int) $USER->id);
            if ($request['course_id'] !== '' && !course_settings::agent_enabled((int) $request['course_id'])) {
                local_coderunner_agent_json_response(403, ['detail' => get_string('proxy_agentoff', 'local_coderunner_agent')]);
            }
            if (!proxy::consume_feedback_quota((int) $USER->id)) {
                local_coderunner_agent_json_response(429,
                    ['detail' => get_string('proxy_ratelimited', 'local_coderunner_agent')]);
            }
            $result = $api->post($endpoint, json_encode($request));
        } else {
            $result = $api->patch($endpoint, json_encode(proxy::build_rating_request($client, (int) $USER->id)));
        }
    } catch (moodle_exception $e) {
        local_coderunner_agent_json_response(403, ['detail' => $e->getMessage()]);
    }
    local_coderunner_agent_relay_json($result);
}

// ── Dashboard: analytics and exports (read requests) ─────────────────────────
$courseid = optional_param('course_id', 0, PARAM_INT);
if ($courseid > 0) {
    // Course-scoped: a teacher must hold the capability in this specific course.
    $context = context_course::instance($courseid);
} else {
    // Site-wide view is restricted to system-level roles (admin/manager).
    $context = context_system::instance();
}
if (!has_capability('local/coderunner_agent:viewdashboard', $context)) {
    local_coderunner_agent_json_response(403, ['detail' => get_string('nopermissions', 'error',
        get_string('coderunner_agent:viewdashboard', 'local_coderunner_agent'))]);
}

$params = $_GET;
unset($params['endpoint'], $params['sesskey']);
if ($courseid > 0) {
    // Force course isolation regardless of any client-supplied value.
    $params['course_id'] = (string) $courseid;
}
$result = $api->get($endpoint, $params);
$enricher = new identity_enricher($context);

if ($route === proxy::ROUTE_EXPORT) {
    if ($result['status'] !== 200) {
        local_coderunner_agent_relay_json($result);
    }
    $json = ($params['format'] ?? 'csv') === 'json';
    header('Content-Type: ' . ($json ? 'application/json' : 'text/csv; charset=utf-8'));
    $disposition = $result['content_disposition'] ?? '';
    if ($disposition === '') {
        $disposition = 'attachment; filename="' . local_coderunner_agent_export_download_filename($endpoint, $params) . '"';
    }
    header('Content-Disposition: ' . $disposition);
    echo $enricher->enrich_export($endpoint, $params, $result['body']);
    exit;
}

if ($result['status'] === 200) {
    if ($endpoint === '/api/v1/analytics/students') {
        $result['body'] = $enricher->enrich_student_list($result['body']);
    } else if (strpos($endpoint, '/api/v1/analytics/student/') === 0) {
        $result['body'] = $enricher->enrich_student_detail($result['body']);
    }
}
local_coderunner_agent_relay_json($result);
