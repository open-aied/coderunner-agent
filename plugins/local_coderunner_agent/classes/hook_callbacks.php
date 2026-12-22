<?php
namespace local_coderunner_agent;

defined('MOODLE_INTERNAL') || die();

use core\hook\navigation\primary_extend;
use core_user\hook\extend_default_homepage;
use local_coderunner_agent\console\repository;
use moodle_url;
use navigation_node;

/**
 * Hook callbacks (db/hooks.php).
 */
class hook_callbacks {

    /** Key of the top navigation tab of console.php. */
    public const CONSOLE_NAV_KEY = 'local_coderunner_agent_console';

    /**
     * Add the teaching console to the top navigation of teachers and admins.
     *
     * @param primary_extend $hook
     */
    public static function primary_extend(primary_extend $hook): void {
        if (during_initial_install() || !repository::user_can_use_console()) {
            return;
        }
        $hook->get_primaryview()->add(
            get_string('console', 'local_coderunner_agent'),
            new moodle_url('/local/coderunner_agent/console.php'),
            navigation_node::TYPE_CUSTOM,
            null,
            self::CONSOLE_NAV_KEY,
            new \pix_icon('i/settings', '')
        );
    }

    /**
     * Offer the teaching console as the start page. Students who open it are sent on to My courses.
     *
     * @param extend_default_homepage $hook
     */
    public static function extend_default_homepage(extend_default_homepage $hook): void {
        // On a user's own preferences page, offer it only to those who can use it.
        if ($hook->userpreference && !repository::user_can_use_console()) {
            return;
        }
        $hook->add_option(new moodle_url(site_profile::HOMEPAGE), new \lang_string('console', 'local_coderunner_agent'));
    }
}
