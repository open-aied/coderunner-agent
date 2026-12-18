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
 * CodeRunner site profile: see what it changes, apply it, apply it again or undo it (\local_coderunner_agent\site_profile).
 *
 * @package    local_coderunner_agent
 * @copyright  2026 CodeRunner Agent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\output\notification;
use local_coderunner_agent\site_profile;

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

admin_externalpage_setup('local_coderunner_agent_siteprofile');

$component = 'local_coderunner_agent';
$str = fn(string $id, $a = null) => get_string($id, $component, $a);
$pageurl = new moodle_url('/local/coderunner_agent/site_profile.php');

if (optional_param('action', '', PARAM_ALPHA) === 'profile') {
    require_sesskey();
    if (required_param('apply', PARAM_BOOL)) {
        $message = $str('console_profile_applied', site_profile::apply(true));
    } else {
        $message = $str('console_profile_reverted', site_profile::revert());
    }
    redirect($pageurl, $message, null, notification::NOTIFY_SUCCESS);
}

$groups = ['mod' => [], 'block' => [], 'qtype' => [], 'setting' => []];
$pending = 0;
foreach (site_profile::items() as $item) {
    $pending += $item->matches ? 0 : 1;
    switch ($item->type) {
        case 'mod':
            $label = get_string('modulename', 'mod_' . $item->name);
            break;
        case 'block':
            $label = get_string('pluginname', 'block_' . $item->name);
            break;
        case 'qtype':
            $label = get_string('pluginname', 'qtype_' . $item->name);
            break;
        default:
            $label = $str('console_setting_' . str_replace('/', '_', $item->name));
    }
    $groups[$item->type][] = ['label' => $label, 'matches' => $item->matches];
}
$applied = site_profile::is_applied();

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_coderunner_agent/site_profile', [
    'sesskey' => sesskey(),
    'actionurl' => $pageurl->out(false),
    'applied' => $applied,
    'pending' => $applied ? $pending : 0,
    'groups' => [
        ['title' => $str('console_profile_mods'), 'items' => $groups['mod']],
        ['title' => $str('console_profile_blocks'), 'items' => $groups['block']],
        ['title' => $str('console_profile_qtypes'), 'items' => $groups['qtype']],
        ['title' => $str('console_profile_settings'), 'items' => $groups['setting']],
    ],
    'consoleurl' => (new moodle_url('/local/coderunner_agent/console.php'))->out(false),
]);
echo $OUTPUT->footer();
