<?php
namespace local_coderunner_agent\lti;

defined('MOODLE_INTERNAL') || die();

/**
 * Keep the LTI claims that auth_lti drops (docs/lti-1.3-integration.md §6.2).
 *
 * auth_lti logs the launching user in with complete_user_login(), which fires
 * \core\event\user_loggedin while /enrol/lti/launch.php is still handling the launch.
 * At that point the id_token has already been verified by enrol_lti, so the payload can
 * be read here without checking the signature again.
 *
 * Known limit: when the same user is already logged in, auth_lti skips
 * complete_user_login(), so no event fires and the row is not refreshed on that launch.
 */
class identity_observer {

    private const CLAIM = 'https://purl.imsglobal.org/spec/lti/claim/';

    /** Scripts that run an LTI launch on this site. */
    private const LAUNCH_SCRIPTS = ['/enrol/lti/launch.php'];

    public static function user_loggedin(\core\event\user_loggedin $event): void {
        try {
            $launchdata = self::current_launch_data();
            if ($launchdata !== null) {
                self::process((int) $event->userid, $launchdata);
            }
        } catch (\Throwable $e) {
            // Never break the login over this.
            debugging('local_coderunner_agent: LTI identity not saved: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    public static function user_deleted(\core\event\user_deleted $event): void {
        (new identity_repository())->delete_for_user((int) $event->objectid);
    }

    /**
     * Store the claims for a user, sync the idnumber and pick the session language when enabled.
     *
     * @return bool true when the launch belongs to the user and was stored
     */
    public static function process(int $userid, array $launchdata): bool {
        global $CFG, $DB, $SESSION, $USER;

        $claims = self::extract_claims($launchdata);
        if ($claims === null) {
            return false;
        }
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0]);
        if (!$user || $user->auth !== 'lti') {
            return false;
        }
        // The (iss, sub) pair must be bound to exactly this account.
        $bound = $DB->get_field('auth_lti_linked_login', 'userid', [
            'issuer256' => hash('sha256', $claims['issuer']),
            'sub256' => hash('sha256', $claims['sub']),
        ]);
        if ((int) $bound !== $userid) {
            debugging("local_coderunner_agent: launch for {$claims['sub']} is not bound to user {$userid}; ignored",
                DEBUG_DEVELOPER);
            return false;
        }

        (new identity_repository())->save($userid, $claims);

        $update = [];
        if (get_config('local_coderunner_agent', 'lti_sync_idnumber') && $claims['platform_idnumber'] !== null
                && $claims['platform_idnumber'] !== $user->idnumber) {
            $update['idnumber'] = $claims['platform_idnumber'];
        }
        if (get_config('local_coderunner_agent', 'lti_sync_lang') && $claims['locale'] !== null
                && isset($USER->id) && (int) $USER->id === $userid) {
            $lang = self::moodle_lang($claims['locale']);
            if ($lang !== null) {
                // Show this session in the official Moodle's language, as the language menu would.
                // Not user.lang: enrol_lti sets that to the published resource's language later in
                // this same launch. The user can still pick another language in the menu.
                $SESSION->lang = $lang;
            }
        }
        if ($update) {
            require_once($CFG->dirroot . '/user/lib.php');
            user_update_user((object) (['id' => $userid] + $update), false, false);
            if (isset($USER->id) && (int) $USER->id === $userid) {
                foreach ($update as $field => $value) {
                    $USER->$field = $value;
                }
            }
        }
        return true;
    }

    /**
     * Pick the claims we keep from an LTI launch payload.
     *
     * @return array|null null when iss or sub is missing
     */
    public static function extract_claims(array $launchdata): ?array {
        $iss = self::string_or_null($launchdata['iss'] ?? null);
        $sub = self::string_or_null($launchdata['sub'] ?? null);
        if ($iss === null || $sub === null) {
            return null;
        }
        $context = $launchdata[self::CLAIM . 'context'] ?? [];
        return [
            'issuer' => $iss,
            'sub' => $sub,
            'platform_username' => self::string_or_null($launchdata[self::CLAIM . 'ext']['user_username'] ?? null),
            'platform_idnumber' => self::string_or_null($launchdata[self::CLAIM . 'lis']['person_sourcedid'] ?? null),
            'locale' => self::string_or_null($launchdata[self::CLAIM . 'launch_presentation']['locale'] ?? null, 30),
            'last_context_id' => self::string_or_null($context['id'] ?? null),
            'last_context_title' => self::string_or_null($context['title'] ?? null),
        ];
    }

    /**
     * Map an LTI locale (BCP 47, e.g. "ja", "zh-CN", "en-US") to an installed Moodle language.
     */
    public static function moodle_lang(string $locale): ?string {
        $candidate = strtolower(str_replace('-', '_', trim($locale)));
        $manager = get_string_manager();
        foreach ([$candidate, strtok($candidate, '_')] as $lang) {
            if ($lang !== '' && $lang !== false && $manager->translation_exists($lang, false)) {
                return $lang;
            }
        }
        return null;
    }

    /**
     * The verified launch payload of the current request, if this request is an LTI launch.
     */
    private static function current_launch_data(): ?array {
        global $SCRIPT;
        if (!in_array($SCRIPT, self::LAUNCH_SCRIPTS, true)) {
            return null;
        }
        $idtoken = optional_param('id_token', '', PARAM_RAW);
        if ($idtoken !== '') {
            return self::decode_payload($idtoken);
        }
        $launchid = optional_param('launchid', '', PARAM_RAW);
        if ($launchid !== '') {
            return (new \enrol_lti\local\ltiadvantage\lib\launch_cache_session())->getLaunchData($launchid);
        }
        return null;
    }

    /**
     * Decode the payload of a JWT (no signature check: enrol_lti verified it in this request).
     */
    public static function decode_payload(string $jwt): ?array {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $b64 = strtr($parts[1], '-_', '+/');
        $json = base64_decode(str_pad($b64, strlen($b64) + (4 - strlen($b64) % 4) % 4, '='), true);
        $data = $json === false ? null : json_decode($json, true);
        return is_array($data) ? $data : null;
    }

    private static function string_or_null($value, int $maxlength = 255): ?string {
        if (!is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);
        return $value === '' ? null : \core_text::substr($value, 0, $maxlength);
    }
}
