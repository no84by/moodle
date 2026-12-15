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

use core_auth\tests\passkey_authenticator;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the passkey manager, with real WebAuthn signatures checked by the real library.
 *
 * @package    core_auth
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(manager::class)]
final class manager_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->libdir . '/authlib.php');
        $this->resetAfterTest();
        set_config('enablepasskeys', 1);
    }

    /**
     * Registers a passkey for the user, as the current user.
     *
     * @param \stdClass $user
     * @param passkey_authenticator $authenticator
     * @return \stdClass The passkey record.
     */
    private function register(\stdClass $user, passkey_authenticator $authenticator): \stdClass {
        $this->setUser($user);
        $manager = new manager();
        return $manager->register($user, $authenticator->create($manager->get_registration_options($user)), 'Laptop');
    }

    /**
     * Signs in with the authenticator.
     *
     * @param passkey_authenticator $authenticator
     * @param int|null $failurereason
     * @param int $flags
     * @param string|null $userhandle
     * @return \stdClass|false
     */
    private function login(
        passkey_authenticator $authenticator,
        ?int &$failurereason = null,
        int $flags = passkey_authenticator::FLAG_UP | passkey_authenticator::FLAG_UV,
        ?string $userhandle = null,
    ): \stdClass|false {
        $this->setUser(null);
        $manager = new manager();
        $response = $authenticator->get($manager->get_login_options(), $flags, $userhandle);
        return $manager->authenticate($response, \core\session\manager::get_login_token(), $failurereason);
    }

    public function test_register_and_login(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();

        $sink = $this->redirectEmails();
        $events = $this->redirectEvents();
        $passkey = $this->register($user, $authenticator);
        $this->assertSame(1, $sink->count());
        $this->assertInstanceOf(\core\event\user_passkey_created::class, $events->get_events()[0]);
        $this->assertSame(-7, (int) $passkey->algorithm);
        $this->assertSame(64, strlen($passkey->userhandle));
        $this->assertNotSame((string) $user->id, hex2bin($passkey->userhandle));

        $authenticator->signcount = 5;
        $result = $this->login($authenticator, $failurereason);
        $this->assertSame((int) $user->id, (int) $result->id);
        $this->assertSame(AUTH_LOGIN_OK, $failurereason);
        $record = $DB->get_record('user_passkeys', ['id' => $passkey->id]);
        $this->assertSame(5, (int) $record->signcount);
        $this->assertGreaterThan(0, (int) $record->timelastused);
    }

    public function test_second_passkey_shares_the_user_handle(): void {
        $user = $this->getDataGenerator()->create_user();
        $first = $this->register($user, new passkey_authenticator());
        $second = $this->register($user, new passkey_authenticator());
        $this->assertSame($first->userhandle, $second->userhandle);
    }

    public function test_first_passkeys_from_two_sessions_both_work(): void {
        global $SESSION;
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $manager = new manager();
        $laptop = new passkey_authenticator();
        $phone = new passkey_authenticator();

        // Two sessions open the page before either has a passkey, so each issues its own new handle.
        $laptopoptions = $manager->get_registration_options($user);
        $laptopsession = clone $SESSION;
        $SESSION = new \stdClass();
        $phoneoptions = $manager->get_registration_options($user);
        $manager->register($user, $phone->create($phoneoptions), 'Phone');

        $SESSION = $laptopsession;
        $manager->register($user, $laptop->create($laptopoptions), 'Laptop');

        $this->assertNotFalse($this->login($laptop));
        $this->assertNotFalse($this->login($phone));
    }

    public function test_malformed_client_data_fails_cleanly(): void {
        $this->setUser(null);
        $manager = new manager();
        $manager->get_login_options();
        $response = json_encode([
            'id' => base64_encode('x'),
            'clientDataJSON' => base64_encode(json_encode(['challenge' => ['x'], 'origin' => 'https://www.example.com'])),
            'authenticatorData' => base64_encode('x'),
            'signature' => base64_encode('x'),
            'userHandle' => '',
        ]);
        $this->assertFalse($manager->authenticate($response, \core\session\manager::get_login_token(), $failurereason));
        $this->assertSame(AUTH_LOGIN_FAILED, $failurereason);
    }

    public function test_challenge_is_used_once(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        $this->setUser(null);
        $manager = new manager();
        $response = $authenticator->get($manager->get_login_options());
        $this->assertNotFalse($manager->authenticate($response, \core\session\manager::get_login_token()));
        $this->assertFalse($manager->authenticate($response, \core\session\manager::get_login_token()));
    }

    public function test_registration_challenge_cannot_log_in(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        // Both challenges live in the same (logged out) session, so only their purpose tells them apart.
        $this->setUser(null);
        $manager = new manager();
        $manager->get_login_options();
        $response = $authenticator->get($manager->get_registration_options($user));
        $this->assertFalse($manager->authenticate($response, \core\session\manager::get_login_token()));
    }

    public function test_login_refuses_another_origin(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        // Another service on the same host.
        $authenticator->origin = 'https://www.example.com:8443';
        $this->assertFalse($this->login($authenticator));
    }

    public function test_registration_refuses_another_origin(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->expectException(\moodle_exception::class);
        $this->register($user, new passkey_authenticator('www.example.com', 'https://www.example.com:8443'));
    }

    public function test_login_refuses_another_rp_id(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        $authenticator->rpid = 'example.org';
        $this->assertFalse($this->login($authenticator));
    }

    public function test_login_requires_user_verification(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        $this->assertFalse($this->login($authenticator, $failurereason, passkey_authenticator::FLAG_UP));
        $this->assertSame(AUTH_LOGIN_FAILED, $failurereason);
    }

    public function test_registration_requires_user_verification(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $manager = new manager();
        $authenticator = new passkey_authenticator();
        $this->expectException(\moodle_exception::class);
        $manager->register(
            $user,
            $authenticator->create($manager->get_registration_options($user), passkey_authenticator::FLAG_UP),
            'Laptop',
        );
    }

    public function test_login_refuses_a_counter_going_back(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        $authenticator->signcount = 10;
        $this->assertNotFalse($this->login($authenticator));
        $authenticator->signcount = 9;
        $this->assertFalse($this->login($authenticator));
    }

    public function test_synced_passkey_with_zero_counter(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        $this->assertNotFalse($this->login($authenticator));
        $this->assertNotFalse($this->login($authenticator));
    }

    public function test_login_refuses_another_users_handle(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        $failed = get_user_preferences('login_failed_count_since_success', 0, $user);
        $this->assertFalse($this->login($authenticator, $failurereason, userhandle: random_bytes(32)));
        $this->assertSame(AUTH_LOGIN_FAILED, $failurereason);
        $this->assertGreaterThan($failed, get_user_preferences('login_failed_count_since_success', 0, $user->id));
    }

    public function test_login_refuses_an_unknown_passkey(): void {
        $events = $this->redirectEvents();
        $this->assertFalse($this->login(new passkey_authenticator(), $failurereason));
        $this->assertSame(AUTH_LOGIN_FAILED, $failurereason);
        $this->assertInstanceOf(\core\event\user_login_failed::class, $events->get_events()[0]);
    }

    public function test_login_refuses_a_bad_login_token(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        $this->setUser(null);
        $manager = new manager();
        $this->assertFalse($manager->authenticate($authenticator->get($manager->get_login_options()), 'wrong'));
    }

    public function test_login_refuses_a_suspended_user(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        $DB->set_field('user', 'suspended', 1, ['id' => $user->id]);
        $this->assertFalse($this->login($authenticator, $failurereason));
        $this->assertSame(AUTH_LOGIN_SUSPENDED, $failurereason);
    }

    public function test_login_refuses_an_unconfirmed_user(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        $DB->set_field('user', 'confirmed', 0, ['id' => $user->id]);
        $this->assertFalse($this->login($authenticator));
    }

    public function test_login_refuses_a_locked_out_user(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        set_config('lockoutthreshold', 1);
        login_lock_account($user);
        $this->assertFalse($this->login($authenticator, $failurereason));
        $this->assertSame(AUTH_LOGIN_LOCKOUT, $failurereason);
    }

    public function test_login_refuses_an_auth_method_without_passkeys(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        $DB->set_field('user', 'auth', 'nologin', ['id' => $user->id]);
        $this->assertFalse($this->login($authenticator, $failurereason));
        $this->assertSame(AUTH_LOGIN_NOUSER, $failurereason);
    }

    public function test_disabled_feature(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);
        $manager = new manager();
        $regoptions = $manager->get_registration_options($user);
        $regresponse = $authenticator->create($regoptions);
        $this->setUser(null);
        $loginresponse = $authenticator->get($manager->get_login_options());

        set_config('enablepasskeys', 0);
        $this->assertFalse(manager::is_enabled());
        $this->assertFalse(manager::user_can_use($user));
        $this->setUser($user);
        try {
            $manager->get_registration_options($user);
            $this->fail('Registration options were issued while passkeys are disabled.');
        } catch (\moodle_exception $e) {
            $this->assertSame('passkeynotallowed', $e->errorcode);
        }
        try {
            $manager->register($user, $regresponse, 'Phone');
            $this->fail('Registration succeeded while passkeys are disabled.');
        } catch (\moodle_exception $e) {
            $this->assertSame('passkeynotallowed', $e->errorcode);
        }
        $this->setUser(null);
        try {
            $manager->get_login_options();
            $this->fail('Login options were issued while passkeys are disabled.');
        } catch (\moodle_exception $e) {
            $this->assertSame('passkeynotallowed', $e->errorcode);
        }
        $events = $this->redirectEvents();
        $this->assertFalse($manager->authenticate($loginresponse, \core\session\manager::get_login_token(), $failurereason));
        $this->assertSame(AUTH_LOGIN_FAILED, $failurereason);
        $failed = $events->get_events();
        $this->assertCount(1, $failed);
        $this->assertInstanceOf(\core\event\user_login_failed::class, $failed[0]);
        $this->assertSame('passkey', $failed[0]->other['method']);
    }

    public function test_only_offered_in_a_secure_context(): void {
        global $CFG;
        $this->assertTrue(manager::is_enabled());

        $CFG->wwwroot = 'http://www.example.com/moodle';
        $this->assertFalse(manager::is_enabled());

        $CFG->wwwroot = 'http://localhost/moodle';
        $this->assertTrue(manager::is_enabled());

        $CFG->wwwroot = 'http://LocalHost/moodle';
        $this->assertTrue(manager::is_enabled());
    }

    public function test_guest_cannot_use_passkeys(): void {
        $this->assertFalse(manager::user_can_use(guest_user()));
    }

    public function test_no_registration_while_logged_in_as(): void {
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $manager = new manager();
        $authenticator = new passkey_authenticator();
        $this->setUser($user);
        $options = $manager->get_registration_options($user);
        $this->setAdminUser();
        \core\session\manager::loginas($user->id, \core\context\system::instance());
        try {
            $manager->get_registration_options($user);
            $this->fail('Registration options were issued while logged in as another user.');
        } catch (\moodle_exception $e) {
            $this->assertSame('passkeynotallowed', $e->errorcode);
        }
        $this->expectException(\moodle_exception::class);
        $manager->register($user, $authenticator->create($options), 'Laptop');
    }

    public function test_can_manage(): void {
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $admin = get_admin();

        $this->setUser($user);
        $this->assertTrue(manager::can_manage($user));
        $this->assertFalse(manager::can_manage($other));
        $this->assertFalse(manager::can_manage($admin));

        $managerrole = $this->getDataGenerator()->create_role();
        assign_capability('moodle/user:update', CAP_ALLOW, $managerrole, \core\context\system::instance());
        role_assign($managerrole, $user->id, \core\context\system::instance());
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertTrue(manager::can_manage($other));
        $this->assertFalse(manager::can_manage($admin));

        $this->setAdminUser();
        $this->assertTrue(manager::can_manage($user));
    }

    public function test_delete_passkey(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $passkey = $this->register($user, $authenticator);

        $sink = $this->redirectEmails();
        $events = $this->redirectEvents();
        (new manager())->delete_passkey($user, $passkey->id);
        $this->assertFalse($DB->record_exists('user_passkeys', ['id' => $passkey->id]));
        $this->assertSame(1, $sink->count());
        $this->assertInstanceOf(\core\event\user_passkey_deleted::class, $events->get_events()[0]);
        $this->assertFalse($this->login($authenticator));
    }

    public function test_forgotten_password_reset_revokes_passkeys(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        \core\event\user_password_updated::create_from_user($user, true)->trigger();
        $this->assertFalse($DB->record_exists('user_passkeys', ['userid' => $user->id]));
        $this->assertFalse($this->login($authenticator));
    }

    public function test_password_set_by_someone_else_revokes_passkeys(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $this->register($user, new passkey_authenticator());

        $this->setAdminUser();
        \core\event\user_password_updated::create_from_user($user)->trigger();
        $this->assertFalse($DB->record_exists('user_passkeys', ['userid' => $user->id]));
    }

    public function test_own_password_change_revokes_passkeys(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);
        $this->register($user, new passkey_authenticator());

        // The signed-in user changes their own password, for example after noticing a passkey they did not add.
        $sink = $this->redirectEmails();
        \core\event\user_password_updated::create_from_user($user)->trigger();
        $this->assertFalse($DB->record_exists('user_passkeys', ['userid' => $user->id]));
        $this->assertSame(1, $sink->count());
        $this->assertFalse($this->login($authenticator));
    }

    public function test_password_rehash_does_not_revoke_passkeys(): void {
        global $CFG, $DB;
        $password = 'Right1!pass';

        // Rehash from a legacy bcrypt hash during passkey registration keeps existing passkeys.
        $user = $this->getDataGenerator()->create_user(['auth' => 'manual', 'password' => $password]);
        $authenticator = new passkey_authenticator();
        $passkey = $this->register($user, $authenticator);
        $bcrypthash = password_hash($password, PASSWORD_BCRYPT);
        $DB->set_field('user', 'password', $bcrypthash, ['id' => $user->id]);

        $this->setUser($user);
        $sink = $this->redirectEmails();
        $errors = (new \core_auth\form\passkey_form())->validation([
            'name' => 'Phone',
            'currentpassword' => $password,
            'credential' => '{}',
        ], []);
        $this->assertSame([], $errors);
        $this->assertTrue($DB->record_exists('user_passkeys', ['id' => $passkey->id]));
        $this->assertSame(0, $sink->count());
        $newhash = $DB->get_field('user', 'password', ['id' => $user->id]);
        $this->assertFalse(\core\di::get(\core\authentication\password::class)->is_legacy_hash($newhash));

        // Rehash after password pepper rotation during normal login keeps existing passkeys.
        $pepper1 = '#GV]NLie|x$H9[$rW%94bXZvJHa%z';
        $pepper2 = '#GV]NLie|x$H9[$rW%94bXZvJHa%$';
        $CFG->passwordpeppers = [1 => $pepper1];
        $peppereduser = $this->getDataGenerator()->create_user(['auth' => 'manual', 'password' => $password]);
        $pepperedpasskey = $this->register($peppereduser, new passkey_authenticator());
        $CFG->passwordpeppers = [1 => $pepper1, 2 => $pepper2];

        $this->setUser(null);
        $sink = $this->redirectEmails();
        $loggedin = authenticate_user_login($peppereduser->username, $password, true);
        $this->assertNotFalse($loggedin);
        $this->assertTrue($DB->record_exists('user_passkeys', ['id' => $pepperedpasskey->id]));
        $this->assertSame(0, $sink->count());
        $upgradedhash = $DB->get_field('user', 'password', ['id' => $peppereduser->id]);
        $this->assertTrue(password_verify($password . $pepper2, $upgradedhash));
    }

    public function test_forgotten_password_reset_to_the_same_password_revokes_passkeys(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/login/lib.php');
        require_once($CFG->dirroot . '/login/set_password_form.php');
        $password = 'Right1!pass';
        $user = $this->getDataGenerator()->create_user(['password' => $password]);
        $this->register($user, new passkey_authenticator());
        $this->setUser(null);

        $token = random_string(32);
        $DB->insert_record('user_password_resets', (object) [
            'userid' => $user->id,
            'timerequested' => time(),
            'timererequested' => 0,
            'token' => $token,
        ]);
        \login_set_password_form::mock_submit([
            'username' => $user->username,
            'token' => $token,
            'password' => $password,
            'password2' => $password,
        ]);
        try {
            // Need @ as it will fail at \core\session\manager::login_user for session_regenerate_id.
            @core_login_process_password_set($token);
            $this->fail('The password was not set.');
        } catch (\moodle_exception $e) {
            // This happens as the password set page redirects.
            $this->assertSame('redirecterrordetected', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('user_password_resets', ['token' => $token]));
        $this->assertFalse($DB->record_exists('user_passkeys', ['userid' => $user->id]));
    }

    public function test_registration_form_counts_a_wrong_password(): void {
        $user = $this->getDataGenerator()->create_user(['password' => 'Right1!pass']);
        $this->setUser($user);
        set_config('lockoutthreshold', 2);

        $submit = ['name' => 'Laptop', 'currentpassword' => 'wrong', 'credential' => '{}'];
        \core_auth\form\passkey_form::mock_submit($submit);
        $this->assertNull((new \core_auth\form\passkey_form())->get_data());
        $this->assertEquals(1, get_user_preferences('login_failed_count_since_success', 0, $user->id));

        \core_auth\form\passkey_form::mock_submit($submit);
        $this->assertNull((new \core_auth\form\passkey_form())->get_data());
        $this->assertTrue(login_is_lockedout(\core_user::get_user($user->id)));

        // Even the right password is refused while the account is locked out.
        \core_auth\form\passkey_form::mock_submit(['currentpassword' => 'Right1!pass'] + $submit);
        $this->assertNull((new \core_auth\form\passkey_form())->get_data());
    }

    public function test_registration_form_resets_failed_attempts_on_the_right_password(): void {
        $user = $this->getDataGenerator()->create_user(['password' => 'Right1!pass']);
        $this->setUser($user);
        set_config('lockoutthreshold', 3);

        $submit = ['name' => 'Laptop', 'currentpassword' => 'wrong', 'credential' => '{}'];
        \core_auth\form\passkey_form::mock_submit($submit);
        $this->assertNull((new \core_auth\form\passkey_form())->get_data());
        $this->assertEquals(1, get_user_preferences('login_failed_count', 0, $user->id));

        // The right password resets the count towards the lockout, as a successful login does.
        \core_auth\form\passkey_form::mock_submit(['currentpassword' => 'Right1!pass'] + $submit);
        $this->assertNotNull((new \core_auth\form\passkey_form())->get_data());
        $this->assertEquals(0, get_user_preferences('login_failed_count', 0, $user->id));
    }

    public function test_registration_form_name_errors(): void {
        $user = $this->getDataGenerator()->create_user(['password' => 'Right1!pass']);
        $this->setUser($user);
        $form = new \core_auth\form\passkey_form();
        $data = ['currentpassword' => 'Right1!pass'];

        // A missing name is reported as missing, even when the browser sent no credential either.
        $errors = $form->validation(['name' => ' ', 'credential' => ''] + $data, []);
        $this->assertSame(get_string('required'), $errors['name']);

        $errors = $form->validation(['name' => str_repeat('é', 256), 'credential' => '{}'] + $data, []);
        $this->assertSame(get_string('maximumchars', '', 255), $errors['name']);

        $errors = $form->validation(['name' => str_repeat('é', 255), 'credential' => '{}'] + $data, []);
        $this->assertArrayNotHasKey('name', $errors);

        $errors = $form->validation(['name' => 'Laptop', 'credential' => ''] + $data, []);
        $this->assertSame(get_string('passkeyinvalid', 'core_auth'), $errors['name']);
    }

    public function test_registration_refuses_a_long_name_before_using_the_challenge(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $manager = new manager();
        $authenticator = new passkey_authenticator();
        $response = $authenticator->create($manager->get_registration_options($user));
        try {
            $manager->register($user, $response, str_repeat('x', 256));
            $this->fail('A name longer than the column was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('maximumchars', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('user_passkeys', ['userid' => $user->id]));

        // The challenge was not used up, so the same response registers with a valid name.
        $this->assertSame(str_repeat('x', 255), $manager->register($user, $response, str_repeat('x', 255))->name);
    }

    public function test_signature_counter_is_not_carried_over_between_sign_ins(): void {
        global $DB;
        $counting = new passkey_authenticator();
        $synced = new passkey_authenticator();
        $this->register($this->getDataGenerator()->create_user(), $counting);
        $syncedpasskey = $this->register($this->getDataGenerator()->create_user(), $synced);

        // One manager signs in a passkey with a counter, then a synced passkey, whose counter is always 0.
        $this->setUser(null);
        $manager = new manager();
        $counting->signcount = 7;
        $response = $counting->get($manager->get_login_options());
        $this->assertNotFalse($manager->authenticate($response, \core\session\manager::get_login_token()));
        $response = $synced->get($manager->get_login_options());
        $this->assertNotFalse($manager->authenticate($response, \core\session\manager::get_login_token()));

        $this->assertSame(0, (int) $DB->get_field('user_passkeys', 'signcount', ['id' => $syncedpasskey->id]));
        $this->assertNotFalse($this->login($synced));
    }

    public function test_signature_counter_is_not_carried_over_to_a_registration(): void {
        $user = $this->getDataGenerator()->create_user();
        $counting = new passkey_authenticator();
        $this->register($user, $counting);

        // The same manager signs in with a counter, then registers a synced passkey.
        $this->setUser(null);
        $manager = new manager();
        $counting->signcount = 7;
        $response = $counting->get($manager->get_login_options());
        $this->assertNotFalse($manager->authenticate($response, \core\session\manager::get_login_token()));
        $this->setUser($user);
        $synced = new passkey_authenticator();
        $passkey = $manager->register($user, $synced->create($manager->get_registration_options($user)), 'Phone');
        $this->assertSame(0, (int) $passkey->signcount);
    }

    public function test_login_refuses_a_user_suspended_by_an_auth_hook(): void {
        global $CFG;
        require_once($CFG->dirroot . '/auth/manual/auth.php');
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        // An enabled authentication plugin suspends the account in its user_authenticated_hook.
        $plugin = new class extends \auth_plugin_manual {
            #[\Override]
            public function user_authenticated_hook(&$user, $username, $password) {
                $user->suspended = 1;
            }
        };
        \core\di::set(\core\authentication::class, new class ($plugin) extends \core\authentication {
            /**
             * Constructor.
             *
             * @param \auth_plugin_base $manual The plugin to return for manual accounts.
             */
            public function __construct(
                /** @var \auth_plugin_base The plugin to return for manual accounts. */
                private \auth_plugin_base $manual,
            ) {
            }

            #[\Override]
            public function get_plugin(string $auth): \auth_plugin_base {
                return $auth === 'manual' ? $this->manual : parent::get_plugin($auth);
            }
        });

        $this->assertFalse($this->login($authenticator, $failurereason));
        $this->assertSame(AUTH_LOGIN_SUSPENDED, $failurereason);
    }

    public function test_cose_algorithm_of_a_key_openssl_cannot_read(): void {
        $method = new \ReflectionMethod(manager::class, 'get_cose_algorithm');
        $pem = "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----\n";
        $this->assertSame(-8, $method->invoke(null, $pem));
    }

    public function test_origin_ignores_case_and_default_port(): void {
        global $CFG;
        $CFG->wwwroot = 'https://WWW.Example.com:443/moodle';
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);
        $this->assertNotFalse($this->login($authenticator));
    }

    public function test_origin_keeps_another_port(): void {
        global $CFG;
        $CFG->wwwroot = 'https://www.example.com:8443/moodle';
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator('www.example.com', 'https://www.example.com:8443');
        $this->register($user, $authenticator);
        $this->assertNotFalse($this->login($authenticator));

        $authenticator->origin = 'https://www.example.com';
        $this->assertFalse($this->login($authenticator));
    }

    public function test_mnet_remote_user_cannot_use_passkeys(): void {
        global $CFG;
        $user = $this->getDataGenerator()->create_user(['mnethostid' => $CFG->mnet_localhost_id + 1]);
        $this->assertFalse(manager::user_can_use($user));
    }

    public function test_notification_is_plain_text(): void {
        global $SITE;
        $SITE->fullname = 'Fish & Chips';
        $user = $this->getDataGenerator()->create_user();
        $sink = $this->redirectEmails();
        $this->register($user, new passkey_authenticator());
        $message = $sink->get_messages()[0];
        $this->assertStringContainsString('Fish & Chips', $message->subject);
        $this->assertStringNotContainsString('&amp;', $message->subject . $message->body);
    }

    public function test_export_passkeys_leaves_escaping_to_the_template(): void {
        global $PAGE;
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $manager = new manager();
        $authenticator = new passkey_authenticator();
        $manager->register($user, $authenticator->create($manager->get_registration_options($user)), 'Tom & Jerry');

        $passkeys = $manager->export_passkeys($user, new \moodle_url('/user/passkeys.php'));
        $this->assertSame('Tom & Jerry', $passkeys[0]['name']);
        $html = $PAGE->get_renderer('core')->render_from_template('core_auth/passkeys', [
            'intro' => '',
            'haspasskeys' => true,
            'passkeys' => $passkeys,
        ]);
        $this->assertStringContainsString('<td>Tom &amp; Jerry</td>', $html);
    }

    public function test_passkeys_can_be_managed_while_they_cannot_be_used(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $passkey = $this->register($user, new passkey_authenticator());

        // Passkey sign-in is switched off, for example during an incident.
        set_config('enablepasskeys', 0);
        $this->assertFalse(manager::user_can_use($user));
        $this->assertTrue(manager::can_manage($user));
        $this->setAdminUser();
        $this->assertTrue(manager::can_manage($user));
        (new manager())->delete_passkey($user, $passkey->id);
        $this->assertFalse($DB->record_exists('user_passkeys', ['id' => $passkey->id]));
    }

    public function test_cannot_manage_guest_or_deleted_users(): void {
        $this->setAdminUser();
        $this->assertFalse(manager::can_manage(guest_user()));
        $user = $this->getDataGenerator()->create_user();
        delete_user($user);
        $this->assertFalse(manager::can_manage(\core_user::get_user($user->id)));
    }

    public function test_registration_refuses_a_registered_credential(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);
        try {
            $this->register($user, $authenticator);
            $this->fail('The same credential was registered twice.');
        } catch (\moodle_exception $e) {
            $this->assertSame('passkeyexists', $e->errorcode);
        }
    }

    public function test_responses_of_the_wrong_type_are_refused(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $manager = new manager();
        $authenticator = new passkey_authenticator();
        try {
            $manager->register(
                $user,
                $authenticator->create($manager->get_registration_options($user), type: 'webauthn.get'),
                'Laptop',
            );
            $this->fail('A registration with the wrong client data type was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('passkeyinvalid', $e->errorcode);
        }

        $this->register($user, $authenticator);
        $this->setUser(null);
        $manager = new manager();
        $response = $authenticator->get($manager->get_login_options(), type: 'webauthn.create');
        $this->assertFalse($manager->authenticate($response, \core\session\manager::get_login_token()));
    }

    public function test_only_the_latest_challenges_are_kept(): void {
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        $this->setUser(null);
        $manager = new manager();
        $oldest = $manager->get_login_options();
        for ($i = 0; $i < 5; $i++) {
            $latest = $manager->get_login_options();
        }
        $this->assertFalse($manager->authenticate($authenticator->get($oldest), \core\session\manager::get_login_token()));
        $this->assertNotFalse($manager->authenticate($authenticator->get($latest), \core\session\manager::get_login_token()));
    }

    public function test_login_refuses_a_deleted_user(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        // Mark the account deleted without the clean-up of delete_user(), which also removes the passkeys.
        $DB->set_field('user', 'deleted', 1, ['id' => $user->id]);
        $this->assertFalse($this->login($authenticator, $failurereason));
        $this->assertSame(AUTH_LOGIN_NOUSER, $failurereason);
    }

    public function test_delete_user_deletes_passkeys(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $this->register($user, new passkey_authenticator());
        $this->setAdminUser();
        delete_user($user);
        $this->assertFalse($DB->record_exists('user_passkeys', ['userid' => $user->id]));
    }

    public function test_registration_options_rp_name_is_not_html_escaped(): void {
        global $SITE;
        $SITE->fullname = 'Fish & Chips';
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $options = (new manager())->get_registration_options($user);
        $this->assertSame('Fish & Chips', $options->publicKey->rp->name);
    }

    public function test_registration_refuses_an_empty_name_before_using_the_challenge(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $manager = new manager();
        $authenticator = new passkey_authenticator();
        $response = $authenticator->create($manager->get_registration_options($user));

        foreach (['   ', '<b></b>'] as $badname) {
            try {
                $manager->register($user, $response, $badname);
                $this->fail('An empty passkey name was accepted.');
            } catch (\moodle_exception $e) {
                $this->assertSame('required', $e->errorcode);
            }
            $this->assertFalse($DB->record_exists('user_passkeys', ['userid' => $user->id]));
        }

        // The challenge was not used up, so the same response registers with a valid name.
        $this->assertSame('Laptop', $manager->register($user, $response, 'Laptop')->name);
    }

    public function test_delete_passkey_under_unsupported_auth(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $passkey = $this->register($user, new passkey_authenticator());

        $DB->set_field('user', 'auth', 'nologin', ['id' => $user->id]);
        $user = \core_user::get_user($user->id);
        $this->setUser($user);
        $this->assertFalse(manager::user_can_use($user));
        $this->assertTrue(manager::can_manage($user));

        (new manager())->delete_passkey($user, $passkey->id);
        $this->assertFalse($DB->record_exists('user_passkeys', ['id' => $passkey->id]));
    }

    public function test_login_refuses_a_user_removed_by_an_auth_hook(): void {
        global $CFG;
        require_once($CFG->dirroot . '/auth/manual/auth.php');
        $user = $this->getDataGenerator()->create_user();
        $authenticator = new passkey_authenticator();
        $this->register($user, $authenticator);

        $plugin = new class extends \auth_plugin_manual {
            #[\Override]
            public function user_authenticated_hook(&$user, $username, $password) {
                $user->id = 0;
            }
        };
        \core\di::set(\core\authentication::class, new class ($plugin) extends \core\authentication {
            /**
             * Constructor.
             *
             * @param \auth_plugin_base $manual The plugin to return for manual accounts.
             */
            public function __construct(
                /** @var \auth_plugin_base The plugin to return for manual accounts. */
                private \auth_plugin_base $manual,
            ) {
            }

            #[\Override]
            public function get_plugin(string $auth): \auth_plugin_base {
                return $auth === 'manual' ? $this->manual : parent::get_plugin($auth);
            }
        });

        $events = $this->redirectEvents();
        $this->assertFalse($this->login($authenticator, $failurereason));
        $this->assertSame(AUTH_LOGIN_NOUSER, $failurereason);
        $failed = $events->get_events();
        $this->assertCount(1, $failed);
        $this->assertInstanceOf(\core\event\user_login_failed::class, $failed[0]);
        $this->assertSame($user->username, $failed[0]->other['username']);
    }

    public function test_notification_uses_site_language_and_restores_language(): void {
        global $CFG, $SESSION, $USER;
        $CFG->lang = 'en';
        $user = $this->getDataGenerator()->create_user(['lang' => '']);
        $passkey = $this->register($user, new passkey_authenticator());

        $this->setAdminUser();
        $USER->lang = 'xx';
        $previous = force_current_language('en');
        $this->assertSame('', $previous);
        $this->assertSame('en', $SESSION->forcelang);

        $sink = $this->redirectEmails();
        (new manager())->delete_passkey($user, $passkey->id);
        $this->assertSame(1, $sink->count());
        $this->assertSame('en', $SESSION->forcelang);

        force_current_language('');
        $this->assertSame('', $SESSION->forcelang);
    }
}
