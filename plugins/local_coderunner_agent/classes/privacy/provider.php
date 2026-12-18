<?php
namespace local_coderunner_agent\privacy;

defined('MOODLE_INTERNAL') || die();

use context;
use context_user;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_coderunner_agent\lti\course_tool_registration;
use local_coderunner_agent\lti\identity_repository;

/**
 * Privacy API: the LTI identity table and the course LTI connections a user created (stored here),
 * and the Agent API (external location). Both tables are reported in the user's own context.
 *
 * Interactions stored by the Agent API are keyed by this site's user id only; requests to
 * export or delete them have to be handled on the Agent API side.
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\plugin\provider,
        \core_privacy\local\request\core_userlist_provider,
        \core_privacy\local\request\user_preference_provider {

    /** User preference: the course last opened on the CodeRunner console (console.php). */
    public const PREF_CONSOLE_COURSE = 'local_coderunner_agent_console_course';

    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(identity_repository::TABLE, [
            'userid' => 'privacy:metadata:lti_identity:userid',
            'issuer' => 'privacy:metadata:lti_identity:issuer',
            'sub' => 'privacy:metadata:lti_identity:sub',
            'platform_username' => 'privacy:metadata:lti_identity:platform_username',
            'platform_idnumber' => 'privacy:metadata:lti_identity:platform_idnumber',
            'locale' => 'privacy:metadata:lti_identity:locale',
            'last_context_id' => 'privacy:metadata:lti_identity:last_context_id',
            'last_context_title' => 'privacy:metadata:lti_identity:last_context_title',
            'timemodified' => 'privacy:metadata:lti_identity:timemodified',
        ], 'privacy:metadata:lti_identity');

        $collection->add_database_table(course_tool_registration::LINK_TABLE, [
            'createdby' => 'privacy:metadata:lti_link:createdby',
            'courseid' => 'privacy:metadata:lti_link:courseid',
            'timecreated' => 'privacy:metadata:lti_link:timecreated',
        ], 'privacy:metadata:lti_link');

        $collection->add_external_location_link('agentapi', [
            'userid' => 'privacy:metadata:agentapi:userid',
            'courseid' => 'privacy:metadata:agentapi:courseid',
            'studentcode' => 'privacy:metadata:agentapi:studentcode',
            'testresults' => 'privacy:metadata:agentapi:testresults',
            'rating' => 'privacy:metadata:agentapi:rating',
        ], 'privacy:metadata:agentapi');

        $collection->add_user_preference(self::PREF_CONSOLE_COURSE, 'privacy:metadata:preference:consolecourse');

        return $collection;
    }

    /**
     * Export the user's preferences of this plugin.
     *
     * @param int $userid
     */
    public static function export_user_preferences(int $userid) {
        $courseid = get_user_preferences(self::PREF_CONSOLE_COURSE, null, $userid);
        if ($courseid !== null) {
            writer::export_user_preference('local_coderunner_agent', self::PREF_CONSOLE_COURSE, $courseid,
                get_string('privacy:metadata:preference:consolecourse', 'local_coderunner_agent'));
        }
    }

    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        if (self::has_data($userid)) {
            $contextlist->add_user_context($userid);
        }
        return $contextlist;
    }

    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if ($context instanceof context_user && self::has_data((int) $context->instanceid)) {
            $userlist->add_user($context->instanceid);
        }
    }

    public static function export_user_data(approved_contextlist $contextlist) {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof context_user || (int) $context->instanceid !== $userid) {
                continue;
            }
            self::export_links($context, $userid);
            $row = (new identity_repository())->get_by_userid($userid);
            if (!$row) {
                continue;
            }
            writer::with_context($context)->export_data(
                [get_string('pluginname', 'local_coderunner_agent'), 'LTI'],
                (object) [
                    'issuer' => $row->issuer,
                    'sub' => $row->sub,
                    'platform_username' => $row->platform_username,
                    'platform_idnumber' => $row->platform_idnumber,
                    'locale' => $row->locale,
                    'last_context_id' => $row->last_context_id,
                    'last_context_title' => $row->last_context_title,
                    'timemodified' => transform::datetime($row->timemodified),
                ]
            );
        }
    }

    public static function delete_data_for_all_users_in_context(context $context) {
        if ($context instanceof context_user) {
            self::delete_for_user((int) $context->instanceid);
        }
    }

    public static function delete_data_for_user(approved_contextlist $contextlist) {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof context_user && (int) $context->instanceid === $userid) {
                self::delete_for_user($userid);
            }
        }
    }

    public static function delete_data_for_users(approved_userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof context_user) {
            return;
        }
        foreach ($userlist->get_userids() as $userid) {
            if ((int) $userid === (int) $context->instanceid) {
                self::delete_for_user((int) $userid);
            }
        }
    }

    /**
     * @param int $userid
     * @return bool whether this plugin stores anything about the user
     */
    private static function has_data(int $userid): bool {
        global $DB;
        return (new identity_repository())->get_by_userid($userid) !== null
            || $DB->record_exists(course_tool_registration::LINK_TABLE, ['createdby' => $userid]);
    }

    /**
     * Export the course LTI connections a user created.
     *
     * @param context_user $context
     * @param int $userid
     */
    private static function export_links(context_user $context, int $userid): void {
        global $DB;
        $links = $DB->get_records(course_tool_registration::LINK_TABLE, ['createdby' => $userid], 'id');
        if (!$links) {
            return;
        }
        $data = [];
        foreach ($links as $link) {
            $data[] = (object) [
                'registrationid' => $link->registrationid,
                'courseid' => $link->courseid,
                'timecreated' => transform::datetime($link->timecreated),
            ];
        }
        writer::with_context($context)->export_data(
            [get_string('pluginname', 'local_coderunner_agent'), get_string('lti_connections', 'local_coderunner_agent')],
            (object) ['connections' => $data]
        );
    }

    /**
     * Delete a user's LTI identity row and forget them as the creator of connections
     * (the connections themselves belong to the course).
     *
     * @param int $userid
     */
    private static function delete_for_user(int $userid): void {
        global $DB;
        (new identity_repository())->delete_for_user($userid);
        $DB->set_field(course_tool_registration::LINK_TABLE, 'createdby', 0, ['createdby' => $userid]);
    }
}
