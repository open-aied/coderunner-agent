<?php
namespace local_coderunner_agent\console;

defined('MOODLE_INTERNAL') || die();

use context_course;
use stdClass;

/**
 * Figures for the teaching console (console.php): the courses a teacher manages and, for one course, a few counts
 * shown on its tiles. Read-only; everything else happens on Moodle's own pages.
 */
class repository {

    /** Capability that makes a course show up on the console. */
    public const MANAGE_CAPABILITY = 'moodle/course:update';

    /** Seconds the navigation keeps its "can use the console" answer. */
    private const ACCESS_TTL = 300;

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
     * The category where the user can create a course, if any (moodle/course:create in a category or the system).
     *
     * @return \core_course_category|null
     */
    public static function new_course_category(): ?\core_course_category {
        return \core_course_category::get_nearest_editable_subcategory(\core_course_category::top(), ['create']);
    }

    /**
     * Whether the user has anything to do on the console: a course they can edit, a category where they can create
     * one, or site configuration. Used by console.php, console_status.php and the navigation entry; the latter runs on
     * every page, so the answer is kept in the session for a few minutes. The console pages themselves pass $fresh,
     * so a newly added teacher is never turned away; the fresh answer refreshes the cache.
     *
     * @param bool $fresh check now instead of using the cached answer
     * @return bool
     */
    public static function user_can_use_console(bool $fresh = false): bool {
        global $SESSION, $USER;
        if (!isloggedin() || isguestuser()) {
            return false;
        }
        if (has_capability('moodle/site:config', \context_system::instance())) {
            return true;
        }
        $cached = $SESSION->local_coderunner_agent_console ?? null;
        if ($fresh || !is_array($cached) || !isset($cached['userid'], $cached['can'], $cached['time'])
                || $cached['userid'] !== (int) $USER->id || $cached['time'] < time() - self::ACCESS_TTL) {
            $can = (bool) get_user_capability_course(self::MANAGE_CAPABILITY, $USER->id, true, '', '', 1)
                || self::new_course_category() !== null;
            $cached = ['userid' => (int) $USER->id, 'can' => $can, 'time' => time()];
            $SESSION->local_coderunner_agent_console = $cached;
        }
        return $cached['can'];
    }

    /**
     * Counts shown on the course tiles.
     *
     * @param int $courseid
     * @return stdClass {students, questions (latest version of each CodeRunner question, prototypes left out, in the
     *                  course's question banks and those of its activities)}
     */
    public static function course_stats(int $courseid): stdClass {
        global $DB;
        $context = context_course::instance($courseid);
        $questions = $DB->count_records_sql(
            "SELECT COUNT(DISTINCT qbe.id)
               FROM {context} ctx
               JOIN {question_categories} qc ON qc.contextid = ctx.id
               JOIN {question_bank_entries} qbe ON qbe.questioncategoryid = qc.id
               JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id
               JOIN {question} q ON q.id = qv.questionid
               JOIN {question_coderunner_options} o ON o.questionid = q.id
              WHERE (ctx.id = :ctxid OR ctx.path LIKE :ctxpath)
                AND q.qtype = 'coderunner' AND o.prototypetype = 0 AND qv.status <> :hidden
                AND qv.version = (SELECT MAX(v2.version) FROM {question_versions} v2
                                   WHERE v2.questionbankentryid = qbe.id)",
            ['ctxid' => $context->id, 'ctxpath' => $context->path . '/%', 'hidden' => 'hidden']);
        return (object) [
            'students' => count_enrolled_users($context, 'mod/quiz:attempt', 0, true),
            'questions' => $questions,
        ];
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
