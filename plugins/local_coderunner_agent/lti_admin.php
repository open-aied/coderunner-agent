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
 * Every course-level LTI connection on this site, for site admins: check, show the teacher sheet,
 * delete without unenrolling anyone. docs/lti-1.3-integration.md §6.6.
 *
 * @package    local_coderunner_agent
 * @copyright  2026 CodeRunner Agent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\output\notification;
use local_coderunner_agent\lti\course_tool_registration;
use local_coderunner_agent\output\lti_renderer_helper as ui;

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$regid = optional_param('regid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$mode = optional_param('mode', '', PARAM_ALPHA);

admin_externalpage_setup('local_coderunner_agent_lti');
$PAGE->requires->js_amd_inline("require(['core/copy_to_clipboard']);");

$baseurl = new moodle_url('/local/coderunner_agent/lti_admin.php');
$service = new course_tool_registration();
$str = fn(string $id, $a = null) => get_string($id, 'local_coderunner_agent', $a);

if ($action !== '') {
    require_sesskey();
    try {
        switch ($action) {
            case 'recheck':
                $check = $service->check($regid);
                redirect($baseurl, s($service->get_registration($regid)->get_name()) . ': ' . $check->message, null,
                    $check->ok ? notification::NOTIFY_SUCCESS : notification::NOTIFY_WARNING);

            case 'delete':
                $name = $service->get_registration($regid)->get_name();
                $impact = $service->delete($regid);
                redirect($baseurl, $str('lti_deleted', (object) ['name' => s($name), 'users' => $impact->users]), null,
                    notification::NOTIFY_SUCCESS);

            default:
                throw new moodle_exception('invalidaction', 'error');
        }
    } catch (moodle_exception $e) {
        redirect($baseurl, $e->getMessage(), null, notification::NOTIFY_ERROR);
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('lti_admin_pagetitle'));

if ($regid && in_array($mode, ['delete', 'sheet'], true)) {
    try {
        $registration = $service->get_registration($regid);
    } catch (moodle_exception $e) {
        redirect($baseurl, $e->getMessage(), null, notification::NOTIFY_ERROR);
    }

    if ($mode === 'delete') {
        $impact = $service->deletion_impact($regid);
        $message = $str('lti_delete_confirm', s($registration->get_name()));
        if ($impact->users) {
            $message .= html_writer::tag('p', $str($impact->movetodeploymentid ? 'lti_delete_moveusers' : 'lti_delete_dropusers',
                $impact->users));
        }
        echo $OUTPUT->confirm(
            $message,
            new single_button(new moodle_url($baseurl, ['action' => 'delete', 'regid' => $regid, 'sesskey' => sesskey()]),
                get_string('delete'), 'post', single_button::BUTTON_DANGER),
            $baseurl
        );
    } else {
        // The teacher sheet, with the custom parameter the course chose (if made from a course page).
        $custom = '';
        $link = $service->get_link($regid);
        if ($link && $link->courseid && ($course = $DB->get_record('course', ['id' => $link->courseid]))) {
            $options = $service->target_options($course);
            $option = $options[$link->target] ?? $options[course_tool_registration::TARGET_COURSE];
            $custom = course_tool_registration::custom_parameters($option);
        }
        echo html_writer::div(html_writer::link($baseurl, '« ' . $str('lti_back')), 'mb-3');
        echo $OUTPUT->heading(s($registration->get_name()), 3);
        echo ui::teacher_sheet($service->teacher_sheet($registration, (string) $custom), $custom === null);
    }
    echo $OUTPUT->footer();
    exit;
}

$allowed = course_tool_registration::allowed_platform_origins();
echo $OUTPUT->notification($allowed ? $str('lti_allowed', s(implode(', ', $allowed))) : $str('lti_noallowlist_notice'),
    $allowed ? notification::NOTIFY_INFO : notification::NOTIFY_WARNING);
echo html_writer::tag('p', $str('lti_admin_intro'));

$connections = $service->all_connections();
if (!$connections) {
    echo $OUTPUT->notification($str('lti_none'), notification::NOTIFY_INFO);
} else {
    echo ui::connections_table($connections, function(stdClass $c) use ($baseurl, $str): string {
        $url = new moodle_url($baseurl, ['regid' => $c->id]);
        return html_writer::link(new moodle_url($url, ['mode' => 'sheet']), $str('lti_sheet'),
                ['class' => 'btn btn-link btn-sm']) . ' '
            . ($c->complete ? ui::post_button($baseurl, ['action' => 'recheck', 'regid' => $c->id], $str('lti_recheck'),
                'btn btn-link btn-sm') . ' ' : '')
            . html_writer::link(new moodle_url($url, ['mode' => 'delete']), get_string('delete'),
                ['class' => 'btn btn-link btn-sm text-danger']);
    }, true);
}

echo html_writer::tag('p', html_writer::link(new moodle_url('/admin/settings.php', ['section' => 'enrolsettingslti_registrations']),
    $str('lti_admin_core')), ['class' => 'small text-muted']);

echo $OUTPUT->footer();
