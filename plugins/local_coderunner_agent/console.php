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
 * CodeRunner console: the starting point for teachers and administrators. A navigation page: service status,
 * a course switcher, and tiles that link to Moodle's own pages for the selected course (questions, quizzes,
 * grades, Agent, university Moodle) and to the site tools. Each tile shows at most a few figures, so the page
 * keeps its size however many questions or quizzes a course has. docs/console.md.
 *
 * @package    local_coderunner_agent
 * @copyright  2026 CodeRunner Agent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\output\notification;
use local_coderunner_agent\console\repository;
use local_coderunner_agent\course_settings;
use local_coderunner_agent\hook_callbacks;
use local_coderunner_agent\lti\course_tool_registration;
use local_coderunner_agent\site_profile;

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/questionlib.php');

$courseid = optional_param('courseid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

require_login(null, false);
if (isguestuser()) {
    // The console can be the start page, which Moodle also applies to guests.
    redirect(new moodle_url('/course/index.php'));
}

$component = 'local_coderunner_agent';
$str = fn(string $id, $a = null) => get_string($id, $component, $a);
$systemcontext = context_system::instance();
$isadmin = has_capability('moodle/site:config', $systemcontext);
$courses = repository::courses((int) $USER->id);
$newcoursecategory = repository::new_course_category();

// Students (and anyone else with nothing to manage) land here when the console is the start page.
if (!repository::user_can_use_console(true)) {
    redirect(new moodle_url('/my/courses.php'));
}

// Selected course: the one asked for, else the last one used, else the first.
if ($courseid && !isset($courses[$courseid])) {
    throw new required_capability_exception(context_course::instance($courseid), repository::MANAGE_CAPABILITY,
        'nopermissions', '');
}
if (!$courseid) {
    $last = (int) get_user_preferences(\local_coderunner_agent\privacy\provider::PREF_CONSOLE_COURSE, 0);
    $courseid = isset($courses[$last]) ? $last : (int) (array_key_first($courses) ?? 0);
}
if ($courseid) {
    set_user_preference(\local_coderunner_agent\privacy\provider::PREF_CONSOLE_COURSE, $courseid);
}

$baseurl = new moodle_url('/local/coderunner_agent/console.php');
$courseurl = $courseid ? new moodle_url($baseurl, ['courseid' => $courseid]) : $baseurl;

// ── Action (POST only): the per-course Agent switch ─────────────────────────────
if ($action !== '') {
    require_sesskey();
    if ($action !== 'agent' || !$courseid) {
        throw new moodle_exception('invalidaction', 'error');
    }
    require_capability(repository::MANAGE_CAPABILITY, context_course::instance($courseid));
    $enable = required_param('enable', PARAM_BOOL);
    course_settings::set_agent_enabled($courseid, $enable);
    redirect($courseurl, $str($enable ? 'console_agent_turnedon' : 'console_agent_turnedoff'), null,
        notification::NOTIFY_SUCCESS);
}

$PAGE->set_url($courseurl);
$PAGE->set_context($systemcontext);
$PAGE->set_pagelayout('standard');
// The page URL carries ?courseid=, so name the top navigation tab (hook_callbacks::primary_extend) explicitly.
$PAGE->set_primary_active_tab(hook_callbacks::CONSOLE_NAV_KEY);
$PAGE->set_title($str('console'));
$PAGE->set_heading($str('console'));

$link = fn(string $path, array $params = []) => (new moodle_url($path, $params))->out(false);
$item = fn(string $label, string $url, bool $primary = false) => ['label' => $label, 'url' => $url, 'primary' => $primary];

// ── Course switcher ─────────────────────────────────────────────────────────────
$options = [];
foreach ($courses as $c) {
    $ctx = context_course::instance($c->id);
    $options[] = [
        'id' => $c->id,
        // Mustache escapes, so format_string() must not.
        'label' => format_string($c->fullname, true, ['context' => $ctx, 'escape' => false]) . ' ('
            . format_string($c->shortname, true, ['context' => $ctx, 'escape' => false]) . ')'
            . ($c->visible ? '' : ' – ' . $str('console_hidden')),
        'selected' => (int) $c->id === $courseid,
    ];
}

// ── Tiles of the selected course ────────────────────────────────────────────────
$coursedata = null;
if ($courseid) {
    $course = get_course($courseid);
    $context = context_course::instance($courseid);
    $stats = repository::course_stats($courseid);
    $quizzes = repository::quiz_summary($course);
    $returnurl = '/local/coderunner_agent/console.php?courseid=' . $courseid;
    $tiles = [];

    $tiles[] = [
        'key' => 'course', 'icon' => 'i/course', 'title' => $str('console_tile_course'),
        'figure' => $stats->students, 'figurelabel' => $str('console_students'),
        'links' => [
            $item($str('console_opencourse'), $link('/course/view.php', ['id' => $courseid]), true),
            $item(get_string('participants'), $link('/user/index.php', ['id' => $courseid])),
            // course/edit.php only honours returnurl with the sesskey.
            $item(get_string('settings'), $link('/course/edit.php',
                ['id' => $courseid, 'returnto' => 'url', 'returnurl' => $returnurl, 'sesskey' => sesskey()])),
        ],
    ];

    $links = [$item(get_string('questionbank', 'question'), $link('/question/edit.php', ['courseid' => $courseid]), true)];
    if (has_capability('moodle/question:add', $context)) {
        $category = question_get_default_category($context->id);
        if ($category) {
            $links[] = $item($str('console_newquestion'), $link('/question/bank/editquestion/question.php',
                ['courseid' => $courseid, 'category' => $category->id, 'qtype' => 'coderunner', 'returnurl' => $returnurl]));
        }
        $links[] = $item($str('console_importquestions'),
            $link('/question/bank/importquestions/import.php', ['courseid' => $courseid]));
    }
    $tiles[] = [
        'key' => 'questions', 'icon' => 'i/questions', 'title' => $str('console_tile_questions'),
        'figure' => $stats->questions, 'figurelabel' => $str('console_coderunnerquestions'),
        'links' => $links,
    ];

    $links = [$item($str('console_allquizzes'), $link('/mod/quiz/index.php', ['id' => $courseid]), true)];
    if (has_capability('mod/quiz:addinstance', $context)) {
        $links[] = $item($str('console_addquiz'),
            $link('/course/modedit.php', ['add' => 'quiz', 'course' => $courseid, 'section' => 0, 'return' => 0]));
    }
    $tiles[] = [
        'key' => 'quizzes', 'icon' => 'icon', 'iconcomponent' => 'mod_quiz', 'title' => $str('console_tile_quizzes'),
        'figure' => $quizzes->total, 'figurelabel' => $str('console_quizzes'),
        'note' => $str('console_quiz_summary', $quizzes),
        'links' => $links,
    ];

    if (has_capability('moodle/grade:viewall', $context)) {
        $tiles[] = [
            'key' => 'grades', 'icon' => 'i/grades', 'title' => $str('console_tile_grades'),
            'note' => $str('console_grades_note'),
            'links' => [
                $item(get_string('gradebook', 'grades'), $link('/grade/report/grader/index.php', ['id' => $courseid]), true),
                $item($str('console_exportgrades'), $link('/grade/export/index.php', ['id' => $courseid])),
            ],
        ];
    }

    $candashboard = has_capability('local/coderunner_agent:viewdashboard', $context);
    $agentenabled = course_settings::agent_enabled($courseid);
    $tiles[] = [
        'key' => 'agent', 'icon' => 't/message', 'title' => $str('console_tile_agent'),
        'badge' => $agentenabled ? $str('on') : $str('off'), 'badgeon' => $agentenabled,
        'figure' => $candashboard ? '–' : null, 'figurelabel' => $str('console_agent_interactions'),
        'figurestat' => $candashboard ? 'total_interactions' : '',
        'note' => $agentenabled ? $str('console_agent_on_help') : $str('console_agent_off_help'),
        'links' => $candashboard
            ? [$item($str('dashboard'), $link('/local/coderunner_agent/index.php', ['course_id' => $courseid]), true)] : [],
        'toggle' => ['enable' => $agentenabled ? 0 : 1,
            'label' => $agentenabled ? $str('console_agent_turnoff') : $str('console_agent_turnon')],
    ];

    if (enrol_is_enabled('lti')) {
        $connected = 0;
        $unfinished = 0;
        foreach ((new course_tool_registration())->connections_for_course($courseid) as $summary) {
            $summary->complete ? $connected++ : $unfinished++;
        }
        $tiles[] = [
            'key' => 'lti', 'icon' => 'i/externallink', 'title' => $str('lti_pagetitle'),
            'figure' => $connected, 'figurelabel' => $str('console_lti_connected'),
            'note' => $unfinished ? $str('console_lti_unfinished', $unfinished) : ($connected ? '' : $str('console_lti_none')),
            'links' => has_capability('local/coderunner_agent:managelti', $context)
                ? [$item($str('console_lti_manage'), $link('/local/coderunner_agent/lti.php', ['courseid' => $courseid]), true)]
                : [],
        ];
    }

    $coursedata = [
        'id' => $courseid,
        'fullname' => format_string($course->fullname, true, ['context' => $context, 'escape' => false]),
        'hidden' => !$course->visible,
        'tiles' => $tiles,
    ];
}

// ── Site tools (admins) ─────────────────────────────────────────────────────────
$sitetiles = null;
if ($isadmin) {
    $profileapplied = site_profile::is_applied();
    $sitetiles = [
        [
            'key' => 'coderunner', 'icon' => 'i/settings', 'title' => $str('console_tile_coderunner'),
            'links' => [
                $item($str('console_tool_coderunner'), $link('/admin/settings.php', ['section' => 'qtypesettingcoderunner']), true),
                $item($str('console_tool_bulktest'), $link('/question/type/coderunner/bulktestindex.php')),
                $item($str('console_tool_sitebank'), $link('/question/edit.php', ['courseid' => SITEID])),
            ],
        ],
        [
            'key' => 'siteagent', 'icon' => 'i/report', 'title' => $str('console_tile_agent'),
            'links' => [
                $item($str('console_tool_sitedashboard'), $link('/local/coderunner_agent/index.php'), true),
                $item($str('agentsettings'), $link('/admin/settings.php', ['section' => 'local_coderunner_agent_settings'])),
            ],
        ],
        [
            'key' => 'people', 'icon' => 'i/users', 'title' => $str('console_tile_people'),
            'links' => [
                $item(get_string('userlist', 'admin'), $link('/admin/user.php'), true),
                $item(get_string('uploadusers', 'tool_uploaduser'), $link('/admin/tool/uploaduser/index.php')),
                $item(get_string('coursemgmt', 'admin'), $link('/course/management.php')),
            ],
        ],
        [
            'key' => 'sitelti', 'icon' => 'i/externallink', 'title' => $str('lti_pagetitle'),
            'links' => [
                $item($str('lti_admin_pagetitle'), $link('/local/coderunner_agent/lti_admin.php'), true),
            ],
        ],
        [
            'key' => 'profile', 'icon' => 'i/hide', 'title' => $str('console_profile'),
            'badge' => $profileapplied ? $str('console_profile_on') : $str('console_profile_off'),
            'badgeon' => $profileapplied,
            'note' => $str('console_profile_short'),
            'links' => [$item($str('console_profile_manage'), $link('/local/coderunner_agent/site_profile.php'), true)],
        ],
        [
            'key' => 'admin', 'icon' => 'i/settings', 'title' => get_string('administrationsite'),
            'links' => [
                $item(get_string('notifications'), $link('/admin/index.php'), true),
                $item(get_string('administrationsite'), $link('/admin/search.php')),
            ],
        ],
    ];
}

// Every tile gets every key, so a missing one never resolves to a value of the page context in the template.
$normalise = fn(array $tiles) => array_map(fn(array $t) => $t + [
    'iconcomponent' => 'core', 'badge' => '', 'badgeon' => false, 'note' => '', 'figurestat' => '', 'links' => [],
    'toggle' => null, 'hasfigure' => array_key_exists('figure', $t) && $t['figure'] !== null, 'figure' => '',
    'figurelabel' => '',
], $tiles);
if ($coursedata) {
    $coursedata['tiles'] = $normalise($coursedata['tiles']);
}

$data = [
    'sesskey' => sesskey(),
    'actionurl' => $courseurl->out(false),
    'switchurl' => $baseurl->out(false),
    'courses' => $options,
    'hascourses' => (bool) $options,
    'newcourseurl' => $newcoursecategory
        ? $link('/course/edit.php', ['category' => $newcoursecategory->id, 'returnto' => 'url',
            'returnurl' => '/local/coderunner_agent/console.php', 'sesskey' => sesskey()])
        : '',
    'course' => $coursedata,
    'sitetiles' => $sitetiles ? $normalise($sitetiles) : [],
    'hassitetiles' => (bool) $sitetiles,
];

$PAGE->requires->js_call_amd('local_coderunner_agent/console', 'init', [[
    'statusUrl' => $link('/local/coderunner_agent/console_status.php'),
    'proxyUrl' => $link('/local/coderunner_agent/api.php'),
    'courseId' => $courseid && has_capability('local/coderunner_agent:viewdashboard', context_course::instance($courseid))
        ? $courseid : 0,
]]);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_coderunner_agent/console', $data);
echo $OUTPUT->footer();
