<?php
namespace local_coderunner_agent\task;

defined('MOODLE_INTERNAL') || die();

use local_coderunner_agent\lti\course_tool_registration;

/**
 * Delete course LTI connections started on lti.php but not completed within 30 days.
 */
class delete_stale_lti_drafts extends \core\task\scheduled_task {

    public function get_name(): string {
        return get_string('task_deletestaleltidrafts', 'local_coderunner_agent');
    }

    public function execute(): void {
        if (!enrol_is_enabled('lti')) {
            return;
        }
        $deleted = (new course_tool_registration())->delete_stale_drafts();
        mtrace("Deleted {$deleted} LTI draft registration(s) older than 30 days.");
    }
}
