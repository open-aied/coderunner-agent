<?php
/**
 * Status of Jobe, the Agent API and LTI for the teaching console (console.php), as JSON.
 * Fetched after the page has loaded so a slow service does not hold the page up.
 *
 * @package    local_coderunner_agent
 * @copyright  2026 CodeRunner Agent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use local_coderunner_agent\console\repository;
use local_coderunner_agent\console\service_status;

require_login(null, false);
if (!repository::user_can_use_console(true)) {
    local_coderunner_agent_json_response(403, ['detail' => get_string('nopermissions', 'error', get_string('console', 'local_coderunner_agent'))]);
}
\core\session\manager::write_close();

local_coderunner_agent_json_response(200, ['services' => service_status::all()]);
