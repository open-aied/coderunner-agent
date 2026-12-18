<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Send a JSON response from api.php and stop.
 */
function local_coderunner_agent_json_response(int $status, array $body): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Pass an Agent API JSON response through to the browser and stop.
 *
 * A 401 from the Agent API means Moodle's shared secret is wrong or missing, which is a
 * server configuration problem, so the browser gets a 502 with a hint instead.
 *
 * @param array{status: int, body: string} $result from \local_coderunner_agent\agent_api
 */
function local_coderunner_agent_relay_json(array $result): void {
    if ($result['status'] === 0) {
        local_coderunner_agent_json_response(502, ['detail' => get_string('proxy_unreachable', 'local_coderunner_agent')]);
    }
    if ($result['status'] === 401) {
        local_coderunner_agent_json_response(502, ['detail' => get_string('proxy_agentauth', 'local_coderunner_agent')]);
    }
    http_response_code($result['status']);
    header('Content-Type: application/json');
    echo $result['body'];
    exit;
}

/**
 * Fallback download filename when Agent does not return Content-Disposition.
 * Must stay aligned with agent/routers/export.py naming.
 */
function local_coderunner_agent_export_download_filename(string $endpoint, array $params): string {
    $format = ($params['format'] ?? 'csv') === 'json' ? 'json' : 'csv';
    $ts = gmdate('Ymd_His');

    if (strpos($endpoint, '/export/raw') !== false) {
        return "interactions_export_{$ts}.{$format}";
    }
    if (strpos($endpoint, '/export/summary') !== false) {
        $groupby = $params['group_by'] ?? 'student';
        if (!in_array($groupby, ['student', 'exercise', 'phase'], true)) {
            $groupby = 'student';
        }
        return "summary_by_{$groupby}_{$ts}.{$format}";
    }

    return "export_{$ts}.{$format}";
}

/**
 * Add the CodeRunner console, Agent Dashboard and "Connect to the university Moodle" links to course navigation for teachers.
 */
function local_coderunner_agent_extend_navigation_course(navigation_node $navigation, stdClass $course, context_course $context) {
    if (has_capability(\local_coderunner_agent\console\repository::MANAGE_CAPABILITY, $context)) {
        $navigation->add(
            get_string('console', 'local_coderunner_agent'),
            new moodle_url('/local/coderunner_agent/console.php', ['courseid' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'coderunner_agent_console',
            new pix_icon('i/settings', '')
        );
    }
    if (has_capability('local/coderunner_agent:viewdashboard', $context)) {
        $navigation->add(
            get_string('dashboard', 'local_coderunner_agent'),
            new moodle_url('/local/coderunner_agent/index.php', ['course_id' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'coderunner_agent_dashboard',
            new pix_icon('i/report', '')
        );
    }
    if (has_capability('local/coderunner_agent:managelti', $context) && enrol_is_enabled('lti')) {
        $navigation->add(
            get_string('lti_pagetitle', 'local_coderunner_agent'),
            new moodle_url('/local/coderunner_agent/lti.php', ['courseid' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'coderunner_agent_lti',
            new pix_icon('i/externallink', '')
        );
    }
}
