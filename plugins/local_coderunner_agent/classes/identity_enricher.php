<?php
namespace local_coderunner_agent;

defined('MOODLE_INTERNAL') || die();

use local_coderunner_agent\lti\identity_repository;

/**
 * Add names and student numbers to Agent API responses for the dashboard and exports.
 *
 * The Agent API only stores this site's numeric user id. Personal data is added here, in
 * Moodle, so the Agent's SQLite stays pseudonymous (docs/lti-1.3-integration.md §6.3):
 *  - display_name: fullname() as Moodle shows it to the viewer.
 *  - idnumber, platform_username: only with moodle/site:viewuseridentity in the context.
 *    idnumber is user.idnumber, or the student number from the last LTI launch.
 */
class identity_enricher {

    private const CSV_RAW_USER_COLUMN = 'user_id';
    private const CSV_EXTRA_HEADERS = ['display_name' => 'Name', 'idnumber' => 'ID number',
        'platform_username' => 'Platform username'];

    private bool $showidentity;
    private bool $viewfullnames;

    public function __construct(\context $context) {
        $this->showidentity = has_capability('moodle/site:viewuseridentity', $context);
        $this->viewfullnames = has_capability('moodle/site:viewfullnames', $context);
    }

    /** Fields this viewer gets, in output order. */
    public function fields(): array {
        return $this->showidentity ? ['display_name', 'idnumber', 'platform_username'] : ['display_name'];
    }

    /**
     * @param array $userids Agent user ids (strings); non-numeric ones are ignored
     * @return array<string, array<string, string>> keyed by the same id strings
     */
    public function lookup(array $userids): array {
        global $DB;
        $ids = [];
        foreach ($userids as $id) {
            if (is_scalar($id) && preg_match('/^[1-9][0-9]*$/', (string) $id)) {
                $ids[(int) $id] = true;
            }
        }
        if (!$ids) {
            return [];
        }
        $fields = array_merge(['id', 'idnumber', 'deleted'], \core_user\fields::get_name_fields());
        $users = $DB->get_records_list('user', 'id', array_keys($ids), '', implode(',', $fields));
        $identities = (new identity_repository())->get_by_userids(array_keys($ids));

        $result = [];
        foreach ($users as $user) {
            $identity = $identities[(int) $user->id] ?? null;
            $info = ['display_name' => $user->deleted ? '' : fullname($user, $this->viewfullnames)];
            if ($this->showidentity) {
                $info['idnumber'] = (string) ($user->idnumber !== '' ? $user->idnumber : ($identity->platform_idnumber ?? ''));
                $info['platform_username'] = (string) ($identity->platform_username ?? '');
            }
            $result[(string) $user->id] = $info;
        }
        return $result;
    }

    /** GET /api/v1/analytics/students → add fields to each student. */
    public function enrich_student_list(string $body): string {
        $data = json_decode($body, true);
        if (!is_array($data) || !isset($data['students']) || !is_array($data['students'])) {
            return $body;
        }
        $info = $this->lookup(array_column($data['students'], 'user_id'));
        foreach ($data['students'] as &$student) {
            $student += $this->blank_fields();
            $student = array_merge($student, $info[(string) ($student['user_id'] ?? '')] ?? []);
        }
        unset($student);
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** GET /api/v1/analytics/student/{id} → add fields at the top level. */
    public function enrich_student_detail(string $body): string {
        $data = json_decode($body, true);
        if (!is_array($data) || !array_key_exists('user_id', $data)) {
            return $body;
        }
        $info = $this->lookup([$data['user_id']]);
        $data = array_merge($data + $this->blank_fields(), $info[(string) $data['user_id']] ?? []);
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Exports: raw rows, and the summary grouped by student, get the identity columns.
     *
     * @param string $endpoint /api/v1/export/raw or /api/v1/export/summary
     * @param array $params query parameters sent to the Agent API (format, group_by)
     */
    public function enrich_export(string $endpoint, array $params, string $body): string {
        $israw = $endpoint === '/api/v1/export/raw';
        if (!$israw && ($params['group_by'] ?? 'student') !== 'student') {
            return $body;
        }
        $userkey = $israw ? 'user_id' : 'group_key';
        if (($params['format'] ?? 'csv') === 'json') {
            return $this->enrich_json_rows($body, $userkey);
        }
        return $this->enrich_csv($body, $israw);
    }

    private function enrich_json_rows(string $body, string $userkey): string {
        $rows = json_decode($body, true);
        if (!is_array($rows)) {
            return $body;
        }
        $info = $this->lookup(array_column($rows, $userkey));
        foreach ($rows as &$row) {
            if (!is_array($row)) {
                continue;
            }
            $extra = array_merge($this->blank_fields(), $info[(string) ($row[$userkey] ?? '')] ?? []);
            $row = self::insert_after($row, $userkey, $extra);
        }
        unset($row);
        return json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function enrich_csv(string $body, bool $israw): string {
        $rows = self::parse_csv($body);
        if (!$rows) {
            return $body;
        }
        $header = $rows[0];
        $col = $israw ? array_search(self::CSV_RAW_USER_COLUMN, $header, true) : 0;
        if ($col === false) {
            return $body;
        }
        $fields = $this->fields();
        $info = $this->lookup(array_column(array_slice($rows, 1), $col));
        $headers = array_map(fn($f) => $israw ? $f : self::CSV_EXTRA_HEADERS[$f], $fields);

        $out = [array_merge(array_slice($header, 0, $col + 1), $headers, array_slice($header, $col + 1))];
        foreach (array_slice($rows, 1) as $row) {
            $userinfo = $info[(string) ($row[$col] ?? '')] ?? [];
            $cells = array_map(fn($f) => $userinfo[$f] ?? '', $fields);
            $out[] = array_merge(array_slice($row, 0, $col + 1), $cells, array_slice($row, $col + 1));
        }
        return self::write_csv($out);
    }

    private function blank_fields(): array {
        return array_fill_keys($this->fields(), '');
    }

    private static function insert_after(array $row, string $key, array $extra): array {
        $out = [];
        foreach ($row as $k => $v) {
            $out[$k] = $v;
            if ($k === $key) {
                $out += $extra;
            }
        }
        return $out + $extra;
    }

    /** RFC 4180 parsing (no backslash escapes: student code contains backslashes). */
    public static function parse_csv(string $body): array {
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $body);
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $body);
        rewind($fh);
        $rows = [];
        while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($row !== [null]) {
                $rows[] = $row;
            }
        }
        fclose($fh);
        return $rows;
    }

    /** CSV with a UTF-8 BOM, as the Agent API sends it (Excel needs the BOM). */
    public static function write_csv(array $rows): string {
        $fh = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($fh, $row, ',', '"', '', "\r\n");
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);
        return "\xEF\xBB\xBF" . $csv;
    }
}
