<?php
defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage(
        'local_coderunner_agent_settings',
        get_string('agentsettings', 'local_coderunner_agent')
    );
    $settings->add(new admin_setting_configtext(
        'local_coderunner_agent/dashboard_timezone',
        get_string('dashboardtimezone', 'local_coderunner_agent'),
        get_string('dashboardtimezone_desc', 'local_coderunner_agent'),
        'Asia/Tokyo',
        PARAM_TEXT
    ));
    $settings->add(new admin_setting_configtext(
        'local_coderunner_agent/feedback_rate_limit',
        get_string('feedbackratelimit', 'local_coderunner_agent'),
        get_string('feedbackratelimit_desc', 'local_coderunner_agent'),
        10,
        PARAM_INT
    ));
    $settings->add(new admin_setting_heading(
        'local_coderunner_agent/lti_heading',
        get_string('ltisettings', 'local_coderunner_agent'),
        get_string('ltisettings_desc', 'local_coderunner_agent')
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_coderunner_agent/lti_sync_idnumber',
        get_string('ltisyncidnumber', 'local_coderunner_agent'),
        get_string('ltisyncidnumber_desc', 'local_coderunner_agent'),
        1
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_coderunner_agent/lti_sync_lang',
        get_string('ltisynclang', 'local_coderunner_agent'),
        get_string('ltisynclang_desc', 'local_coderunner_agent'),
        1
    ));
    $ADMIN->add('localplugins', $settings);

    // Every course-level LTI connection on this site (docs/lti-1.3-integration.md §6.6).
    $ADMIN->add('localplugins', new admin_externalpage(
        'local_coderunner_agent_lti',
        get_string('lti_admin_pagetitle', 'local_coderunner_agent'),
        new moodle_url('/local/coderunner_agent/lti_admin.php'),
        'moodle/site:config'
    ));

    // CodeRunner site profile (site_profile.php, docs/console.md).
    $ADMIN->add('localplugins', new admin_externalpage(
        'local_coderunner_agent_siteprofile',
        get_string('console_profile', 'local_coderunner_agent'),
        new moodle_url('/local/coderunner_agent/site_profile.php'),
        'moodle/site:config'
    ));

    $ADMIN->add('reports', new admin_externalpage(
        'local_coderunner_agent_dashboard',
        get_string('dashboard', 'local_coderunner_agent'),
        new moodle_url('/local/coderunner_agent/index.php'),
        'local/coderunner_agent:viewdashboard'
    ));
}
