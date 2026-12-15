<?php
// Demo helper for the TOOL side (CodeRunner Agent Moodle). DEVELOPMENT ONLY.
// Called by scripts/lti-demo.sh.
//
//   --action=show   print what the tool learned from the platform over LTI
//   --action=reset  undo the demo: delete LTI-created accounts, unbind linked local accounts,
//                   drop resource links / contexts from earlier launches. Keeps the platform
//                   registration and the published resources.

define('CLI_SCRIPT', true);
require('/var/www/html/moodle/config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/user/lib.php');

[$options] = cli_get_params(['action' => 'show', 'issuer' => 'http://localhost:8080']);

global $DB;
$issuer = $options['issuer'];

/** Print a section heading. */
function demo_heading(string $title): void {
    cli_writeln('');
    cli_writeln("── {$title} " . str_repeat('─', max(0, 60 - mb_strwidth($title))));
}

/** Print rows as an aligned table. */
function demo_table(array $rows, array $columns): void {
    if (!$rows) {
        cli_writeln('  （无）');
        return;
    }
    $widths = [];
    foreach ($columns as $key => $label) {
        $widths[$key] = mb_strwidth($label);
        foreach ($rows as $row) {
            $widths[$key] = max($widths[$key], mb_strwidth((string) ($row[$key] ?? '')));
        }
    }
    $line = function (array $cells) use ($columns, $widths): string {
        $parts = [];
        foreach (array_keys($columns) as $key) {
            $parts[] = $cells[$key] . str_repeat(' ', $widths[$key] - mb_strwidth($cells[$key]));
        }
        return rtrim('  ' . implode('  ', $parts));
    };
    cli_writeln($line($columns));
    foreach ($rows as $row) {
        $cells = [];
        foreach (array_keys($columns) as $key) {
            $cells[$key] = (string) ($row[$key] ?? '');
        }
        cli_writeln($line($cells));
    }
}

/** Deployment ids (enrol_lti_deployment.id) that belong to registrations for this issuer. */
function demo_deployment_ids(string $issuer): array {
    global $DB;
    return $DB->get_fieldset_sql(
        "SELECT d.id FROM {enrol_lti_deployment} d
           JOIN {enrol_lti_app_registration} r ON r.id = d.platformid
          WHERE r.platformid = ?",
        [$issuer]
    );
}

$contextlevels = [CONTEXT_SYSTEM => '站点', CONTEXT_COURSE => '课程', CONTEXT_MODULE => '活动'];

if ($options['action'] === 'show') {
    demo_heading('1. 平台注册（课程级工具，lti-course-tool.sh complete 写入）');
    $regs = [];
    foreach ($DB->get_records('enrol_lti_app_registration', ['platformid' => $issuer]) as $r) {
        $regs[] = [
            'name' => $r->name,
            'iss' => $r->platformid,
            'clientid' => $r->clientid,
            'jwks' => $r->jwksurl,
            'deployments' => implode(',', $DB->get_fieldset_select('enrol_lti_deployment', 'deploymentid', 'platformid = ?', [$r->id])),
        ];
    }
    demo_table($regs, ['name' => '名称', 'iss' => 'iss', 'clientid' => 'client_id', 'deployments' => 'deployment_id',
        'jwks' => 'Platform JWKS']);

    demo_heading('2. 发布资源（custom 参数 id 指向这里）');
    $tools = [];
    foreach ($DB->get_records_sql(
        "SELECT t.id, t.uuid, t.contextid, e.name, e.courseid, t.provisioningmodelearner, t.provisioningmodeinstructor
           FROM {enrol_lti_tools} t JOIN {enrol} e ON e.id = t.enrolid
          WHERE t.ltiversion = 'LTI-1p3' ORDER BY t.id") as $t) {
        $ctx = context::instance_by_id($t->contextid);
        $tools[] = ['name' => $t->name, 'level' => $contextlevels[$ctx->contextlevel] ?? $ctx->contextlevel,
            'course' => $t->courseid, 'uuid' => $t->uuid];
    }
    demo_table($tools, ['name' => '资源', 'level' => '级别', 'course' => '课程 id', 'uuid' => 'uuid（custom id）']);

    demo_heading('3. LTI 账号绑定：官方用户 (iss, sub) → 自建账号');
    $users = $DB->get_records_sql(
        "SELECT u.id, u.username, u.auth, u.firstname, u.lastname, u.email, u.idnumber, u.lang, l.sub
           FROM {auth_lti_linked_login} l JOIN {user} u ON u.id = l.userid
          WHERE l.issuer = ? AND u.deleted = 0 ORDER BY u.id",
        [$issuer]
    );
    $rows = [];
    foreach ($users as $u) {
        $rows[] = [
            'sub' => $u->sub, 'id' => $u->id, 'auth' => $u->auth, 'username' => $u->username,
            'name' => fullname($u), 'email' => $u->email, 'idnumber' => $u->idnumber === '' ? '（空）' : $u->idnumber,
            'lang' => $u->lang,
        ];
    }
    demo_table($rows, ['sub' => '官方 sub', 'id' => '自建 id', 'auth' => 'auth', 'username' => '用户名',
        'name' => '姓名', 'email' => '邮箱', 'idnumber' => '学号', 'lang' => '语言']);

    demo_heading('4. 选课与角色');
    $rows = [];
    foreach ($users as $u) {
        foreach ($DB->get_records_sql(
            "SELECT ra.id, r.shortname, c.contextlevel, c.instanceid
               FROM {role_assignments} ra JOIN {role} r ON r.id = ra.roleid JOIN {context} c ON c.id = ra.contextid
              WHERE ra.userid = ?", [$u->id]) as $ra) {
            $enrols = $DB->get_fieldset_sql(
                "SELECT DISTINCT e.enrol FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid WHERE ue.userid = ?",
                [$u->id]
            );
            $rows[] = ['id' => $u->id, 'name' => fullname($u), 'enrol' => implode(',', $enrols), 'role' => $ra->shortname,
                'ctx' => ($contextlevels[$ra->contextlevel] ?? $ra->contextlevel) . " #{$ra->instanceid}"];
        }
    }
    demo_table($rows, ['id' => '自建 id', 'name' => '姓名', 'enrol' => '选课方式', 'role' => '角色', 'ctx' => '角色所在上下文']);

    demo_heading('5. 来自启动消息的课程与服务地址');
    $deploymentids = demo_deployment_ids($issuer);
    $rows = [];
    if ($deploymentids) {
        [$insql, $params] = $DB->get_in_or_equal($deploymentids);
        foreach ($DB->get_records_sql(
            "SELECT rl.id, rl.resourcelinkid, rl.lineitemsservice, rl.lineitemservice, rl.contextmembershipsurl,
                    c.contextid AS platformcontext, c.type
               FROM {enrol_lti_resource_link} rl
          LEFT JOIN {enrol_lti_context} c ON c.id = rl.lticontextid
              WHERE rl.ltideploymentid $insql ORDER BY rl.id", $params) as $rl) {
            $rows[] = [
                'rl' => $rl->resourcelinkid,
                'ctx' => $rl->platformcontext . ' ' . $rl->type,
                'ags' => $rl->lineitemservice ?: ($rl->lineitemsservice ? '(仅 lineitems)' : '（无）'),
                'nrps' => $rl->contextmembershipsurl ?: '（无）',
            ];
        }
    }
    demo_table($rows, ['rl' => '官方活动 resource_link', 'ctx' => '官方课程 context', 'ags' => '成绩服务（AGS lineitem）',
        'nrps' => '名单服务（NRPS）']);
    exit(0);
}

if ($options['action'] === 'reset') {
    $deleted = 0;
    $unbound = 0;
    foreach ($DB->get_records_sql(
        "SELECT l.id AS linkid, u.* FROM {auth_lti_linked_login} l JOIN {user} u ON u.id = l.userid WHERE l.issuer = ?",
        [$issuer]) as $u) {
        \core\session\manager::kill_user_sessions($u->id);
        if ($u->auth === 'lti') {
            unset($u->linkid);
            delete_user($u);          // also removes the binding (auth_lti_pre_user_delete) and LTI enrolments
            $deleted++;
        } else {
            $DB->delete_records('auth_lti_linked_login', ['id' => $u->linkid]);
            $unbound++;
        }
    }
    $deploymentids = demo_deployment_ids($issuer);
    if ($deploymentids) {
        [$insql, $params] = $DB->get_in_or_equal($deploymentids);
        $rlids = $DB->get_fieldset_select('enrol_lti_resource_link', 'id', "ltideploymentid $insql", $params);
        if ($rlids) {
            [$rlsql, $rlparams] = $DB->get_in_or_equal($rlids);
            $DB->delete_records_select('enrol_lti_user_resource_link', "resourcelinkid $rlsql", $rlparams);
        }
        $DB->delete_records_select('enrol_lti_resource_link', "ltideploymentid $insql", $params);
        $DB->delete_records_select('enrol_lti_context', "ltideploymentid $insql", $params);
    }
    cli_writeln("tool: deleted {$deleted} LTI-created account(s), unbound {$unbound} local account(s), cleared resource links");
    exit(0);
}

cli_error("unknown --action={$options['action']}");
