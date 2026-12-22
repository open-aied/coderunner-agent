<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_local_coderunner_agent_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026031500) {
        $table = new xmldb_table('local_cra_course_settings');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('auto_phase_detection', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('courseid_unique', XMLDB_INDEX_UNIQUE, ['courseid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026031500, 'local', 'coderunner_agent');
    }

    if ($oldversion < 2026042800) {
        $table = new xmldb_table('local_cra_course_settings');
        if ($dbman->table_exists($table)) {
            $dbman->drop_table($table);
        }

        upgrade_plugin_savepoint(true, 2026042800, 'local', 'coderunner_agent');
    }

    if ($oldversion < 2026121000) {
        // LTI identity table (docs/lti-1.3-integration.md §6.2).
        $table = new xmldb_table('local_cra_lti_identity');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('issuer', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('sub', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('platform_username', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('platform_idnumber', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('locale', XMLDB_TYPE_CHAR, '30', null, null, null, null);
        $table->add_field('last_context_id', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('last_context_title', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN_UNIQUE, ['userid'], 'user', ['id']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026121000, 'local', 'coderunner_agent');
    }

    if ($oldversion < 2026121600) {
        // Course-level LTI registrations made through lti.php (docs/lti-1.3-integration.md §6.6).
        $table = new xmldb_table('local_cra_lti_link');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('registrationid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('createdby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('lastcheck', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('lastcheckok', XMLDB_TYPE_INTEGER, '1', null, null, null, null);
        $table->add_field('lastcheckmessage', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('registrationid', XMLDB_KEY_FOREIGN_UNIQUE, ['registrationid'], 'enrol_lti_app_registration', ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026121600, 'local', 'coderunner_agent');
    }

    if ($oldversion < 2026122201) {
        // "Use the university Moodle's language" now works (session language) and is on by default.
        // Before, enrol_lti undid it within the same launch, so turning it on changes nothing users relied on.
        set_config('lti_sync_lang', 1, 'local_coderunner_agent');
        upgrade_plugin_savepoint(true, 2026122201, 'local', 'coderunner_agent');
    }

    return true;
}
