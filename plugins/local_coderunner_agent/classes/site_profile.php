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
     * Whether the profile is applied.
     *
     * @return bool
     */
    public static function is_applied(): bool {
        return !empty(get_config(self::COMPONENT, self::APPLIED_KEY));
    }

    /**
     * Every item of the profile with its current state.
     *
     * @return stdClass[] each {key, type, name, current, target, matches}; items whose plugin is not installed are left out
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
     * are applied again; the values from before the first apply stay remembered).
     *
     * @param bool $force
     * @return int number of values changed
     */
    public static function apply(bool $force = false): int {
        if (self::is_applied() && !$force) {
            return 0;
        }
        $backup = self::backup();
        $changed = 0;
        foreach (self::items() as $item) {
            if (!array_key_exists($item->key, $backup)) {
                $backup[$item->key] = $item->current;
            }
            if (!$item->matches) {
                self::set($item, $item->target);
                $changed++;
            }
        }
        set_config(self::BACKUP_KEY, json_encode($backup), self::COMPONENT);
        set_config(self::APPLIED_KEY, time(), self::COMPONENT);
        self::after_change();
        return $changed;
    }

    /**
     * Put back every value the profile changed.
     *
     * @return int number of values changed
     */
    public static function revert(): int {
        $backup = self::backup();
        $changed = 0;
        foreach (self::items() as $item) {
            if (!array_key_exists($item->key, $backup)) {
                continue;
            }
            if ((string) $item->current !== (string) $backup[$item->key]) {
                self::set($item, $backup[$item->key]);
                $changed++;
            }
        }
        unset_config(self::BACKUP_KEY, self::COMPONENT);
        unset_config(self::APPLIED_KEY, self::COMPONENT);
        self::after_change();
        return $changed;
    }

    /**
     * @return array<string, mixed> item key => value before the profile was applied
     */
    private static function backup(): array {
        $json = get_config(self::COMPONENT, self::BACKUP_KEY);
        $backup = $json ? json_decode($json, true) : [];
        return is_array($backup) ? $backup : [];
    }

    private static function item(string $type, string $name, $target): ?stdClass {
        $current = self::current($type, $name);
        if ($current === null) {
            return null;
        }
        return (object) [
            'key' => $type . ':' . $name,
            'type' => $type,
            'name' => $name,
            'current' => $current,
            'target' => $target,
            'matches' => (string) $current === (string) $target,
        ];
    }

    /**
     * @return mixed|null current value; null when the plugin is not installed
     */
    private static function current(string $type, string $name) {
        global $DB, $CFG;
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
            case 'setting':
                [$plugin, $setting] = self::split_setting($name);
                if ($plugin === '') {
                    return isset($CFG->$setting) ? $CFG->$setting : '';
                }
                $value = get_config($plugin, $setting);
                return $value === false ? '' : $value;
        }
        return null;
    }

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
                $old = self::current('setting', $item->name);
                set_config($setting, $value, $plugin === '' ? null : $plugin);
                add_to_config_log($setting, $old, $value, $plugin === '' ? null : $plugin);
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
