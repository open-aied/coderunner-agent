<?php
namespace local_coderunner_agent\console;

defined('MOODLE_INTERNAL') || die();

use context_course;
use local_coderunner_agent\course_settings;
use local_coderunner_agent\lti\course_tool_registration;
use stdClass;

/**
 * Figures for the teaching console (console.php): the courses a teacher manages and, for one course, a few counts
 * shown on its tiles. Read-only; everything else happens on Moodle's own pages.
 */
class repository {

    /** Capability that makes a course show up on the console. */
    public const MANAGE_CAPABILITY = 'moodle/course:update';

    /**
     * Courses the user can edit, by name.
     *
     * @param int $userid
     * @return stdClass[] course records (id, fullname, shortname, visible, category, startdate) keyed by id
     */
    public static function courses(int $userid): array {
        $courses = get_user_capability_course(self::MANAGE_CAPABILITY, $userid, true,
            'fullname, shortname, visible, category, startdate', 'fullname ASC');
        $result = [];
        foreach ($courses ?: [] as $course) {
            if ((int) $course->id !== (int) SITEID) {
                $result[(int) $course->id] = $course;
            }
        }
        return $result;
    }

    /**
     * Whether the user has anything to do on the console (cheap enough for every page: cached in the session).
     *
     * @return bool
     */
    public static function user_can_use_console(): bool {
        global $SESSION, $USER;
        if (!isloggedin() || isguestuser()) {
            return false;
        }
        if (is_siteadmin()) {
            return true;
        }
        $cached = $SESSION->local_coderunner_agent_console ?? null;
        if (!is_array($cached) || $cached['userid'] !== (int) $USER->id) {
            $can = has_capability('moodle/course:create', \context_system::instance())
                || (bool) get_user_capability_course(self::MANAGE_CAPABILITY, $USER->id, true, '', '', 1);
            $cached = ['userid' => (int) $USER->id, 'can' => $can];
            $SESSION->local_coderunner_agent_console = $cached;
        }
        return $cached['can'];
    }

    /**
     * Counts shown on each course card.
     *
     * @param int[] $courseids
     * @return array<int, stdClass> courseid => {students, questions, quizzes, connections, agent}
     */
    public static function course_stats(array $courseids): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);

        $questions = $DB->get_records_sql_menu(
            "SELECT cctx.instanceid, COUNT(DISTINCT qbe.id)
               FROM {context} cctx
               JOIN {context} ctx ON ctx.id = cctx.id OR ctx.path LIKE " . $DB->sql_concat('cctx.path', "'/%'") . "
               JOIN {question_categories} qc ON qc.contextid = ctx.id
               JOIN {question_bank_entries} qbe ON qbe.questioncategoryid = qc.id
               JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id
               JOIN {question} q ON q.id = qv.questionid
               JOIN {question_coderunner_options} o ON o.questionid = q.id
              WHERE cctx.contextlevel = :courselevel AND cctx.instanceid $insql
                AND q.qtype = 'coderunner' AND o.prototypetype = 0 AND qv.status <> :hidden
                AND qv.version = (SELECT MAX(v2.version) FROM {question_versions} v2
                                   WHERE v2.questionbankentryid = qbe.id)
           GROUP BY cctx.instanceid",
            $params + ['courselevel' => CONTEXT_COURSE, 'hidden' => 'hidden']);

        $quizzes = $DB->get_records_sql_menu(
            "SELECT course, COUNT(1) FROM {quiz} WHERE course $insql GROUP BY course", $params);

        $connections = $DB->get_records_sql_menu(
            "SELECT l.courseid, COUNT(1)
               FROM {" . course_tool_registration::LINK_TABLE . "} l
               JOIN {enrol_lti_app_registration} r ON r.id = l.registrationid
              WHERE l.courseid $insql AND r.status = 1
           GROUP BY l.courseid", $params);

        $stats = [];
        foreach ($courseids as $courseid) {
            $stats[$courseid] = (object) [
                'students' => count_enrolled_users(context_course::instance($courseid), 'mod/quiz:attempt', 0, true),
                'questions' => (int) ($questions[$courseid] ?? 0),
                'quizzes' => (int) ($quizzes[$courseid] ?? 0),
                'connections' => (int) ($connections[$courseid] ?? 0),
                'agent' => course_settings::agent_enabled($courseid),
            ];
        }
        return $stats;
    }

    /**
     * Quiz figures of a course for the console's quiz tile (previews left out).
     *
     * @param stdClass $course
     * @return stdClass {total, open (open now and visible), finished (finished attempts)}
     */
    public static function quiz_summary(stdClass $course): stdClass {
        global $DB;
        $cms = get_fast_modinfo($course)->get_instances_of('quiz');
        $summary = (object) ['total' => count($cms), 'open' => 0, 'finished' => 0];
        if (!$cms) {
            return $summary;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($cms), SQL_PARAMS_NAMED);
        $now = time();
        foreach ($DB->get_records_select('quiz', "id $insql", $params, '', 'id, timeopen, timeclose') as $quiz) {
            $isopen = (!$quiz->timeopen || $quiz->timeopen <= $now) && (!$quiz->timeclose || $quiz->timeclose > $now);
            if ($isopen && $cms[$quiz->id]->visible) {
                $summary->open++;
            }
        }
        $summary->finished = $DB->count_records_select('quiz_attempts',
            "preview = 0 AND state = 'finished' AND quiz $insql", $params);
        return $summary;
    }
}
