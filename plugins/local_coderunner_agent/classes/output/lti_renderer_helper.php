<?php
namespace local_coderunner_agent\output;

defined('MOODLE_INTERNAL') || die();

use html_table;
use html_writer;
use moodle_url;
use stdClass;

/**
 * HTML pieces shared by lti.php (teachers) and lti_admin.php (admins). docs/lti-1.3-integration.md §6.6.
 */
class lti_renderer_helper {

    private const COMPONENT = 'local_coderunner_agent';

    /**
     * Draft / connected / key check failed.
     *
     * @param stdClass $summary from course_tool_registration::summary()
     * @return string
     */
    public static function status_badge(stdClass $summary): string {
        if (!$summary->complete) {
            return html_writer::span(self::str('lti_status_draft'), 'badge badge-secondary bg-secondary');
        }
        if ($summary->check && !$summary->check->ok) {
            return html_writer::span(self::str('lti_status_checkfailed'), 'badge badge-warning bg-warning text-dark');
        }
        return html_writer::span(self::str('lti_status_connected'), 'badge badge-success bg-success');
    }

    /**
     * Table of connections.
     *
     * @param stdClass[] $connections summaries
     * @param callable $actions fn(stdClass $summary): string, HTML for the last column
     * @param bool $admin also show course, creator and creation time
     * @return string
     */
    public static function connections_table(array $connections, callable $actions, bool $admin): string {
        global $DB;
        $table = new html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = [self::str('lti_col_name'), self::str('lti_col_status')];
        if ($admin) {
            $table->head[] = get_string('course');
        }
        array_push($table->head, self::str('lti_col_platform'), self::str('lti_col_clientid'),
            self::str('lti_col_deployment'), self::str('lti_col_lastlaunch'), self::str('lti_col_users'));
        if ($admin) {
            array_push($table->head, self::str('lti_col_createdby'), self::str('lti_col_created'));
        }
        $table->head[] = '';
        foreach ($connections as $c) {
            $row = [s($c->name), self::status_badge($c)];
            if ($admin) {
                $course = $c->courseid ? $DB->get_record('course', ['id' => $c->courseid], 'id, shortname') : null;
                $row[] = $course
                    ? html_writer::link(new moodle_url('/local/coderunner_agent/lti.php', ['courseid' => $course->id]),
                        s($course->shortname))
                    : '—';
            }
            array_push($row,
                $c->platform ? s($c->platform) : '—',
                $c->clientid ? html_writer::tag('code', s($c->clientid)) : '—',
                $c->deploymentids ? s(implode(', ', $c->deploymentids)) : '—',
                $c->usage->lastlaunch ? userdate($c->usage->lastlaunch, get_string('strftimedatetimeshort', 'langconfig')) : '—',
                (string) $c->usage->users
            );
            if ($admin) {
                $creator = $c->createdby ? \core_user::get_user($c->createdby) : null;
                array_push($row,
                    $creator ? fullname($creator) : '—',
                    $c->timecreated ? userdate($c->timecreated, get_string('strftimedatefullshort', 'langconfig')) : '—');
            }
            $row[] = $actions($c);
            $table->data[] = $row;
        }
        return html_writer::table($table);
    }

    /**
     * What a completed connection looks like: platform, IDs, the latest key check and launch.
     *
     * @param stdClass $summary
     * @param moodle_url $viewurl page to post "check again" to
     * @return string
     */
    public static function status_card(stdClass $summary, moodle_url $viewurl): string {
        $rows = [
            self::str('lti_col_platform') => s($summary->platform),
            self::str('lti_col_clientid') => html_writer::tag('code', s($summary->clientid)),
            self::str('lti_col_deployment') => s(implode(', ', $summary->deploymentids)),
        ];
        if ($summary->check) {
            $rows[self::str('lti_lastcheck')] = ($summary->check->ok ? '✓ ' : '✗ ') . s($summary->check->message)
                . html_writer::div(userdate($summary->check->time), 'text-muted small');
        }
        $usage = $summary->usage;
        if ($usage->lastlaunch) {
            $where = '';
            if ($usage->lastcontextid && ($ctx = \context::instance_by_id($usage->lastcontextid, IGNORE_MISSING))) {
                $where = ' → ' . html_writer::link($ctx->get_url(), s($ctx->get_context_name(false, true)));
            }
            $rows[self::str('lti_col_lastlaunch')] = userdate($usage->lastlaunch) . $where;
        } else {
            $rows[self::str('lti_col_lastlaunch')] = self::str('lti_nolaunch');
        }
        $rows[self::str('lti_col_users')] = (string) $usage->users;

        $html = html_writer::start_tag('dl', ['class' => 'row mb-2']);
        foreach ($rows as $label => $value) {
            $html .= html_writer::tag('dt', $label, ['class' => 'col-sm-3']);
            $html .= html_writer::tag('dd', $value, ['class' => 'col-sm-9']);
        }
        $html .= html_writer::end_tag('dl');
        $html .= self::post_button($viewurl, ['action' => 'recheck'], self::str('lti_recheck'), 'btn btn-secondary btn-sm');
        return html_writer::div($html, 'card card-body mb-3');
    }

    /**
     * Radio list of launch targets with an explanation each, and "publish" buttons for targets that are
     * not published yet.
     *
     * @param stdClass[] $options from course_tool_registration::target_options()
     * @param string $current chosen target
     * @param moodle_url $viewurl
     * @param bool $canpublish whether the user may publish resources in this course
     * @return string
     */
    public static function target_form(array $options, string $current, moodle_url $viewurl, bool $canpublish): string {
        $html = html_writer::start_tag('form', ['method' => 'post', 'action' => $viewurl->out(false)]);
        $html .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        $html .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'target']);
        foreach ($options as $option) {
            $id = 'lti-target-' . preg_replace('/[^a-z0-9]/', '-', $option->target);
            $radio = html_writer::empty_tag('input', ['type' => 'radio', 'name' => 'target', 'value' => $option->target,
                'id' => $id, 'class' => 'form-check-input'] + ($option->target === $current ? ['checked' => 'checked'] : []));
            $title = self::str('lti_target_' . $option->kind, $option->name);
            $label = html_writer::label(html_writer::tag('strong', $title), $id, false, ['class' => 'form-check-label']);
            $details = html_writer::div(self::str('lti_target_' . $option->kind . '_help'), 'small');
            if ($option->url) {
                $details .= html_writer::div(self::str('lti_target_reaches') . ' '
                    . html_writer::link($option->url, s($option->url->out(false))), 'small text-muted');
                if ($option->tool) {
                    $details .= html_writer::div(self::str('lti_target_published', s($option->tool->uuid)),
                        'small text-muted');
                } else if ($canpublish) {
                    $details .= html_writer::tag('button', self::str('lti_publish'), ['type' => 'submit', 'name' => 'publish',
                        'value' => $option->target, 'class' => 'btn btn-outline-primary btn-sm mt-1']);
                } else {
                    $details .= html_writer::div(self::str('lti_target_notpublished'), 'small text-warning');
                }
            }
            $html .= html_writer::div($radio . $label . $details, 'form-check mb-3');
        }
        $html .= html_writer::tag('button', self::str('lti_target_save'), ['type' => 'submit',
            'class' => 'btn btn-primary btn-sm']);
        $html .= html_writer::end_tag('form');
        return html_writer::div($html, 'card card-body');
    }

    /**
     * The values the teacher enters in the official Moodle, with copy buttons.
     *
     * @param array[] $rows from course_tool_registration::teacher_sheet()
     * @param bool $targetunpublished the chosen target is not published yet, so there is no id to give
     * @return string
     */
    public static function teacher_sheet(array $rows, bool $targetunpublished): string {
        $table = new html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = [self::str('lti_sheet_field'), self::str('lti_sheet_value'), ''];
        foreach ($rows as $i => $row) {
            $iscustom = strpos($row['label'], 'カスタムパラメータ') === 0;
            $label = s($row['label']);
            if ($row['change']) {
                $label .= ' ' . html_writer::span(self::str('lti_sheet_change'), 'badge badge-info bg-info text-dark');
            }
            $copy = '';
            if ($iscustom && $targetunpublished) {
                $value = html_writer::span(self::str('lti_sheet_custom_unpublished'), 'text-warning');
            } else if ($iscustom && $row['value'] === '') {
                $value = html_writer::span(self::str('lti_sheet_custom_empty'), 'text-muted');
            } else {
                $id = 'lti-sheet-' . $i;
                $value = html_writer::tag('pre', s($row['value']), ['id' => $id, 'class' => 'mb-0',
                    'style' => 'white-space: pre-wrap; word-break: break-all;']);
                $copy = html_writer::tag('button', get_string('copytoclipboard'), ['type' => 'button',
                    'class' => 'btn btn-link btn-sm p-0', 'data-action' => 'copytoclipboard',
                    'data-clipboard-target' => '#' . $id]);
            }
            $table->data[] = [$label, $value, $copy];
        }
        return html_writer::table($table);
    }

    /**
     * Step ③: the course tool edit page URL and client ID.
     *
     * @param moodle_url $viewurl
     * @param stdClass $summary
     * @return string
     */
    public static function complete_form(moodle_url $viewurl, stdClass $summary): string {
        $html = html_writer::start_tag('form', ['method' => 'post', 'action' => $viewurl->out(false)]);
        $html .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        $html .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'complete']);
        $html .= html_writer::div(
            html_writer::label(self::str('lti_editurl'), 'lti-editurl')
            . html_writer::empty_tag('input', ['type' => 'url', 'name' => 'editurl', 'id' => 'lti-editurl', 'required' => 'required',
                'class' => 'form-control', 'placeholder' => 'https://…/mod/lti/coursetooledit.php?course=…&typeid=…'])
            . html_writer::div(self::str('lti_editurl_help'), 'form-text text-muted small'),
            'form-group mb-2'
        );
        $html .= html_writer::div(
            html_writer::label(self::str('lti_clientid'), 'lti-clientid')
            . html_writer::empty_tag('input', ['type' => 'text', 'name' => 'clientid', 'id' => 'lti-clientid',
                'required' => 'required', 'class' => 'form-control', 'value' => (string) $summary->clientid]),
            'form-group mb-2'
        );
        $allowed = \local_coderunner_agent\lti\course_tool_registration::allowed_platform_origins();
        if ($allowed) {
            $html .= html_writer::div(self::str('lti_allowed', s(implode(', ', $allowed))), 'small text-muted mb-2');
        }
        $html .= html_writer::tag('button', self::str($summary->complete ? 'lti_complete_again' : 'lti_complete'),
            ['type' => 'submit', 'class' => 'btn btn-primary']);
        $html .= html_writer::end_tag('form');
        return html_writer::div($html, 'card card-body');
    }

    /**
     * A one-button POST form with sesskey.
     *
     * @param moodle_url $url
     * @param array $params
     * @param string $label
     * @param string $class
     * @return string
     */
    public static function post_button(moodle_url $url, array $params, string $label, string $class): string {
        $html = html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'd-inline']);
        foreach ($params + ['sesskey' => sesskey()] as $name => $value) {
            $html .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }
        $html .= html_writer::tag('button', $label, ['type' => 'submit', 'class' => $class]);
        return $html . html_writer::end_tag('form');
    }

    private static function str(string $id, $a = null): string {
        return get_string($id, self::COMPONENT, $a);
    }
}
