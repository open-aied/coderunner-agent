<?php
namespace local_coderunner_agent\lti;

defined('MOODLE_INTERNAL') || die();

/**
 * Read and write local_cra_lti_identity: what the official Moodle told us about an LTI user
 * that auth_lti does not keep (student number, platform username, locale, last course).
 *
 * docs/lti-1.3-integration.md §6.2.
 */
class identity_repository {

    public const TABLE = 'local_cra_lti_identity';

    /** Claim fields that are kept as they are when a launch does not send them. */
    private const OPTIONAL_FIELDS = ['platform_username', 'platform_idnumber', 'locale', 'last_context_id', 'last_context_title'];

    /**
     * Create or update the row for a user.
     *
     * @param int $userid Moodle user id on this site
     * @param array $claims output of {@see identity_observer::extract_claims()}
     * @param int|null $now timestamp, for tests
     * @return \stdClass the stored row
     */
    public function save(int $userid, array $claims, ?int $now = null): \stdClass {
        global $DB;
        $now = $now ?? time();
        $existing = $DB->get_record(self::TABLE, ['userid' => $userid]);

        $row = $existing ?: (object) ['userid' => $userid, 'timecreated' => $now];
        $row->issuer = $claims['issuer'];
        $row->sub = $claims['sub'];
        foreach (self::OPTIONAL_FIELDS as $field) {
            $value = $claims[$field] ?? null;
            if ($value !== null && $value !== '') {
                $row->$field = $value;  // A missing claim keeps the previous value.
            } else if (!$existing) {
                $row->$field = null;
            }
        }
        $row->timemodified = $now;

        if ($existing) {
            $DB->update_record(self::TABLE, $row);
        } else {
            $row->id = $DB->insert_record(self::TABLE, $row);
        }
        return $row;
    }

    public function get_by_userid(int $userid): ?\stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['userid' => $userid]) ?: null;
    }

    /**
     * @param int[] $userids
     * @return \stdClass[] rows keyed by userid
     */
    public function get_by_userids(array $userids): array {
        global $DB;
        $userids = array_values(array_unique(array_filter(array_map('intval', $userids))));
        if (!$userids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($userids);
        $rows = $DB->get_records_select(self::TABLE, "userid $insql", $params);
        $byuser = [];
        foreach ($rows as $row) {
            $byuser[(int) $row->userid] = $row;
        }
        return $byuser;
    }

    public function delete_for_user(int $userid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['userid' => $userid]);
    }
}
