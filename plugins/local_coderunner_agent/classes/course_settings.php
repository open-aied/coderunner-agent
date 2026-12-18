<?php
namespace local_coderunner_agent;

defined('MOODLE_INTERNAL') || die();

/**
 * Per-course switches set on the teaching console (console.php).
 *
 * Stored as plugin config so the student panel can read them without a query of its own
 * (get_config() is cached).
 */
class course_settings {

    private const COMPONENT = 'local_coderunner_agent';

    /**
     * Whether students of the course see the Agent panel beside CodeRunner questions (default: yes).
     *
     * @param int $courseid
     * @return bool
     */
    public static function agent_enabled(int $courseid): bool {
        if ($courseid <= SITEID) {
            return true;
        }
        return empty(get_config(self::COMPONENT, self::agent_off_key($courseid)));
    }

    /**
     * Turn the Agent panel on or off for a course.
     *
     * @param int $courseid
     * @param bool $enabled
     */
    public static function set_agent_enabled(int $courseid, bool $enabled): void {
        if ($enabled) {
            unset_config(self::agent_off_key($courseid), self::COMPONENT);
        } else {
            set_config(self::agent_off_key($courseid), 1, self::COMPONENT);
        }
    }

    /**
     * Forget the course's switches when it is deleted (db/events.php).
     *
     * @param \core\event\course_deleted $event
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        unset_config(self::agent_off_key((int) $event->objectid), self::COMPONENT);
    }

    private static function agent_off_key(int $courseid): string {
        return 'agentoff_' . $courseid;
    }
}
