<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace core_auth\passkey;

use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\WebAuthnException;
use stdClass;

/**
 * Passkey (WebAuthn discoverable credential) registration and sign-in.
 *
 * A passkey is an alternative to the password of an account whose authentication method opts in through
 * {@see \auth_plugin_base::supports_passkeys()}. The password keeps working.
 *
 * @package    core_auth
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class manager {
    /** @var string Purpose of a registration challenge. */
    public const PURPOSE_REGISTER = 'register';

    /** @var string Purpose of a sign-in challenge. */
    public const PURPOSE_LOGIN = 'login';

    /** @var string Session key holding the outstanding challenges. */
    private const SESSION_KEY = 'core_auth_passkey_challenges';

    /** @var int Outstanding challenges kept per purpose, so that several open tabs keep working. */
    private const MAX_CHALLENGES = 5;

    /** @var int The longest passkey name, in characters. */
    public const NAME_MAXLENGTH = 255;

    /** @var int How long the browser prompt stays open, in seconds. */
    private const PROMPT_TIMEOUT = 300;

    /** @var array COSE algorithm identifiers by OpenSSL key type. */
    private const COSE_ALGORITHMS = [
        OPENSSL_KEYTYPE_EC => -7,
        OPENSSL_KEYTYPE_RSA => -257,
    ];

    /** @var int COSE algorithm identifier of EdDSA (Ed25519). */
    private const COSE_EDDSA = -8;

    /** @var string The site's origin: scheme, host and port of wwwroot. */
    private string $origin;

    /** @var string The relying party id: the host of wwwroot. */
    private string $rpid;

    /**
     * Constructor.
     */
    public function __construct() {
        global $CFG;
        require_once($CFG->libdir . '/webauthn/src/WebAuthn.php');

        // Browsers report the origin with a lower case scheme and host, and without the scheme's default port.
        $url = new \moodle_url($CFG->wwwroot);
        $scheme = strtolower($url->get_scheme());
        $host = strtolower($url->get_host());
        $port = (int) $url->get_port();
        $defaultport = ['https' => 443, 'http' => 80][$scheme] ?? 0;
        $this->origin = $scheme . '://' . $host . ($port && $port !== $defaultport ? ':' . $port : '');
        $this->rpid = $host;
    }

    /**
     * Returns a new instance of the WebAuthn library.
     *
     * The library keeps the challenge and the last signature counter in the instance, so every set of options and
     * every verification gets its own instance.
     *
     * @return WebAuthn
     */
    private function new_webauthn(): WebAuthn {
        global $SITE;
        return new WebAuthn(format_string($SITE->fullname, true, ['escape' => false]), $this->rpid);
    }

    /**
     * Whether passkey sign-in is enabled on this site.
     *
     * Browsers allow passkeys only in a secure context: https, or localhost for development.
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        global $CFG;
        if (empty($CFG->enablepasskeys)) {
            return false;
        }
        return is_https() || strtolower((new \moodle_url($CFG->wwwroot))->get_host()) === 'localhost';
    }

    /**
     * Whether the given user may register and use passkeys.
     *
     * Suspension is not checked here, so that the passkeys of a suspended user can still be managed. Signing in checks
     * it, see {@see self::authenticate()}.
     *
     * @param stdClass $user A user record with at least the id, auth, deleted and mnethostid fields.
     * @return bool
     */
    public static function user_can_use(stdClass $user): bool {
        if (!self::is_enabled() || empty($user->id) || isguestuser($user) || !empty($user->deleted)) {
            return false;
        }
        if (is_mnet_remote_user($user)) {
            return false;
        }
        $authentication = \core\di::get(\core\authentication::class);
        $auth = empty($user->auth) ? 'manual' : $user->auth;
        return $authentication->is_enabled($auth) && $authentication->get_plugin($auth)->supports_passkeys();
    }

    /**
     * Returns the options for navigator.credentials.create() and remembers the challenge.
     *
     * @param stdClass $user The user registering a passkey.
     * @return stdClass
     */
    public function get_registration_options(stdClass $user): stdClass {
        if (!self::user_can_use($user) || \core\session\manager::is_loggedinas()) {
            throw new \moodle_exception('passkeynotallowed', 'auth');
        }
        $handle = $this->get_user_handle($user->id);
        $exclude = array_map(
            fn(stdClass $passkey): string => self::base64url_decode($passkey->credentialid),
            $this->get_user_passkeys($user->id),
        );
        $webauthn = $this->new_webauthn();
        $options = $webauthn->getCreateArgs(
            hex2bin($handle),
            $user->username,
            fullname($user),
            self::PROMPT_TIMEOUT,
            true,
            true,
            null,
            $exclude,
        );
        $this->remember_challenge(self::PURPOSE_REGISTER, $webauthn->getChallenge(), $handle);
        return $options;
    }

    /**
     * Returns the options for navigator.credentials.get() and remembers the challenge.
     *
     * No credential ids are listed, so the options do not reveal any account.
     *
     * @return stdClass
     */
    public function get_login_options(): stdClass {
        if (!self::is_enabled()) {
            throw new \moodle_exception('passkeynotallowed', 'auth');
        }
        $webauthn = $this->new_webauthn();
        $options = $webauthn->getGetArgs([], self::PROMPT_TIMEOUT, true, true, true, true, true, true);
        $this->remember_challenge(self::PURPOSE_LOGIN, $webauthn->getChallenge());
        return $options;
    }

    /**
     * Verifies a new credential and stores it as a passkey of the user.
     *
     * The caller must have checked the sesskey and re-authenticated the user.
     *
     * @param stdClass $user The user registering a passkey.
     * @param string $response JSON with the base64 fields id, clientDataJSON and attestationObject.
     * @param string $name The name the user gives the passkey.
     * @return stdClass The stored passkey record.
     * @throws \moodle_exception If the credential is not valid.
     */
    public function register(stdClass $user, string $response, string $name): stdClass {
        global $DB;

        if (!self::user_can_use($user) || \core\session\manager::is_loggedinas()) {
            throw new \moodle_exception('passkeynotallowed', 'auth');
        }
        $name = clean_param(trim($name), PARAM_TEXT);
        if ($name === '') {
            throw new \moodle_exception('required', 'moodle');
        }
        if (\core_text::strlen($name) > self::NAME_MAXLENGTH) {
            throw new \moodle_exception('maximumchars', 'moodle', '', self::NAME_MAXLENGTH);
        }
        $data = $this->decode_response($response, ['clientDataJSON', 'attestationObject']);
        $challenge = $this->take_challenge(self::PURPOSE_REGISTER, $data->clientDataJSON, $handle);
        if ($challenge === null) {
            throw new \moodle_exception('passkeyinvalid', 'auth');
        }
        $webauthn = $this->new_webauthn();
        try {
            $result = $webauthn->processCreate(
                $data->clientDataJSON,
                $data->attestationObject,
                $challenge,
                true,
                true,
                false,
            );
        } catch (WebAuthnException $e) {
            throw new \moodle_exception('passkeyinvalid', 'auth', '', null, $e->getMessage());
        }

        $credentialid = self::base64url_encode($result->credentialId);
        $hash = hash('sha256', $result->credentialId);
        if ($DB->record_exists('user_passkeys', ['credentialidhash' => $hash])) {
            throw new \moodle_exception('passkeyexists', 'auth');
        }

        $now = \core\di::get(\core\clock::class)->time();
        $record = (object) [
            'userid' => $user->id,
            'credentialid' => $credentialid,
            'credentialidhash' => $hash,
            // The handle the authenticator received with these options, which it returns at every sign-in.
            'userhandle' => $handle,
            'publickey' => $result->credentialPublicKey,
            'algorithm' => self::get_cose_algorithm($result->credentialPublicKey),
            'signcount' => (int) $result->signatureCounter,
            'name' => $name,
            'aaguid' => self::format_aaguid($result->AAGUID),
            'backupeligible' => (int) !empty($result->isBackupEligible),
            'timecreated' => $now,
            'timelastused' => 0,
        ];
        $record->id = $DB->insert_record('user_passkeys', $record);

        \core\event\user_passkey_created::create_from_passkey($record)->trigger();
        $this->notify($user, 'passkeyaddedemail', $record->name);

        return $record;
    }

    /**
     * Signs a user in with a passkey assertion.
     *
     * Applies the same account checks as {@see authenticate_user_login()}: the login token, the auth plugin hooks,
     * suspended and disabled accounts, the lockout, and the login failed event. Captcha is not applied, because an
     * assertion cannot be guessed and a captcha would defeat the browser's passkey autofill.
     *
     * @param string $response JSON with the base64 fields id, clientDataJSON, authenticatorData, signature, userHandle.
     * @param string $logintoken The login token of the login form.
     * @param int|null $failurereason Set to an AUTH_LOGIN_* constant.
     * @return stdClass|false The complete user record, or false.
     */
    public function authenticate(string $response, string $logintoken, ?int &$failurereason = null): stdClass|false {
        global $CFG, $DB;
        require_once($CFG->libdir . '/authlib.php');

        $failurereason = AUTH_LOGIN_FAILED;
        if (!self::is_enabled() || !\core\session\manager::validate_login_token($logintoken)) {
            $this->trigger_login_failed('', $failurereason);
            return false;
        }

        try {
            $data = $this->decode_response($response, ['clientDataJSON', 'authenticatorData', 'signature', 'userHandle']);
        } catch (\moodle_exception $e) {
            $this->trigger_login_failed('', $failurereason);
            return false;
        }

        $challenge = $this->take_challenge(self::PURPOSE_LOGIN, $data->clientDataJSON);
        $passkey = $DB->get_record('user_passkeys', ['credentialidhash' => hash('sha256', $data->id)]);
        if ($challenge === null || !$passkey) {
            $this->trigger_login_failed('', $failurereason);
            return false;
        }

        $user = get_complete_user_data('id', $passkey->userid);
        if (!$user || !self::user_can_use($user)) {
            $failurereason = AUTH_LOGIN_NOUSER;
            $this->trigger_login_failed($user->username ?? '', $failurereason, $user->id ?? null);
            return false;
        }

        $authentication = \core\di::get(\core\authentication::class);
        $authentication->get_plugin($user->auth)->pre_user_login_hook($user);
        try {
            \core\di::get(\core_auth\validate_user::class)->validate_before_web_login($user);
        } catch (\core_auth\exception\user_suspended_exception | \core_auth\exception\auth_disabled_exception $e) {
            $failurereason = AUTH_LOGIN_SUSPENDED;
            $this->trigger_login_failed($user->username, $failurereason, $user->id);
            return false;
        }
        if (empty($user->confirmed)) {
            $failurereason = AUTH_LOGIN_FAILED;
            $this->trigger_login_failed($user->username, $failurereason, $user->id);
            return false;
        }
        if (login_is_lockedout($user)) {
            $failurereason = AUTH_LOGIN_LOCKOUT;
            $this->trigger_login_failed($user->username, $failurereason, $user->id);
            return false;
        }

        $webauthn = $this->new_webauthn();
        $valid = hash_equals($passkey->userhandle, bin2hex($data->userHandle));
        if ($valid) {
            try {
                $webauthn->processGet(
                    $data->clientDataJSON,
                    $data->authenticatorData,
                    $data->signature,
                    $passkey->publickey,
                    $challenge,
                    (int) $passkey->signcount,
                    true,
                    true,
                );
            } catch (WebAuthnException $e) {
                $valid = false;
            }
        }
        if (!$valid) {
            login_attempt_failed($user);
            $failurereason = AUTH_LOGIN_FAILED;
            $this->trigger_login_failed($user->username, $failurereason, $user->id);
            return false;
        }

        $passkeyusername = $user->username;
        foreach ($authentication->get_enabled_plugins() as $authname) {
            $authentication->get_plugin($authname)->user_authenticated_hook($user, $user->username, '');
        }

        // A hook may have suspended or removed the account, as authenticate_user_login() also checks.
        if (empty($user->id)) {
            $failurereason = AUTH_LOGIN_NOUSER;
            $this->trigger_login_failed($passkeyusername, $failurereason);
            return false;
        }
        try {
            \core\di::get(\core_auth\validate_user::class)->validate_is_not_suspended($user);
        } catch (\core_auth\exception\user_suspended_exception $e) {
            $failurereason = AUTH_LOGIN_SUSPENDED;
            $this->trigger_login_failed($user->username, $failurereason, $user->id);
            return false;
        }

        $DB->update_record('user_passkeys', (object) [
            'id' => $passkey->id,
            'signcount' => (int) $webauthn->getSignatureCounter() ?: (int) $passkey->signcount,
            'timelastused' => \core\di::get(\core\clock::class)->time(),
        ]);
        login_attempt_valid($user);
        $failurereason = AUTH_LOGIN_OK;
        return $user;
    }

    /**
     * Returns the passkeys of a user, newest first.
     *
     * @param int $userid
     * @return stdClass[]
     */
    public function get_user_passkeys(int $userid): array {
        global $DB;
        return $DB->get_records('user_passkeys', ['userid' => $userid], 'timecreated DESC, id DESC');
    }

    /**
     * Returns the passkeys of a user for the core_auth/passkeys template.
     *
     * @param stdClass $user The owner of the passkeys.
     * @param \moodle_url $pageurl The page that lists them, which also removes them.
     * @return array[]
     */
    public function export_passkeys(stdClass $user, \moodle_url $pageurl): array {
        return array_map(fn(stdClass $passkey): array => [
            // The template escapes the name.
            'name' => format_string($passkey->name, true, ['escape' => false]),
            'timecreated' => userdate($passkey->timecreated),
            'timelastused' => $passkey->timelastused
                ? userdate($passkey->timelastused)
                : get_string('passkeynever', 'core_auth'),
            'deleteurl' => (new \moodle_url($pageurl, ['delete' => $passkey->id, 'sesskey' => sesskey()]))->out(false),
        ], array_values($this->get_user_passkeys($user->id)));
    }

    /**
     * Deletes one passkey of a user.
     *
     * The caller must have checked the sesskey and the permission to manage the user's passkeys.
     *
     * @param stdClass $user The owner of the passkey.
     * @param int $passkeyid
     */
    public function delete_passkey(stdClass $user, int $passkeyid): void {
        global $DB;
        $passkey = $DB->get_record('user_passkeys', ['id' => $passkeyid, 'userid' => $user->id], '*', MUST_EXIST);
        $DB->delete_records('user_passkeys', ['id' => $passkey->id]);
        \core\event\user_passkey_deleted::create_from_passkey($passkey)->trigger();
        $this->notify($user, 'passkeyremovedemail', $passkey->name);
    }

    /**
     * Revokes all passkeys of a user, firing an event for each, and tells the user once.
     *
     * @param stdClass $user
     */
    public function revoke_all(stdClass $user): void {
        global $DB;
        $passkeys = $this->get_user_passkeys($user->id);
        foreach ($passkeys as $passkey) {
            $DB->delete_records('user_passkeys', ['id' => $passkey->id]);
            \core\event\user_passkey_deleted::create_from_passkey($passkey)->trigger();
        }
        if ($passkeys) {
            $this->notify($user, 'passkeysrevokedemail', '');
        }
    }

    /**
     * Revokes a user's passkeys whenever their password changes.
     *
     * Changing or resetting the password is how an account is recovered, whoever does it, so a passkey an intruder
     * may have added must not survive it.
     *
     * @param \core\event\user_password_updated $event
     */
    public static function password_updated(\core\event\user_password_updated $event): void {
        if (!empty($event->other['rehash'])) {
            return;
        }
        $user = \core_user::get_user($event->relateduserid);
        if ($user) {
            (new self())->revoke_all($user);
        }
    }

    /**
     * Deletes all passkeys of a user, for example when the account is deleted.
     *
     * @param int $userid
     */
    public static function delete_user_passkeys(int $userid): void {
        global $DB;
        $DB->delete_records('user_passkeys', ['userid' => $userid]);
    }

    /**
     * Whether the current user may manage the passkeys of the given user.
     *
     * Users manage their own passkeys. Others need moodle/user:update, and only a site admin may manage another
     * site admin's passkeys. Nobody manages passkeys while logged in as someone else.
     *
     * Managing means listing and removing, which stays possible when passkey sign-in is off or the user's
     * authentication method does not support passkeys, so that passkeys can always be revoked. Adding a passkey also
     * needs {@see self::user_can_use()}.
     *
     * @param stdClass $user
     * @return bool
     */
    public static function can_manage(stdClass $user): bool {
        global $USER;
        if (!isloggedin() || isguestuser() || \core\session\manager::is_loggedinas()) {
            return false;
        }
        if (empty($user->id) || isguestuser($user) || !empty($user->deleted)) {
            return false;
        }
        if ($user->id == $USER->id) {
            return true;
        }
        if (is_siteadmin($user) && !is_siteadmin()) {
            return false;
        }
        return has_capability('moodle/user:update', \core\context\system::instance());
    }

    /**
     * Returns the WebAuthn user handle of a user: random, stable for all of the user's passkeys, never the user id.
     *
     * @param int $userid
     * @return string 64 hex characters.
     */
    private function get_user_handle(int $userid): string {
        global $DB, $SESSION;
        $handle = $DB->get_field_sql(
            'SELECT MIN(userhandle) FROM {user_passkeys} WHERE userid = ?',
            [$userid],
        );
        if ($handle) {
            return $handle;
        }
        // Before the first passkey is stored, keep the new handle in the session, so that the handle the browser
        // received with the registration options is the one stored with the passkey.
        $handles = $SESSION->{self::SESSION_KEY . '_handles'} ?? [];
        $handles[$userid] ??= bin2hex(random_bytes(32));
        $SESSION->{self::SESSION_KEY . '_handles'} = $handles;
        return $handles[$userid];
    }

    /**
     * Remembers a challenge in the session.
     *
     * @param string $purpose One of the PURPOSE_* constants.
     * @param ByteBuffer $challenge
     * @param string $handle The user handle issued with a registration challenge.
     */
    private function remember_challenge(string $purpose, ByteBuffer $challenge, string $handle = ''): void {
        global $SESSION;
        $challenges = $SESSION->{self::SESSION_KEY} ?? [];
        $list = $challenges[$purpose] ?? [];
        $list[bin2hex($challenge->getBinaryString())] = $handle;
        $challenges[$purpose] = array_slice($list, -self::MAX_CHALLENGES, null, true);
        $SESSION->{self::SESSION_KEY} = $challenges;
    }

    /**
     * Finds and removes the challenge a response answers, so that each challenge is used once.
     *
     * A challenge is only ever accepted for the purpose it was issued for.
     *
     * @param string $purpose One of the PURPOSE_* constants.
     * @param string $clientdatajson The client data of the response.
     * @param string|null $handle Set to the user handle issued with the challenge.
     * @return ByteBuffer|null The challenge, or null if it is unknown, used, or issued for another purpose.
     */
    private function take_challenge(string $purpose, string $clientdatajson, ?string &$handle = null): ?ByteBuffer {
        global $SESSION;
        $clientdata = json_decode($clientdatajson);
        if (!is_object($clientdata) || !isset($clientdata->challenge, $clientdata->origin)) {
            return null;
        }
        if (!is_string($clientdata->challenge)) {
            return null;
        }
        // The browser must report this site's origin: scheme, host and port.
        if (!is_string($clientdata->origin) || $clientdata->origin !== $this->origin) {
            return null;
        }
        $challenge = bin2hex(self::base64url_decode($clientdata->challenge));
        $challenges = $SESSION->{self::SESSION_KEY} ?? [];
        $list = $challenges[$purpose] ?? [];
        if ($challenge === '' || !array_key_exists($challenge, $list)) {
            return null;
        }
        $handle = $list[$challenge];
        unset($list[$challenge]);
        $challenges[$purpose] = $list;
        $SESSION->{self::SESSION_KEY} = $challenges;
        return new ByteBuffer(hex2bin($challenge));
    }

    /**
     * Decodes a JSON response from the browser.
     *
     * @param string $response JSON with base64 encoded binary fields, and id.
     * @param string[] $fields The required binary fields.
     * @return stdClass The binary fields, and id as the raw credential id.
     * @throws \moodle_exception If the response is malformed.
     */
    private function decode_response(string $response, array $fields): stdClass {
        $json = json_decode($response);
        if (!is_object($json)) {
            throw new \moodle_exception('passkeyinvalid', 'auth');
        }
        $data = new stdClass();
        foreach (array_merge(['id'], $fields) as $field) {
            $value = isset($json->{$field}) && is_string($json->{$field}) ? base64_decode($json->{$field}, true) : false;
            if ($value === false || ($value === '' && $field !== 'userHandle')) {
                throw new \moodle_exception('passkeyinvalid', 'auth');
            }
            $data->{$field} = $value;
        }
        return $data;
    }

    /**
     * Triggers the login failed event, as the password login does.
     *
     * @param string $username
     * @param int $reason An AUTH_LOGIN_* constant.
     * @param int|null $userid
     */
    private function trigger_login_failed(string $username, int $reason, ?int $userid = null): void {
        $data = ['other' => ['username' => $username, 'reason' => $reason, 'method' => 'passkey']];
        if ($userid !== null) {
            $data['userid'] = $userid;
        }
        \core\event\user_login_failed::create($data)->trigger();
    }

    /**
     * Emails the user that a passkey was added to or removed from the account.
     *
     * @param stdClass $user
     * @param string $identifier The language string of the message.
     * @param string $name The passkey's name.
     */
    private function notify(stdClass $user, string $identifier, string $name): void {
        global $CFG;
        $supportuser = \core_user::get_support_user();
        // The message is plain text, in the language of the user it is sent to.
        $previouslang = force_current_language(!empty($user->lang) ? $user->lang : $CFG->lang);
        try {
            $a = (object) [
                'name' => $name,
                'sitename' => format_string(get_site()->fullname, true, ['escape' => false]),
                'url' => (new \moodle_url('/user/passkeys.php'))->out(false),
            ];
            $subject = get_string($identifier . 'subject', 'core_auth', $a);
            $message = get_string($identifier, 'core_auth', $a);
        } finally {
            force_current_language($previouslang);
        }
        email_to_user($user, $supportuser, $subject, $message);
    }

    /**
     * Returns the COSE algorithm identifier of a verified public key.
     *
     * A key OpenSSL cannot read is an EdDSA key: the library accepts no other key type it cannot read.
     *
     * @param string $pem
     * @return int
     */
    private static function get_cose_algorithm(string $pem): int {
        // OpenSSL builds without Ed25519 cannot read an EdDSA key, which the library then verifies with sodium.
        $key = openssl_pkey_get_public($pem);
        $details = $key ? openssl_pkey_get_details($key) : false;
        return self::COSE_ALGORITHMS[$details['type'] ?? -1] ?? self::COSE_EDDSA;
    }

    /**
     * Formats an AAGUID as a UUID string.
     *
     * @param ByteBuffer|string|null $aaguid
     * @return string
     */
    private static function format_aaguid($aaguid): string {
        $binary = $aaguid instanceof ByteBuffer ? $aaguid->getBinaryString() : (string) $aaguid;
        if (strlen($binary) !== 16) {
            return '';
        }
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($binary), 4));
    }

    /**
     * Encodes binary data as base64url without padding.
     *
     * @param string $binary
     * @return string
     */
    private static function base64url_encode(string $binary): string {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    /**
     * Decodes base64url data, with or without padding.
     *
     * @param string $data
     * @return string
     */
    private static function base64url_decode(string $data): string {
        return (string) base64_decode(strtr($data, '-_', '+/'), true);
    }
}
