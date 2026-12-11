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

    return true;
}
