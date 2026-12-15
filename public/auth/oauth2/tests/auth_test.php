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

namespace auth_oauth2;

/**
 * Auth oauth2 auth functions tests.
 *
 * @package    auth_oauth2
 * @category   test
 * @copyright  2019 Shamim Rezaie
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\auth_oauth2\auth::class)]
#[\PHPUnit\Framework\Attributes\CoversFunction('complete_login')]
final class auth_test extends \advanced_testcase {

    public function test_get_password_change_info(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user(['auth' => 'oauth2']);
        $auth = \core\di::get(\core\authentication::class)->get_plugin($user->auth);
        $info = $auth->get_password_change_info($user);

        $this->assertEqualsCanonicalizing(['subject', 'message'], array_keys($info));
        $this->assertStringContainsString(
                'your password cannot be reset because you are using your account on another site to log in',
                $info['message']);
    }

    /**
     * Test complete_login for oauth2.
     */
    public function test_oauth2_complete_login(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        $wantsurl = new \moodle_url('/');

        $issuer = \core\oauth2\api::create_standard_issuer('microsoft');

        $info = [];
        $info['username'] = 'apple';
        $info['email'] = 'apple@example.com';
        $info['firstname'] = 'Apple';
        $info['lastname'] = 'Fruit';
        $info['url'] = 'http://apple.com/';
        $info['alternamename'] = 'Beatles';
        $info['auth'] = 'oauth2';

        $user = \auth_oauth2\api::create_new_confirmed_account($info, $issuer);
        $auth = \core\di::get(\core\authentication::class)->get_plugin($user->auth);

        // Set up mock data.
        $client = $this->createMock(\core\oauth2\client::class);
        $client->expects($this->once())->method('get_raw_userinfo')->willReturn((object)$info);
        $client->expects($this->once())->method('get_userinfo')->willReturn($info);
        $client->expects($this->once())->method('get_issuer')->willReturn($issuer);

        $sink = $this->redirectEvents();
        try {
            // Need @ as it will fail at \core\session\manager::login_user for session_regenerate_id.
            @$auth->complete_login($client, $wantsurl);
        } catch (\Exception $e) {
            // This happens as complete login is using 'redirect'.
            $this->assertInstanceOf(\moodle_exception::class, $e);
        }
        $events = $sink->get_events();
        $sink->close();

        // There are 2 events. First is core\event\user_updated and second is core\event\user_loggedin.
        $event = $events[1];
        $this->assertInstanceOf('core\event\user_loggedin', $event);

        // Make sure the extra record is in the user_loggedin event.
        $extrauserinfo = $event->other['extrauserinfo'];
        $this->assertEquals($info, $extrauserinfo);
    }

    /**
     * Test complete_login refuses a linked login whose email is outside the issuer login domains.
     *
     * @param string $authmethod Authentication method of the linked account.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('linked_login_auth_provider')]
    public function test_complete_login_linked_login_invalid_domain(string $authmethod): void {
        global $SESSION;
        $this->resetAfterTest();
        $this->setAdminUser();

        $issuer = \core\oauth2\api::create_standard_issuer('microsoft');
        $issuer->set('alloweddomains', 'example.org');
        $issuer->update();

        $info = [
            'username' => 'apple',
            'email' => 'apple@example.com',
            'firstname' => 'Apple',
            'lastname' => 'Fruit',
        ];
        $user = $this->getDataGenerator()->create_user([
            'auth' => $authmethod,
            'email' => 'apple@example.org',
            'firstname' => 'Granny',
            'lastname' => 'Smith',
        ]);
        api::link_login($info, $issuer, $user->id, true);
        $this->setUser();

        $client = $this->createMock(\core\oauth2\client::class);
        $client->method('get_raw_userinfo')->willReturn((object) $info);
        $client->method('get_userinfo')->willReturn($info);
        $client->method('get_issuer')->willReturn($issuer);
        $client->expects($this->once())->method('log_out');

        $auth = \core\di::get(\core\authentication::class)->get_plugin('oauth2');
        $sink = $this->redirectEvents();
        try {
            $auth->complete_login($client, new \moodle_url('/'));
            $this->fail('The login was not refused.');
        } catch (\moodle_exception $e) {
            // This happens as complete login is using 'redirect'.
            $this->assertEquals('redirecterrordetected', $e->errorcode);
        }
        $events = $sink->get_events();
        $sink->close();

        $loggedin = array_filter($events, fn($event) => $event instanceof \core\event\user_loggedin);
        $this->assertEmpty($loggedin);
        $failed = array_values(array_filter($events, fn($event) => $event instanceof \core\event\user_login_failed));
        $this->assertCount(1, $failed);
        $event = $failed[0];
        $this->assertEquals('apple', $event->other['username']);
        $this->assertEquals(AUTH_LOGIN_UNAUTHORISED, $event->other['reason']);
        $this->assertStringContainsString(get_string('loginerror_invaliddomain', 'auth_oauth2'), $SESSION->loginerrormsg);

        // The refused login must not change the linked account.
        $this->assert_user_unchanged($user);
    }

    /**
     * Test complete_login refuses a disallowed domain before re-linking a suspended user's linked login.
     */
    public function test_complete_login_suspended_linked_login_invalid_domain(): void {
        global $DB, $SESSION;
        $this->resetAfterTest();
        $this->setAdminUser();

        $issuer = \core\oauth2\api::create_standard_issuer('microsoft');
        $issuer->set('alloweddomains', 'example.org');
        $issuer->update();

        $info = [
            'username' => 'apple',
            'email' => 'apple@example.com',
            'firstname' => 'Apple',
            'lastname' => 'Fruit',
        ];
        $suspended = $this->getDataGenerator()->create_user(['auth' => 'oauth2', 'suspended' => 1]);
        $active = $this->getDataGenerator()->create_user([
            'auth' => 'oauth2',
            'email' => $info['email'],
            'firstname' => 'Granny',
            'lastname' => 'Smith',
        ]);
        api::link_login($info, $issuer, $suspended->id, true);
        $this->setUser();

        $client = $this->createMock(\core\oauth2\client::class);
        $client->method('get_raw_userinfo')->willReturn((object) $info);
        $client->method('get_userinfo')->willReturn($info);
        $client->method('get_issuer')->willReturn($issuer);
        $client->expects($this->once())->method('log_out');

        $auth = \core\di::get(\core\authentication::class)->get_plugin('oauth2');
        $sink = $this->redirectEvents();
        try {
            $auth->complete_login($client, new \moodle_url('/'));
            $this->fail('The login was not refused.');
        } catch (\moodle_exception $e) {
            // This happens as complete login is using 'redirect'.
            $this->assertEquals('redirecterrordetected', $e->errorcode);
        }
        $events = $sink->get_events();
        $sink->close();

        $this->assertEmpty(array_filter($events, fn($event) => $event instanceof \core\event\user_loggedin));
        $failed = array_values(array_filter($events, fn($event) => $event instanceof \core\event\user_login_failed));
        $this->assertCount(1, $failed);
        $this->assertEquals('apple', $failed[0]->other['username']);
        $this->assertEquals(AUTH_LOGIN_UNAUTHORISED, $failed[0]->other['reason']);
        $this->assertStringContainsString(get_string('loginerror_invaliddomain', 'auth_oauth2'), $SESSION->loginerrormsg);

        // The linked login still points at the suspended account, and the active account is untouched.
        $linked = $DB->get_record('auth_oauth2_linked_login', ['issuerid' => $issuer->get('id'), 'username' => 'apple']);
        $this->assertEquals($suspended->id, $linked->userid);
        $this->assert_user_unchanged($active);
    }

    /**
     * Test complete_login refuses a suspended linked user when no account has the issuer email.
     */
    public function test_complete_login_suspended_linked_login_no_email_match(): void {
        global $DB, $SESSION;
        $this->resetAfterTest();
        $this->setAdminUser();

        $issuer = \core\oauth2\api::create_standard_issuer('microsoft');
        $info = [
            'username' => 'apple',
            'email' => 'apple@example.com',
            'firstname' => 'Apple',
            'lastname' => 'Fruit',
        ];
        $suspended = $this->getDataGenerator()->create_user([
            'auth' => 'oauth2',
            'email' => 'granny@example.com',
            'suspended' => 1,
        ]);
        api::link_login($info, $issuer, $suspended->id, true);
        $this->setUser();
        $usercount = $DB->count_records('user');

        $client = $this->createMock(\core\oauth2\client::class);
        $client->method('get_raw_userinfo')->willReturn((object) $info);
        $client->method('get_userinfo')->willReturn($info);
        $client->method('get_issuer')->willReturn($issuer);
        $client->expects($this->once())->method('log_out');

        $auth = \core\di::get(\core\authentication::class)->get_plugin('oauth2');
        $sink = $this->redirectEvents();
        try {
            $auth->complete_login($client, new \moodle_url('/'));
            $this->fail('The login was not refused.');
        } catch (\moodle_exception $e) {
            // This happens as complete login is using 'redirect'.
            $this->assertEquals('redirecterrordetected', $e->errorcode);
        }
        $events = $sink->get_events();
        $sink->close();

        $this->assertEmpty(array_filter($events, fn($event) => $event instanceof \core\event\user_loggedin));
        $failed = array_values(array_filter($events, fn($event) => $event instanceof \core\event\user_login_failed));
        $this->assertCount(1, $failed);
        $this->assertEquals($suspended->id, $failed[0]->userid);
        $this->assertEquals('apple', $failed[0]->other['username']);
        $this->assertEquals(AUTH_LOGIN_SUSPENDED, $failed[0]->other['reason']);
        $this->assertEquals(get_string('invalidlogin'), $SESSION->loginerrormsg);
        $this->assertEquals($usercount, $DB->count_records('user'));
    }

    /**
     * Test complete_login refuses a suspended linked user when the email-matching account is also suspended.
     */
    public function test_complete_login_suspended_linked_login_other_suspended_email_match(): void {
        global $DB, $SESSION;
        $this->resetAfterTest();
        $this->setAdminUser();

        $issuer = \core\oauth2\api::create_standard_issuer('microsoft');
        $info = [
            'username' => 'apple',
            'email' => 'apple@example.com',
            'firstname' => 'Apple',
            'lastname' => 'Fruit',
        ];
        $suspended1 = $this->getDataGenerator()->create_user([
            'auth' => 'oauth2',
            'email' => 'granny@example.com',
            'suspended' => 1,
        ]);
        $suspended2 = $this->getDataGenerator()->create_user([
            'auth' => 'oauth2',
            'email' => 'apple@example.com',
            'suspended' => 1,
        ]);
        api::link_login($info, $issuer, $suspended1->id, true);
        $this->setUser();

        $client = $this->createMock(\core\oauth2\client::class);
        $client->method('get_raw_userinfo')->willReturn((object) $info);
        $client->method('get_userinfo')->willReturn($info);
        $client->method('get_issuer')->willReturn($issuer);
        $client->expects($this->once())->method('log_out');

        $auth = \core\di::get(\core\authentication::class)->get_plugin('oauth2');
        $sink = $this->redirectEvents();
        try {
            $auth->complete_login($client, new \moodle_url('/'));
            $this->fail('The login was not refused.');
        } catch (\moodle_exception $e) {
            // This happens as complete login is using 'redirect'.
            $this->assertEquals('redirecterrordetected', $e->errorcode);
        }
        $events = $sink->get_events();
        $sink->close();

        $this->assertEmpty(array_filter($events, fn($event) => $event instanceof \core\event\user_loggedin));
        $failed = array_values(array_filter($events, fn($event) => $event instanceof \core\event\user_login_failed));
        $this->assertCount(1, $failed);
        $this->assertEquals($suspended1->id, $failed[0]->userid);
        $this->assertEquals('apple', $failed[0]->other['username']);
        $this->assertEquals(AUTH_LOGIN_SUSPENDED, $failed[0]->other['reason']);
        $this->assertEquals(get_string('invalidlogin'), $SESSION->loginerrormsg);

        // The linked login still points at the original suspended account.
        $linked = $DB->get_record('auth_oauth2_linked_login', ['issuerid' => $issuer->get('id'), 'username' => 'apple']);
        $this->assertEquals($suspended1->id, $linked->userid);
        $this->assert_user_unchanged($suspended2);
    }

    /**
     * Assert that the user record still holds the values it was created with.
     *
     * @param \stdClass $user The user record as created.
     */
    private function assert_user_unchanged(\stdClass $user): void {
        global $DB;
        $current = $DB->get_record('user', ['id' => $user->id], 'email, firstname, lastname', MUST_EXIST);
        $this->assertEquals($user->email, $current->email);
        $this->assertEquals($user->firstname, $current->firstname);
        $this->assertEquals($user->lastname, $current->lastname);
    }

    /**
     * Data provider for test_complete_login_linked_login_invalid_domain.
     *
     * @return array
     */
    public static function linked_login_auth_provider(): array {
        return [
            'manual account' => ['manual'],
            'oauth2 account' => ['oauth2'],
        ];
    }

    /**
     *  Test case for checking the email greetings in the password change information email.
     */
    public function test_email_greetings(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user(['auth' => 'oauth2']);
        $auth = \core\di::get(\core\authentication::class)->get_plugin($user->auth);
        $info = $auth->get_password_change_info($user);
        $this->assertStringContainsString('Hi ' . $user->firstname, quoted_printable_decode($info['message']));
    }
}
