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
 * "Connect to the university Moodle": teachers register a course-level LTI 1.3 tool of the official
 * Moodle for their course, choose where launches go, and see whether it works.
 * docs/lti-1.3-integration.md §6.6.
 *
 * @package    local_coderunner_agent
 * @copyright  2026 CodeRunner Agent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\output\notification;
use local_coderunner_agent\lti\course_tool_registration;
use local_coderunner_agent\output\lti_renderer_helper as ui;

require(__DIR__ . '/../../config.php');

$courseid = required_param('courseid', PARAM_INT);
$regid = optional_param('regid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$mode = optional_param('mode', '', PARAM_ALPHA);

$course = get_course($courseid);
require_login($course);
$context = context_course::instance($course->id);
require_capability('local/coderunner_agent:managelti', $context);

$listurl = new moodle_url('/local/coderunner_agent/lti.php', ['courseid' => $course->id]);
$viewurl = $regid ? new moodle_url($listurl, ['regid' => $regid]) : $listurl;
$PAGE->set_url($viewurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('lti_pagetitle', 'local_coderunner_agent'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->requires->js_amd_inline("require(['core/copy_to_clipboard']);");

$service = new course_tool_registration();
$str = fn(string $id, $a = null) => get_string($id, 'local_coderunner_agent', $a);

// ── Actions (POST only) ─────────────────────────────────────────────────────────
if ($action !== '') {
    require_sesskey();
    try {
        switch ($action) {
            case 'create':
                $registration = $service->create_draft(required_param('name', PARAM_TEXT), $course->id, (int) $USER->id);
                redirect(new moodle_url($listurl, ['regid' => $registration->get_id()]), $str('lti_created'), null,
                    notification::NOTIFY_SUCCESS);

            case 'target':
                $service->require_course_link($regid, $course->id);
                $publish = optional_param('publish', '', PARAM_RAW_TRIMMED);
                if ($publish !== '') {
                    require_capability('moodle/course:enrolconfig', $context);
                    require_capability('enrol/lti:config', $context);
                    $service->publish($course, $publish);
                    $service->set_target($regid, $course, $publish);
                    redirect(new moodle_url($viewurl, [], 'lti-target'), $str('lti_published'), null,
                        notification::NOTIFY_SUCCESS);
                }
                $service->set_target($regid, $course, required_param('target', PARAM_RAW_TRIMMED));
                redirect(new moodle_url($viewurl, [], 'lti-target'), $str('lti_targetsaved'), null,
                    notification::NOTIFY_SUCCESS);

            case 'complete':
                $service->require_course_link($regid, $course->id);
                [$platform, $typeid] = course_tool_registration::parse_tool_edit_url(
                    required_param('editurl', PARAM_RAW_TRIMMED));
                $result = $service->complete($regid, $platform, required_param('clientid', PARAM_RAW_TRIMMED), $typeid,
                    true);
                redirect($viewurl, $result->check->ok ? $str('lti_completed') : $result->check->message, null,
                    $result->check->ok ? notification::NOTIFY_SUCCESS : notification::NOTIFY_WARNING);

            case 'recheck':
                $service->require_course_link($regid, $course->id);
                $check = $service->check($regid);
                redirect($viewurl, $check->message, null,
                    $check->ok ? notification::NOTIFY_SUCCESS : notification::NOTIFY_WARNING);

            case 'deletedraft':
                $service->require_course_link($regid, $course->id);
                if ($service->get_registration($regid)->is_complete()) {
                    throw new moodle_exception('lti_error_deletecomplete', 'local_coderunner_agent');
                }
                $service->delete($regid);
                redirect($listurl, $str('lti_draftdeleted'), null, notification::NOTIFY_SUCCESS);

            default:
                throw new moodle_exception('invalidaction', 'error');
        }
    } catch (moodle_exception $e) {
        redirect($viewurl, $e->getMessage(), null, notification::NOTIFY_ERROR);
    }
}

// ── Pages ───────────────────────────────────────────────────────────────────────
echo $OUTPUT->header();
echo $OUTPUT->heading($str('lti_pagetitle'));

if (!enrol_is_enabled('lti') || !is_enabled_auth('lti')) {
    echo $OUTPUT->notification($str('lti_error_disabled'), notification::NOTIFY_ERROR);
    echo $OUTPUT->footer();
    exit;
}
if (!course_tool_registration::allowed_platform_origins()) {
    echo $OUTPUT->notification($str('lti_noallowlist_notice'), notification::NOTIFY_WARNING);
}

if (!$regid) {
    // List of this course's connections, and a form to start a new one.
    echo html_writer::tag('p', $str('lti_intro'));
    $connections = $service->connections_for_course($course->id);
    if ($connections) {
        echo ui::connections_table($connections, fn($c) => html_writer::link(new moodle_url($listurl, ['regid' => $c->id]),
            $str('lti_open'), ['class' => 'btn btn-secondary btn-sm']), false);
    }
    echo $OUTPUT->heading($str('lti_new'), 3);
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $listurl->out(false), 'class' => 'form-inline']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'create']);
    echo html_writer::label($str('lti_name'), 'lti-name', false, ['class' => 'mr-2']);
    echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'name', 'id' => 'lti-name', 'size' => 40,
        'class' => 'form-control mr-2', 'value' => format_string($course->fullname, true, ['context' => $context])]);
    echo html_writer::tag('button', $str('lti_start'), ['type' => 'submit', 'class' => 'btn btn-primary']);
    echo html_writer::end_tag('form');
    echo html_writer::tag('p', $str('lti_name_help'), ['class' => 'text-muted small mt-1']);
    echo $OUTPUT->footer();
    exit;
}

try {
    $link = $service->require_course_link($regid, $course->id);
    $registration = $service->get_registration($regid);
} catch (moodle_exception $e) {
    redirect($listurl, $e->getMessage(), null, notification::NOTIFY_ERROR);
}
$summary = $service->summary($registration);

if ($mode === 'delete') {
    echo $OUTPUT->confirm(
        $str('lti_deletedraft_confirm', s($registration->get_name())),
        new single_button(new moodle_url($viewurl, ['action' => 'deletedraft', 'sesskey' => sesskey()]),
            get_string('delete'), 'post', single_button::BUTTON_DANGER),
        $viewurl
    );
    echo $OUTPUT->footer();
    exit;
}

echo html_writer::div(html_writer::link($listurl, '« ' . $str('lti_back')), 'mb-3');
echo $OUTPUT->heading(s($registration->get_name()) . ' ' . ui::status_badge($summary), 3);

if ($summary->complete) {
    echo ui::status_card($summary, $viewurl);
}

// ① is done once the draft exists; ② the teacher sheet with the launch target; ③ the values sent back.
$options = $service->target_options($course);
$target = $options[$link->target] ?? $options[course_tool_registration::TARGET_COURSE];

echo $OUTPUT->heading($str('lti_step2'), 4, 'mt-4');
echo html_writer::tag('p', $str('lti_step2_help'));

echo html_writer::start_div('', ['id' => 'lti-target']);
echo $OUTPUT->heading($str('lti_target_heading'), 5);
echo html_writer::tag('p', $str('lti_target_help'), ['class' => 'small']);
$canpublish = has_all_capabilities(['moodle/course:enrolconfig', 'enrol/lti:config'], $context);
echo ui::target_form($options, $target->target, $viewurl, $canpublish);
echo html_writer::end_div();

$custom = course_tool_registration::custom_parameters($target);
echo $OUTPUT->heading($str('lti_sheet_heading'), 5, 'mt-4');
echo ui::teacher_sheet($service->teacher_sheet($registration, (string) $custom), $custom === null);
echo html_writer::tag('p', $str('lti_sheet_after'), ['class' => 'small']);

echo $OUTPUT->heading($str('lti_step3'), 4, 'mt-4');
echo html_writer::tag('p', $str('lti_step3_help'));
echo ui::complete_form($viewurl, $summary);

if (!$summary->complete) {
    echo html_writer::div(
        html_writer::link(new moodle_url($viewurl, ['mode' => 'delete']), $str('lti_deletedraft'),
            ['class' => 'btn btn-outline-danger btn-sm']),
        'mt-4'
    );
} else {
    echo html_writer::tag('p', $str('lti_delete_adminonly'), ['class' => 'text-muted small mt-4']);
}

echo $OUTPUT->footer();
