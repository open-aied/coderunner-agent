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
 * Moodle for their course, publish the course it launches into, see whether it works, and delete it.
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
$from = optional_param('from', '', PARAM_ALPHA);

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
                $registration = $service->create_draft($course->id, (int) $USER->id);
                redirect(new moodle_url($listurl, ['regid' => $registration->get_id()]), $str('lti_created'), null,
                    notification::NOTIFY_SUCCESS);

            case 'publish':
                $service->require_course_link($regid, $course->id);
                require_capability('moodle/course:enrolconfig', $context);
                require_capability('enrol/lti:config', $context);
                $service->publish($course);
                redirect(new moodle_url($viewurl, [], 'lti-target'), $str('lti_published'), null,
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

            case 'delete':
                // Teachers may delete any connection of their course; enrolments are kept (see delete()).
                $service->require_course_link($regid, $course->id);
                $registration = $service->get_registration($regid);
                $complete = $registration->is_complete();
                $impact = $service->delete($regid);
                redirect($listurl, $complete
                    ? $str('lti_deleted', (object) ['name' => s($registration->get_name()), 'users' => $impact->users])
                    : $str('lti_draftdeleted'), null, notification::NOTIFY_SUCCESS);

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
    // List of this course's connections, and a button to start a new one.
    echo html_writer::tag('p', $str('lti_intro'));
    $connections = $service->connections_for_course($course->id);
    if ($connections) {
        echo ui::connections_table($connections, fn($c) => ui::actions_menu([
            [new moodle_url($listurl, ['regid' => $c->id]), get_string('edit'), false],
            [new moodle_url($listurl, ['regid' => $c->id, 'mode' => 'delete', 'from' => 'list']), get_string('delete'), true],
        ]), false);
    }
    echo html_writer::div(ui::post_button($listurl, ['action' => 'create'], $str('lti_new'), 'btn btn-primary'), 'mt-3');
    echo $OUTPUT->footer();
    exit;
}

try {
    $service->require_course_link($regid, $course->id);
    $registration = $service->get_registration($regid);
} catch (moodle_exception $e) {
    redirect($listurl, $e->getMessage(), null, notification::NOTIFY_ERROR);
}
$summary = $service->summary($registration);

if ($mode === 'delete') {
    echo $OUTPUT->confirm(
        ui::delete_confirm_message($registration, $service->deletion_impact($regid)),
        new single_button(new moodle_url($viewurl, ['action' => 'delete', 'sesskey' => sesskey()]),
            get_string('delete'), 'post', single_button::BUTTON_DANGER),
        $from === 'list' ? $listurl : $viewurl
    );
    echo $OUTPUT->footer();
    exit;
}

echo html_writer::div(html_writer::link($listurl, '« ' . $str('lti_back')), 'mb-3');
echo $OUTPUT->heading(s($registration->get_name()) . ' ' . ui::status_badge($summary), 3);

if ($summary->complete) {
    echo ui::status_card($summary, $viewurl);
}

// Step 1: the teacher sheet pointing at this course; step 2: the values sent back.
$target = $service->course_target($course);

echo html_writer::start_div('', ['id' => 'lti-target']);
echo $OUTPUT->heading($str('lti_step1'), 4, 'mt-4');
echo html_writer::tag('p', $str('lti_step1_help'));
$canpublish = has_all_capabilities(['moodle/course:enrolconfig', 'enrol/lti:config'], $context);
echo ui::course_target($target, $viewurl, $canpublish);
echo html_writer::end_div();

$custom = course_tool_registration::custom_parameters($target);
echo ui::teacher_sheet($service->teacher_sheet($registration, (string) $custom), $custom === null);
echo html_writer::tag('p', $str('lti_sheet_after'), ['class' => 'small']);

echo $OUTPUT->heading($str('lti_step2'), 4, 'mt-4');
echo html_writer::tag('p', $str('lti_step2_help'));
echo ui::complete_form($viewurl, $summary);

echo html_writer::div(
    html_writer::link(new moodle_url($viewurl, ['mode' => 'delete']), $str($summary->complete ? 'lti_delete' : 'lti_deletedraft'),
        ['class' => 'btn btn-outline-danger btn-sm']),
    'mt-4'
);

echo $OUTPUT->footer();
