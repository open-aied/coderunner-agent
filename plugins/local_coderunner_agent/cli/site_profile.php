<?php
/**
 * Apply, undo or show the "CodeRunner site" profile (\local_coderunner_agent\site_profile).
 *
 *   php local/coderunner_agent/cli/site_profile.php --status
 *   php local/coderunner_agent/cli/site_profile.php --apply [--force]
 *   php local/coderunner_agent/cli/site_profile.php --revert
 *
 * @package    local_coderunner_agent
 * @copyright  2026 CodeRunner Agent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_coderunner_agent\site_profile;

[$options, $unrecognised] = cli_get_params(
    ['status' => false, 'apply' => false, 'revert' => false, 'force' => false, 'help' => false],
    ['h' => 'help']
);
if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'admin', implode(', ', $unrecognised)));
}

$usage = "Hide the parts of Moodle a CodeRunner site does not use, or put them back.

Options:
  --status     Show each item and whether it matches the profile (default)
  --apply      Apply the profile. Does nothing if it is already applied, unless --force
  --force      With --apply: apply again items that were changed back by hand
  --revert     Put back the values the profile changed (values changed by hand since are left alone)
  -h, --help   Print this help
";
if ($options['help'] || ($options['apply'] && $options['revert'])) {
    echo $usage;
    exit(0);
}

if ($options['apply']) {
    $wasapplied = site_profile::is_applied();
    $changed = site_profile::apply((bool) $options['force']);
    if ($wasapplied && !$options['force'] && $changed === 0) {
        cli_writeln('[site profile] already applied; nothing changed (use --force to apply again)');
    } else {
        cli_writeln("[site profile] applied: {$changed} value(s) changed");
    }
    exit(0);
}
if ($options['revert']) {
    $result = site_profile::revert();
    cli_writeln("[site profile] reverted: {$result->restored} value(s) restored, {$result->skipped} changed by hand and left alone");
    exit(0);
}

cli_writeln('Profile ' . (site_profile::is_applied() ? 'applied' : 'not applied'));
foreach (site_profile::items() as $item) {
    $value = is_scalar($item->current) ? (string) $item->current : json_encode($item->current);
    cli_writeln(sprintf('  %s %-40s now=%s target=%s', $item->matches ? '*' : ' ', $item->key, $value, $item->target));
}
