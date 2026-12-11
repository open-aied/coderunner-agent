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
use local_coderunner_agent\lti\identity_repository;

/**
 * Privacy API: the LTI identity table (stored here) and the Agent API (external location).
 *
 * Interactions stored by the Agent API are keyed by this site's user id only; requests to
 * export or delete them have to be handled on the Agent API side.
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\plugin\provider,
        \core_privacy\local\request\core_userlist_provider {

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

        $collection->add_external_location_link('agentapi', [
            'userid' => 'privacy:metadata:agentapi:userid',
            'courseid' => 'privacy:metadata:agentapi:courseid',
            'studentcode' => 'privacy:metadata:agentapi:studentcode',
            'testresults' => 'privacy:metadata:agentapi:testresults',
            'rating' => 'privacy:metadata:agentapi:rating',
        ], 'privacy:metadata:agentapi');

        return $collection;
    }

    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        if ((new identity_repository())->get_by_userid($userid)) {
            $contextlist->add_user_context($userid);
        }
        return $contextlist;
    }

    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if ($context instanceof context_user && (new identity_repository())->get_by_userid($context->instanceid)) {
            $userlist->add_user($context->instanceid);
        }
    }

    public static function export_user_data(approved_contextlist $contextlist) {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof context_user || (int) $context->instanceid !== $userid) {
                continue;
            }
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
            (new identity_repository())->delete_for_user((int) $context->instanceid);
        }
    }

    public static function delete_data_for_user(approved_contextlist $contextlist) {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof context_user && (int) $context->instanceid === $userid) {
                (new identity_repository())->delete_for_user($userid);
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
                (new identity_repository())->delete_for_user((int) $userid);
            }
        }
    }
}
