<?php
/**
 * Install the Moodle language packs this site offers besides English (moodle/entrypoint.sh, MOODLE_LANGS).
 *
 *   php local/coderunner_agent/cli/install_langpacks.php ja zh_cn
 *
 * Packs already installed are left alone (update them on Site administration > Language > Language packs).
 * This plugin's own strings ship in its lang/ folders; the packs translate the rest of Moodle.
 *
 * @package    local_coderunner_agent
 * @copyright  2026 CodeRunner Agent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $langs] = cli_get_params(['help' => false], ['h' => 'help']);
if ($options['help'] || !$langs) {
    echo "Install Moodle language packs that are not installed yet.

Usage: php local/coderunner_agent/cli/install_langpacks.php <lang> [<lang> ...]   e.g. ja zh_cn
";
    exit(0);
}

$installed = get_string_manager()->get_list_of_translations(true);
$missing = [];
foreach ($langs as $lang) {
    // PARAM_LANG accepts installed languages only, so check the shape of the code instead.
    $lang = clean_param($lang, PARAM_SAFEDIR);
    if ($lang === '' || $lang === 'en') {
        continue;
    }
    if (isset($installed[$lang])) {
        cli_writeln("[langpacks] {$lang}: already installed");
    } else {
        $missing[] = $lang;
    }
}
if (!$missing) {
    exit(0);
}

core_php_time_limit::raise();
$controller = new \tool_langimport\controller();
try {
    $controller->install_languagepacks($missing);
} catch (moodle_exception $e) {
    cli_problem('[langpacks] ' . $e->getMessage());
    exit(1);
}
foreach ($controller->info as $info) {
    cli_writeln('[langpacks] ' . $info);
}
foreach ($controller->errors as $error) {
    cli_problem('[langpacks] ' . $error);
}
get_string_manager()->reset_caches();
exit($controller->errors ? 1 : 0);
