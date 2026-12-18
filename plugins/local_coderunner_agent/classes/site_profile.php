<?php
namespace local_coderunner_agent;

defined('MOODLE_INTERNAL') || die();

use core_plugin_manager;
use stdClass;

/**
 * "CodeRunner site" profile: hides the parts of Moodle a CodeRunner judging site does not use
 * (most activity types, social blocks, rarely used question types, blogs, badges, ...) and makes
 * the teaching console the home page. Nothing is uninstalled or deleted.
 *
 * apply() remembers every value it changes and revert() puts them back, so an administrator can
 * try the profile and undo it from the teaching console, the CLI (cli/site_profile.php) or the
 * container (CRA_SITE_PROFILE=coderunner applies it once).
 */
class site_profile {

    private const COMPONENT = 'local_coderunner_agent';
    private const BACKUP_KEY = 'siteprofile_backup';
    private const APPLIED_KEY = 'siteprofile_applied';

    /** Home page set by the profile. */
    public const HOMEPAGE = '/local/coderunner_agent/console.php';

    /** Activity types hidden from the activity chooser (quiz, assign, page, url, file, folder, label, forum and the
     * LTI external tool stay). Existing activities of these types are hidden too and come back on revert. */
    public const MODULES = ['book', 'choice', 'data', 'feedback', 'glossary', 'h5pactivity', 'imscp', 'lesson', 'scorm',
        'wiki', 'workshop'];

    /** Blocks hidden site-wide. */
    public const BLOCKS = ['accessreview', 'badges', 'blog_menu', 'blog_recent', 'blog_tags', 'comments', 'globalsearch',
        'glossary_random', 'lp', 'mentees', 'mnet_hosts', 'online_users', 'private_files', 'recent_activity',
        'search_forums', 'social_activities', 'tag_flickr', 'tags'];

    /** Question types that can no longer be created (existing questions of these types still work). CodeRunner,
     * multiple choice, true/false, short answer, numerical, essay and description stay. */
    public const QTYPES = ['calculated', 'calculatedmulti', 'calculatedsimple', 'ddimageortext', 'ddmarker', 'ddwtos',
        'gapselect', 'match', 'multianswer', 'ordering', 'randomsamatch'];

    /** Site settings: [plugin ('' = core), name, value]. */
    private const SETTINGS = [
        ['', 'enableblogs', 0],
        ['', 'enablebadges', 0],
        ['', 'enablenotes', 0],
        ['', 'enableanalytics', 0],
        ['', 'enablecourserequests', 0],
        ['', 'enablecustomreports', 0],
        ['', 'enabledashboard', 0],
        ['core_competency', 'enabled', 0],
        ['', 'defaulthomepage', self::HOMEPAGE],
    ];

    /**
     * Whether the profile is applied (fully, or partly by an apply that failed halfway).
     *
     * @return bool
     */
    public static function is_applied(): bool {
        // A backup without the flag is left by an apply that failed halfway; it can still be undone.
        return !empty(get_config(self::COMPONENT, self::APPLIED_KEY)) || !empty(get_config(self::COMPONENT, self::BACKUP_KEY));
    }

    /**
     * Every item of the profile with its current state.
     *
     * @return stdClass[] each {key, type, name, current, isset, target, matches}; items whose plugin is not installed
     *                    are left out
     */
    public static function items(): array {
        $items = [];
        foreach (self::MODULES as $name) {
            $items[] = self::item('mod', $name, 0);
        }
        foreach (self::BLOCKS as $name) {
            $items[] = self::item('block', $name, 0);
        }
        foreach (self::QTYPES as $name) {
            $items[] = self::item('qtype', $name, 0);
        }
        foreach (self::SETTINGS as [$plugin, $name, $value]) {
            $items[] = self::item('setting', ($plugin === '' ? '' : $plugin . '/') . $name, $value);
        }
        return array_values(array_filter($items));
    }

    /**
     * Apply the profile. Does nothing when it is already applied, unless $force (then items changed back by hand
     * are applied again).
     *
     * The values about to change are saved before anything is changed, so a failure halfway leaves a backup that
     * revert() can use. Only values the profile actually changes are remembered: an item changed back by hand and
     * applied again remembers its value from just before this apply (the administrator's latest choice), and so do
     * the activities of such a module type.
     *
     * @param bool $force
     * @return int number of values changed
     */
    public static function apply(bool $force = false): int {
        global $DB;
        if (get_config(self::COMPONENT, self::APPLIED_KEY) && !$force) {
            return 0;
        }
        $backup = self::backup();
        $tochange = array_filter(self::items(), fn(stdClass $item) => !$item->matches);
        foreach ($tochange as $item) {
            $backup['items'][$item->key] = $item->isset ? $item->current : null;
            if ($item->type === 'mod') {
                // Hiding a module type overwrites course_modules.visibleold, which Moodle does not put back when the
                // type is shown again (core_plugin_manager mod::enable_plugin()). Keep both flags of each activity.
                $moduleid = $DB->get_field('modules', 'id', ['name' => $item->name], MUST_EXIST);
                foreach ($DB->get_records('course_modules', ['module' => $moduleid], '', 'id, course, visible, visibleold') as $cm) {
                    $backup['cms'][$cm->id] = [(int) $cm->course, (int) $cm->visible, (int) $cm->visibleold];
                }
            }
        }
        self::save_backup($backup);
        foreach ($tochange as $item) {
            self::set($item, $item->target);
        }
        set_config(self::APPLIED_KEY, time(), self::COMPONENT);
        self::after_change();
        return count($tochange);
    }

    /**
     * Put back the values the profile changed. A value that was changed by hand since (it no longer equals what the
     * profile set) is left alone.
     *
     * @return stdClass {restored: int, skipped: int}
     */
    public static function revert(): stdClass {
        global $DB;
        $backup = self::backup();
        $result = (object) ['restored' => 0, 'skipped' => 0];
        $restoredmodules = [];
        foreach (self::items() as $item) {
            if (!array_key_exists($item->key, $backup['items'])) {
                continue;
            }
            if (!$item->matches) {
                // Changed by hand since, unless it still has its old value (an apply that failed before reaching it).
                $saved = $backup['items'][$item->key];
                $current = $item->isset ? (string) $item->current : null;
                if ($current !== ($saved === null ? null : (string) $saved)) {
                    $result->skipped++;
                }
                continue;
            }
            self::set($item, $backup['items'][$item->key]);
            $result->restored++;
            if ($item->type === 'mod') {
                $restoredmodules[] = (int) $DB->get_field('modules', 'id', ['name' => $item->name]);
            }
        }
        if ($restoredmodules && $backup['cms']) {
            $courses = [];
            $existing = $DB->get_records_list('course_modules', 'module', $restoredmodules, '', 'id');
            foreach ($existing as $cmid => $unused) {
                if (isset($backup['cms'][$cmid])) {
                    [$courseid, $visible, $visibleold] = $backup['cms'][$cmid];
                    $DB->update_record('course_modules', (object) ['id' => $cmid, 'visible' => $visible,
                        'visibleold' => $visibleold]);
                    $courses[$courseid] = $courseid;
                }
            }
            foreach ($courses as $courseid) {
                rebuild_course_cache($courseid, true);
            }
        }
        unset_config(self::BACKUP_KEY, self::COMPONENT);
        unset_config(self::APPLIED_KEY, self::COMPONENT);
        self::after_change();
        return $result;
    }

    /**
     * @return array{items: array<string, mixed>, cms: array<int, int[]>} values before the profile was applied
     *         (null = setting was not set), and [course, visible, visibleold] of each activity of a hidden type
     */
    private static function backup(): array {
        $json = get_config(self::COMPONENT, self::BACKUP_KEY);
        $backup = $json ? json_decode($json, true) : [];
        $backup = is_array($backup) ? $backup : [];
        return ['items' => $backup['items'] ?? [], 'cms' => $backup['cms'] ?? []];
    }

    private static function save_backup(array $backup): void {
        set_config(self::BACKUP_KEY, json_encode($backup), self::COMPONENT);
    }

    private static function item(string $type, string $name, $target): ?stdClass {
        if ($type === 'setting') {
            $value = self::setting_value($name);
            $isset = $value !== null;
            $current = $value ?? '';
        } else {
            $current = self::plugin_enabled($type, $name);
            if ($current === null) {
                return null;
            }
            $isset = true;
        }
        return (object) [
            'key' => $type . ':' . $name,
            'type' => $type,
            'name' => $name,
            'current' => $current,
            'isset' => $isset,
            'target' => $target,
            'matches' => (string) $current === (string) $target,
        ];
    }

    /**
     * @return int|null 1 enabled, 0 disabled, null when the plugin is not installed
     */
    private static function plugin_enabled(string $type, string $name): ?int {
        global $DB;
        switch ($type) {
            case 'mod':
                $visible = $DB->get_field('modules', 'visible', ['name' => $name]);
                return $visible === false ? null : (int) $visible;
            case 'block':
                $visible = $DB->get_field('block', 'visible', ['name' => $name]);
                return $visible === false ? null : (int) $visible;
            case 'qtype':
                if (!array_key_exists($name, core_plugin_manager::instance()->get_installed_plugins('qtype'))) {
                    return null;
                }
                return get_config('question', $name . '_disabled') ? 0 : 1;
        }
        return null;
    }

    /**
     * @return string|null value of a setting ("plugin/name" or a core name); null when it is not set
     */
    private static function setting_value(string $name): ?string {
        global $CFG;
        [$plugin, $setting] = self::split_setting($name);
        if ($plugin === '') {
            return isset($CFG->$setting) ? (string) $CFG->$setting : null;
        }
        $value = get_config($plugin, $setting);
        return $value === false ? null : (string) $value;
    }

    /**
     * @param stdClass $item
     * @param mixed $value null unsets a setting
     */
    private static function set(stdClass $item, $value): void {
        switch ($item->type) {
            case 'mod':
            case 'block':
            case 'qtype':
                $class = core_plugin_manager::resolve_plugininfo_class($item->type);
                $class::enable_plugin($item->name, (int) $value);
                return;
            case 'setting':
                [$plugin, $setting] = self::split_setting($item->name);
                $plugin = $plugin === '' ? null : $plugin;
                $old = self::setting_value($item->name);
                if ($value === null) {
                    unset_config($setting, $plugin);
                } else {
                    set_config($setting, $value, $plugin);
                }
                add_to_config_log($setting, $old, $value, $plugin);
                return;
        }
    }

    /**
     * @return array{0: string, 1: string} [plugin ('' = core), setting]
     */
    private static function split_setting(string $name): array {
        $pos = strrpos($name, '/');
        return $pos === false ? ['', $name] : [substr($name, 0, $pos), substr($name, $pos + 1)];
    }

    private static function after_change(): void {
        core_plugin_manager::reset_caches();
        // Navigation, the block list and the activity chooser are cached per user and course.
        purge_caches(['muc' => true]);
    }
}
